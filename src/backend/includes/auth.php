<?php
// Session bootstrap, account validation, and role access.

require_once __DIR__ . '/../bootstrap/app.php';

App\Core\Session::start();

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/csrf.php';
require_once __DIR__ . '/theme.php';
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/password_policy.php';
require_once __DIR__ . '/profile_images.php';
require_once __DIR__ . '/page_navigation.php';

function app_base_url(): string
{
    $documentRoot = rtrim(str_replace('\\', '/', $_SERVER['DOCUMENT_ROOT'] ?? ''), '/');
    $projectRoot = rtrim(str_replace('\\', '/', dirname(__DIR__, 2) . '/frontend'), '/');
    if ($documentRoot === '' || $projectRoot === '') {
        return '';
    }
    if (strpos($projectRoot, $documentRoot) === 0) {
        $basePath = substr($projectRoot, strlen($documentRoot));
        $normalizedBasePath = $basePath === '' ? '' : '/' . trim($basePath, '/');
        // If accessed through a reverse proxy or vhost where projectRoot is mapped to '/',
        // REQUEST_URI will not contain $normalizedBasePath. Respect the actual entry point.
        if ($normalizedBasePath !== '' && isset($_SERVER['REQUEST_URI'])) {
            $requestPath = explode('?', (string)$_SERVER['REQUEST_URI'])[0];
            if (!str_starts_with($requestPath, $normalizedBasePath)) {
                return !empty($_SERVER['HTTP_X_FORWARDED_PREFIX'])
                    ? '/' . trim((string)$_SERVER['HTTP_X_FORWARDED_PREFIX'], '/')
                    : '';
            }
        }
        return $normalizedBasePath;
    }
    return '';
}

function app_url(string $path = ''): string
{
    $baseUrl = app_base_url();
    $normalizedPath = ltrim($path, '/');
    if ($normalizedPath === '') {
        return $baseUrl === '' ? '/' : $baseUrl . '/';
    }
    return ($baseUrl === '' ? '' : $baseUrl) . '/' . $normalizedPath;
}

function is_logged_in(): bool
{
    return isset($_SESSION['user_id']);
}

function current_role(): ?string
{
    return $_SESSION['role'] ?? null;
}

function current_roles(): array
{
    $roles = $_SESSION['roles'] ?? null;
    if (is_array($roles)) {
        $roles = array_values(array_unique(array_filter(array_map('strval', $roles))));
        if ($roles !== []) {
            return $roles;
        }
    }
    $role = current_role();
    return $role === null ? [] : [$role];
}

function current_workspace_roles(?string $primaryRole = null): array
{
    $roles = current_roles();
    $primaryRole ??= in_array('super_admin', $roles, true) ? 'super_admin' : null;
    if ($primaryRole === 'super_admin') {
        $roles = array_values(array_unique(array_merge(['super_admin'], $roles)));
    }

    return $roles;
}

function switch_current_workspace(string $role): bool
{
    $role = trim($role);
    if ($role === '' || !in_array($role, current_workspace_roles(), true)) {
        return false;
    }

    $_SESSION['role'] = $role;
    global $pdo;
    if (isset($pdo, $_SESSION['user_id']) && $pdo instanceof PDO) {
        try {
            $pdo->prepare('UPDATE users SET last_workspace_role = ? WHERE user_id = ?')
                ->execute([$role, (int)$_SESSION['user_id']]);
        } catch (PDOException $exception) {
            error_log('Workspace preference could not be saved: ' . $exception->getMessage());
        }
    }
    return true;
}

// Unified password policy lives in password_policy.php (required above):
// password_policy_error(), recovery_password_policy_error(),
// password_minimum_length(), and password_meets_complexity() are shared so
// every entry point enforces one rule. Existing hashes stay valid (checked
// on login via password_verify, never re-validated against this policy).

function login_security_limits(): array
{
    return [
        'max_attempts' => max(3, (int)env('LOGIN_MAX_ATTEMPTS', 5)),
        'window_minutes' => max(5, (int)env('LOGIN_WINDOW_MINUTES', 15)),
        'lockout_minutes' => max(5, (int)env('LOGIN_LOCKOUT_MINUTES', 15)),
    ];
}

function login_attempt_count(PDO $pdo, string $identityKey, string $ipAddress, int $windowMinutes): int
{
    // The identity key is the resolved-identity throttle key from
    // login_throttle_identity(), never the raw typed Login Identifier.
    $cutoff = date('Y-m-d H:i:s', time() - max(1, $windowMinutes) * 60);
    $stmt = $pdo->prepare(
        "SELECT COUNT(*) FROM login_attempts
         WHERE username = ? AND ip_address = ? AND was_successful = 0
           AND attempted_at >= ?"
    );
    $stmt->execute([$identityKey, $ipAddress, $cutoff]);
    return (int)$stmt->fetchColumn();
}

function login_attempts_locked(PDO $pdo, string $identityKey, string $ipAddress, array $limits): bool
{
    if (login_attempt_count($pdo, $identityKey, $ipAddress, $limits['window_minutes']) < $limits['max_attempts']) {
        return false;
    }

    $cutoff = date('Y-m-d H:i:s', time() - max(1, $limits['window_minutes']) * 60);
    $stmt = $pdo->prepare(
        'SELECT MAX(attempted_at) FROM login_attempts
         WHERE username = ? AND ip_address = ? AND was_successful = 0 AND attempted_at >= ?'
    );
    $stmt->execute([$identityKey, $ipAddress, $cutoff]);
    $lastAttempt = $stmt->fetchColumn();
    $lastAttemptTime = is_string($lastAttempt) ? strtotime($lastAttempt) : false;

    return $lastAttemptTime === false || $lastAttemptTime + max(1, $limits['lockout_minutes']) * 60 > time();
}

function record_login_attempt(PDO $pdo, string $identityKey, string $ipAddress, bool $success): void
{
    // The identity key is the resolved-identity throttle key from
    // login_throttle_identity(), never the raw typed Login Identifier, so
    // Username vs Email Address share one bucket (no double guesses).
    $stmt = $pdo->prepare(
        'INSERT INTO login_attempts (username, ip_address, was_successful) VALUES (?, ?, ?)'
    );
    $stmt->execute([$identityKey, $ipAddress, $success ? 1 : 0]);
    if ($success) {
        $cleanup = $pdo->prepare('DELETE FROM login_attempts WHERE username = ? AND ip_address = ? AND was_successful = 0');
        $cleanup->execute([$identityKey, $ipAddress]);
    }
}

// Resolved-identity throttle key (#68): a signed-in or attempted account
// keys on its stable resolved identity plus network address at the call
// site; an unresolvable identifier keys on its normalized form plus
// network address. Callers must never pass the raw typed string.
function login_throttle_identity(?array $user, string $identifier): string
{
    if (is_array($user) && isset($user['user_id'])) {
        return 'user:' . (int)$user['user_id'];
    }
    return 'unknown:' . strtolower(trim($identifier));
}

function last_login_error(): string
{
    return (string)($_SESSION['_login_error'] ?? 'Invalid username or password.');
}

// Login Identifier resolution: the single Staff login field accepts a
// Username OR an Email Address. The caller trims the typed value once;
// matching is case-insensitive for both identifiers, following the
// established LOWER(TRIM()) availability precedent. A Username match
// (Recovery Account included) always wins, so a value stored as both a
// Username row and an Email Address row signs in as the Username row. The
// Email Address co-option excludes the Recovery Account, which stays
// reachable by Username only.
function resolve_login_user(PDO $pdo, string $identifier): array
{
    if ($identifier === '') {
        return ['user' => null, 'identifier_type' => 'unknown'];
    }

    $select = "SELECT u.user_id, u.display_name, u.username, u.email, u.profile_image, u.password_hash, u.status,
            u.failed_login_attempts, u.locked_until, u.session_version, u.must_change_password,
            u.is_recovery_account, r.role_name
         FROM users u JOIN roles r ON u.role_id = r.role_id";

    $byUsername = $pdo->prepare($select . ' WHERE LOWER(TRIM(u.username)) = LOWER(?) LIMIT 1');
    $byUsername->execute([$identifier]);
    $user = $byUsername->fetch(PDO::FETCH_ASSOC);
    if (is_array($user)) {
        return ['user' => $user, 'identifier_type' => 'username'];
    }

    $byEmail = $pdo->prepare($select . ' WHERE u.is_recovery_account = 0 AND LOWER(TRIM(u.email)) = LOWER(?) LIMIT 1');
    $byEmail->execute([$identifier]);
    $user = $byEmail->fetch(PDO::FETCH_ASSOC);
    if (is_array($user)) {
        return ['user' => $user, 'identifier_type' => 'email'];
    }

    return ['user' => null, 'identifier_type' => 'unknown'];
}

function user_role_names(PDO $pdo, int $userId, ?string $fallbackRole = null): array
{
    try {
        $stmt = $pdo->prepare(
            "SELECT r.role_name
             FROM user_roles ur
             JOIN roles r ON r.role_id = ur.role_id
             WHERE ur.user_id = ? AND r.role_name <> 'seller'
             ORDER BY ur.is_primary DESC, r.role_id"
        );
        $stmt->execute([$userId]);
        $roles = array_values(array_unique(array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN))));
        if ($roles !== []) {
            return $roles;
        }
    } catch (PDOException $exception) {
        error_log('User role mapping unavailable: ' . $exception->getMessage());
    }

    return $fallbackRole === null || $fallbackRole === '' ? [] : [$fallbackRole];
}

function login_user(PDO $pdo, string $identifier, string $password): bool
{
    unset($_SESSION['_flash_login_success']);
    $pending = $_SESSION['_cashier_login_pending'] ?? null;
    unset($_SESSION['_cashier_login_pending']);
    $identifier = trim($identifier);

    $resolved = resolve_login_user($pdo, $identifier);
    $user = $resolved['user'];
    $identifierType = $resolved['identifier_type'];

    $throttleIdentity = null;
    $throttleIp = null;
    if (function_exists('login_throttle_identity') && function_exists('record_login_attempt')
        && function_exists('login_attempts_locked') && function_exists('login_security_limits')) {
        $throttleIdentity = login_throttle_identity($user, $identifier);
        $throttleIp = get_client_ip_address();
        try {
            if (login_attempts_locked($pdo, $throttleIdentity, $throttleIp, login_security_limits())) {
                $_SESSION['_login_error'] = 'Invalid username or password.';
                return false;
            }
        } catch (Throwable $throttleException) {
            error_log('Login throttle check skipped: ' . $throttleException->getMessage());
        }
    }

    $passwordMatches = $user && password_verify($password, (string)$user['password_hash']);
    $valid = $user
        && $user['status'] === 'active'
        && $passwordMatches;

    // Throttle / failed-attempt accounting shares one bucket per resolved
    // identity plus network address, never the raw typed string, so the two
    // identifiers do not grant double guesses. Guarded so the
    // extracted-function contract harnesses (which eval only the named entry
    // points) keep working; accounting must never break sign-in, so a
    // storage failure is logged and swallowed here.
    if ($throttleIdentity !== null && $throttleIp !== null) {
        try {
            record_login_attempt($pdo, $throttleIdentity, $throttleIp, $valid);
        } catch (Throwable $throttleException) {
            error_log('Login throttle accounting skipped: ' . $throttleException->getMessage());
        }
    }

    if ($valid) {
        $assignedRoles = user_role_names($pdo, (int)$user['user_id'], (string)$user['role_name']);
        if ($user['role_name'] !== 'super_admin' && in_array('cashier', $assignedRoles, true)) {
            $token = bin2hex(random_bytes(32));
            $pendingToken = $pending && $pending['user_id'] === (int)$user['user_id']
                && $pending['version'] === (int)$user['session_version'] && $pending['until'] > time()
                ? $pending['token'] : null;
            $state = (new App\Services\CashierLoginService($pdo))->request(
                (int)$user['user_id'], (int)$user['session_version'], $token, $pendingToken
            );
            if ($state !== 'ready') {
                if ($state === 'waiting') {
                    App\Core\Session::regenerate();
                    $_SESSION['_cashier_login_pending'] = [
                        'user_id' => (int)$user['user_id'], 'username' => $user['username'],
                        'version' => (int)$user['session_version'], 'token' => $token,
                        'until' => time() + 300,
                    ];
                } elseif ($state === 'resume') {
                    $_SESSION['_cashier_login_pending'] = $pending;
                }
                $_SESSION['_login_error'] = $state === 'busy'
                    ? 'Another browser already has approval. Finish signing in there or try again after the request expires.'
                    : 'Confirm this login on your other device. This request expires in 5 minutes.';
                return false;
            }
            $_SESSION['_cashier_login_token'] = $token;
        }
        return complete_staff_login($pdo, $user, $identifierType);
    }

    if ($user && $passwordMatches && $user['status'] !== 'active') {
        $_SESSION['_login_error'] = 'This account has been disabled.';
    } else {
        $_SESSION['_login_error'] = 'Invalid username or password.';
    }

    log_activity(
        $pdo,
        $user ? (int)$user['user_id'] : null,
        'Login failure',
        'Authentication',
        $user ? (int)$user['user_id'] : null,
        null,
        [
            'username' => $identifier,
            'identifier_type' => $identifierType,
            'reason' => $user && $passwordMatches && $user['status'] !== 'active' ? 'inactive_account' : 'invalid_credentials',
        ]
    );
    return false;
}

function complete_staff_login(PDO $pdo, array $user, string $identifierType): bool
{
    $singleSession = $user['role_name'] === 'super_admin';
    if ($singleSession) {
        $pdo->beginTransaction();
    }
    try {
        if ($singleSession) {
            // Publish the issued version and its login audit together across simultaneous logins.
            $pdo->prepare('UPDATE users SET session_version = session_version + 1 WHERE user_id = ?')
                ->execute([(int)$user['user_id']]);
            $version = $pdo->prepare('SELECT session_version FROM users WHERE user_id = ?');
            $version->execute([(int)$user['user_id']]);
            $user['session_version'] = (int)$version->fetchColumn();
        }
        if ((bool)$user['is_recovery_account']) {
            (new App\Services\RecoveryAccountService($pdo))->recordUse(
                (int)$user['user_id'],
                get_client_ip_address()
            );
        }
        $pdo->prepare(
            'UPDATE users SET failed_login_attempts = 0, locked_until = NULL, last_login_at = CURRENT_TIMESTAMP WHERE user_id = ?'
        )->execute([(int)$user['user_id']]);
        App\Core\Session::regenerate();
        $assignedRoles = function_exists('user_role_names')
            ? user_role_names($pdo, (int)$user['user_id'], (string)$user['role_name'])
            : [(string)$user['role_name']];
        $_SESSION['user_id'] = (int)$user['user_id'];
        $_SESSION['display_name'] = $user['display_name'];
        $_SESSION['roles'] = $assignedRoles;
        $availableWorkspaces = current_workspace_roles((string)$user['role_name']);
        $lastWorkspace = '';
        try {
            $preference = $pdo->prepare('SELECT last_workspace_role FROM users WHERE user_id = ?');
            $preference->execute([(int)$user['user_id']]);
            $lastWorkspace = (string)($preference->fetchColumn() ?: '');
        } catch (PDOException $exception) {
            error_log('Workspace preference could not be loaded: ' . $exception->getMessage());
        }
        $selectedWorkspace = in_array($lastWorkspace, $availableWorkspaces, true)
            ? $lastWorkspace
            : $availableWorkspaces[0];
        $_SESSION['role'] = $selectedWorkspace;
        try {
            $pdo->prepare('UPDATE users SET last_workspace_role = ? WHERE user_id = ?')
                ->execute([$selectedWorkspace, (int)$user['user_id']]);
        } catch (PDOException $exception) {
            error_log('Workspace preference could not be saved: ' . $exception->getMessage());
        }
        $_SESSION['profile_image'] = $user['profile_image'];
        $_SESSION['session_version'] = (int)($user['session_version'] ?? 1);
        $_SESSION['must_change_password'] = (bool)($user['must_change_password'] ?? false);
        $_SESSION['is_recovery_account'] = (bool)($user['is_recovery_account'] ?? false);
        $_SESSION['_authenticated_at'] = time();
        $_SESSION['_last_activity'] = $_SESSION['_authenticated_at'];
        unset($_SESSION['_login_error']);
        unset($_SESSION['_login_username']);
        log_activity(
            $pdo,
            (int)$user['user_id'],
            'Login success',
            'Authentication',
            (int)$user['user_id'],
            null,
            ['username' => $user['username'], 'role' => $user['role_name'], 'session_version' => (int)$user['session_version'], 'action' => 'success', 'identifier_type' => $identifierType]
        );
        if ($singleSession) {
            $pdo->commit();
        }
        $_SESSION['_flash_login_success'] = 'Login successful! Welcome, ' . $user['username'] . '!';
        return true;
    } catch (Throwable $exception) {
        if ($singleSession) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            App\Core\Session::destroy();
        } elseif (isset($_SESSION['_cashier_login_token'])) {
            try {
                (new App\Services\CashierLoginService($pdo))->release((int)$user['user_id'], $_SESSION['_cashier_login_token']);
            } finally {
                App\Core\Session::destroy();
            }
        }
        throw $exception;
    }
}

function validate_current_session(PDO $pdo): void
{
    if (!is_logged_in()) {
        return;
    }
    static $validated = false;
    if ($validated) {
        return;
    }
    $validated = true;
    $stmt = $pdo->prepare(
        "SELECT u.status, u.session_version, u.display_name, u.profile_image, u.must_change_password,
            u.is_recovery_account, r.role_name
         FROM users u JOIN roles r ON r.role_id = u.role_id
         WHERE u.user_id = ?"
    );
    $stmt->execute([(int)$_SESSION['user_id']]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);
    $sessionVersion = (int)($_SESSION['session_version'] ?? 0);
    $cashierReplaced = false;
    if ($user && $user['status'] === 'active' && (int)$user['session_version'] === $sessionVersion) {
        $assignedRoles = user_role_names($pdo, (int)$_SESSION['user_id'], (string)$user['role_name']);
        if ($user['role_name'] !== 'super_admin' && in_array('cashier', $assignedRoles, true)) {
            $cashierReplaced = empty($_SESSION['_cashier_login_token'])
                || !(new App\Services\CashierLoginService($pdo))->owns(
                    (int)$_SESSION['user_id'], (string)$_SESSION['_cashier_login_token'], (int)$_SESSION['_last_activity']
                );
        }
    }
    if (!$user || $user['status'] !== 'active' || (int)$user['session_version'] !== $sessionVersion || $cashierReplaced) {
        $reason = 'session_invalid';
        if ($user && $user['status'] === 'active' && $user['role_name'] === 'super_admin'
            && (int)$user['session_version'] > $sessionVersion) {
            // A password change or administrative revocation alone is not a replacement login.
            try {
                $login = $pdo->prepare("SELECT log_id FROM activity_log WHERE user_id = ? AND action = 'Login success'
                    AND JSON_VALID(new_value) AND CAST(JSON_EXTRACT(new_value, '$.session_version') AS SIGNED) > ? LIMIT 1");
                $login->execute([(int)$_SESSION['user_id'], $sessionVersion]);
                if ($login->fetchColumn() !== false) {
                    $reason = 'session_replaced';
                }
            } catch (PDOException $exception) {
                error_log('Session replacement notice could not be resolved: ' . $exception->getMessage());
            }
        }
        App\Core\Session::destroy();
        if (basename((string)($_SERVER['SCRIPT_NAME'] ?? '')) === 'session_activity.php') {
            http_response_code(401);
            header('Content-Type: application/json');
            header('Cache-Control: no-store');
            echo json_encode(['remaining' => 0, 'reason' => $reason]);
            exit;
        }
        if (!headers_sent()) {
            header('Location: ' . app_url('?login=1&session=' . ($reason === 'session_replaced' ? 'replaced' : 'invalid')));
        }
        exit;
    }
    $_SESSION['display_name'] = $user['display_name'];
    $selectedWorkspace = current_role();
    $assignedRoles = user_role_names($pdo, (int)$_SESSION['user_id'], (string)$user['role_name']);
    $_SESSION['roles'] = $assignedRoles;
    $availableWorkspaces = current_workspace_roles((string)$user['role_name']);
    $_SESSION['role'] = $selectedWorkspace !== null
        && in_array($selectedWorkspace, $availableWorkspaces, true)
        ? $selectedWorkspace
        : $availableWorkspaces[0];
    $_SESSION['profile_image'] = $user['profile_image'];
    $_SESSION['must_change_password'] = (bool)($user['must_change_password'] ?? false);
    $_SESSION['is_recovery_account'] = (bool)($user['is_recovery_account'] ?? false);

    $currentScript = basename((string)($_SERVER['SCRIPT_NAME'] ?? ''));
    if ($_SESSION['must_change_password'] && !in_array($currentScript, ['change_password.php', 'logout.php', 'theme.php', 'session_activity.php'], true)) {
        if (!headers_sent()) {
            header('Location: ' . app_url('components/auth/change_password.php'));
        }
        exit;
    }
}

function require_role(array $allowed_roles): void
{
    global $pdo;
    if (!is_logged_in()) {
        header('Location: ' . app_url('?login=1'));
        exit;
    }
    validate_current_session($pdo);
    // Issue #86: the active workspace is authoritative. POS-adjacent pages
    // are evaluated from the single selected workspace (current_role()),
    // never from the union of all assigned roles.
    $activeRole = current_role();
    if ($activeRole === null || !in_array($activeRole, $allowed_roles, true)) {
        access_denied_page(
            'Your current workspace does not include this page. Switch to the workspace that owns it.',
            'Workspace: ' . ucwords(str_replace('_', ' ', (string)$activeRole))
        );
    }
}

function role_capability_policy(): App\Authorization\RoleCapabilityPolicy
{
    static $policy;
    return $policy ??= new App\Authorization\RoleCapabilityPolicy();
}

// is_remote_request() lives in bootstrap/app.php (loaded above) so tunnel hosts
// are classified once for every caller (ADR-0030).

function require_local_request(string $message = 'This action is not available during remote monitoring.'): void
{
    $allowRemote = class_exists(\App\Core\Environment::class)
        ? (\App\Core\Environment::get('ALLOW_REMOTE_WORKSPACES') ?? env('ALLOW_REMOTE_WORKSPACES'))
        : getenv('ALLOW_REMOTE_WORKSPACES');
    if ($allowRemote && filter_var($allowRemote, FILTER_VALIDATE_BOOLEAN)) {
        return;
    }
    if (is_remote_request()) {
        if (isset($_SERVER['HTTP_ACCEPT']) && str_contains($_SERVER['HTTP_ACCEPT'], 'application/json')) {
            http_response_code(403);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['success' => false, 'error' => $message]);
            exit;
        }
        access_denied_page($message, 'Local-only action');
    }
}

function current_authorization_context(?PDO $pdo = null): bool
{
    $allowRemote = class_exists(\App\Core\Environment::class)
        ? (\App\Core\Environment::get('ALLOW_REMOTE_WORKSPACES') ?? env('ALLOW_REMOTE_WORKSPACES'))
        : getenv('ALLOW_REMOTE_WORKSPACES');
    if ($allowRemote && filter_var($allowRemote, FILTER_VALIDATE_BOOLEAN)) {
        return false;
    }
    return is_remote_request();
}

function has_capability(
    string $capability,
    ?string $targetRole = null,
    ?bool $context = null
): bool {
    global $pdo;
    // Issue #86: the active workspace is authoritative. Capabilities are
    // evaluated from the single selected workspace (current_role()), never
    // from the union of all assigned roles, so POS permission requires the
    // Cashier workspace even for multi-role accounts.
    $role = current_role();
    $actorUserId = (int)($_SESSION['user_id'] ?? 0);
    $context ??= current_authorization_context($pdo);
    return $role !== null
        && role_capability_policy()->allows($role, $capability, $targetRole, $context, $actorUserId);
}

function require_capability(
    string $capability,
    ?string $targetRole = null,
    ?bool $context = null
): void {
    require_any_capability([$capability], $targetRole, $context);
}

function require_any_capability(
    array $capabilities,
    ?string $targetRole = null,
    ?bool $context = null
): void {
    global $pdo;
    if (!is_logged_in()) {
        header('Location: ' . app_url('?login=1'));
        exit;
    }
    validate_current_session($pdo);
    foreach ($capabilities as $capability) {
        if (has_capability((string)$capability, $targetRole, $context)) {
            return;
        }
    }
    access_denied_page(
        'Your role does not include the permission this action needs.',
        'Missing permission · ' . implode(' / ', array_map(
            static fn($capability): string => ucwords(str_replace('_', ' ', strtolower((string)$capability))),
            $capabilities
        ))
    );
}

function store_scope_id(PDO $pdo): int
{
    static $storeIds;
    $storeIds ??= new WeakMap();
    return $storeIds[$pdo] ??= 1;
}

function default_profile_image_url(): string
{
    return app_url('assets/img/new-default-profile.svg.png');
}

function store_product_scope(string $alias = 'p'): array
{
    global $pdo;
    if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $alias)) {
        throw new RuntimeException('Invalid product scope alias.');
    }
    return ['', []];
}

function logout_user(): void
{
    global $pdo;
    if (isset($_SESSION['user_id'], $_SESSION['_cashier_login_token'])) {
        (new App\Services\CashierLoginService($pdo))->release((int)$_SESSION['user_id'], $_SESSION['_cashier_login_token']);
    }
    App\Core\Session::destroy();
}

function redirect_by_role(): void
{
    header('Location: ' . app_url(App\Authorization\RoleWorkspaceRouter::pathFor(current_role())));
    exit;
}

validate_current_session($pdo);
