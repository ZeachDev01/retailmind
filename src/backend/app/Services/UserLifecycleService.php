<?php

namespace App\Services;

use App\Audit\AuditRecordCategory;
use App\Authorization\AdministratorAccessMinimum;
use App\Authorization\RoleCapabilityPolicy;
use DomainException;
use InvalidArgumentException;
use PDO;
use Throwable;

final class UserLifecycleService
{
    public const DELETION_DISABLED_MESSAGE = 'Accounts cannot be deleted. Deactivate the account instead where permitted.';

    public function __construct(
        private PDO $pdo,
        private RoleCapabilityPolicy $policy,
        private ?UserAccountNotifier $notifier = null
    ) {
        $this->notifier = $this->notifier ?? new UserAccountNotifier();
    }

    public function get(int $userId, bool $lock = false): array
    {
        $statement = $this->pdo->prepare(
            'SELECT u.user_id, u.first_name, u.last_name, u.display_name, u.username, u.email, u.profile_image, u.password_hash,
                    u.status, u.disabled_at, u.session_version, u.must_change_password, u.is_recovery_account,
                    u.role_id, r.role_name
             FROM users u
             JOIN roles r ON r.role_id = u.role_id
             WHERE u.user_id = ?' . ($lock && $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '')
        );
        $statement->execute([$userId]);
        $user = $statement->fetch(PDO::FETCH_ASSOC);
        if (!$user) {
            throw new InvalidArgumentException('User not found.');
        }
        $user['roles'] = $this->roleNamesForUser($userId, (string)$user['role_name'], $lock);
        return $user;
    }

    /**
     * Username shape rule (ticket #66): a `@` in the login box unambiguously
     * means Email Address, so new Usernames reject `@` and whitespace.
     * Letters, numbers, `.`, `_`, `-` keep working. Returns the easy inline
     * message when the value breaks the rule, or null when it is allowed.
     */
    public static function usernameShapeError(string $username): ?string
    {
        if (str_contains($username, '@') || preg_match('/\s/', $username) === 1) {
            return 'Usernames cannot contain @ or spaces. Use letters, numbers, dots, underscores, and hyphens.';
        }
        return null;
    }

    public function availability(string $actorRole, string $username, string $email): array
    {
        if (!$this->policy->allows($actorRole, RoleCapabilityPolicy::MANAGE_USERS)) {
            throw new DomainException('Your account cannot check Store account availability.');
        }
        return [
            'username_taken' => $this->existsByColumn('username', $username),
            'email_taken' => $this->existsByColumn('email', $email),
        ];
    }

    private function existsByColumn(string $column, string $value): bool
    {
        if ($column !== 'username' && $column !== 'email') {
            throw new InvalidArgumentException('Unknown availability field.');
        }
        $value = trim($value);
        if ($value === '') {
            return false;
        }
        $statement = $this->pdo->prepare("SELECT 1 FROM users WHERE LOWER(TRIM({$column})) = LOWER(?) LIMIT 1");
        $statement->execute([$value]);
        return $statement->fetchColumn() !== false;
    }

    public function create(int $actorId, string $actorRole, array $account): int
    {
        $targetRoles = $this->requireAssignableRoles($actorRole, $account['roles'] ?? ($account['role'] ?? ''));
        if ($actorRole === 'super_admin' && $targetRoles !== ['admin']) {
            throw new DomainException('Super Administrators may only create ordinary Administrator accounts.');
        }
        $targetRole = $targetRoles[0];
        $firstName = trim((string)($account['first_name'] ?? ''));
        $lastName = trim((string)($account['last_name'] ?? ''));
        $displayName = trim($firstName . ' ' . $lastName);
        $username = trim((string)($account['username'] ?? ''));
        $passwordHash = (string)($account['password_hash'] ?? '');
        if ($actorRole === 'super_admin' && !filter_var(trim((string)($account['email'] ?? '')), FILTER_VALIDATE_EMAIL)) {
            throw new InvalidArgumentException('A valid email address is required for the Administrator welcome email.');
        }
        if (mb_strlen($firstName, 'UTF-8') > 50 || mb_strlen($lastName, 'UTF-8') > 50 || mb_strlen($displayName, 'UTF-8') > 100) {
            throw new InvalidArgumentException('Keep each name part under 51 characters and the full display name under 101 characters.');
        }
        if ($firstName === '' || $username === '' || $passwordHash === '') {
            throw new InvalidArgumentException('First name, username, and password are required.');
        }
        if ($shapeError = self::usernameShapeError($username)) {
            throw new InvalidArgumentException($shapeError);
        }

        return $this->transaction(function () use ($actorId, $actorRole, $account, $targetRoles, $targetRole, $firstName, $lastName, $displayName, $username, $passwordHash): int {
            $roleId = $this->roleId($targetRole);
            $statement = $this->pdo->prepare(
                'INSERT INTO users (first_name, last_name, display_name, username, email, profile_image, password_hash, role_id, must_change_password)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, 1)'
            );
            $statement->execute([
                $firstName,
                $lastName,
                $displayName,
                $username,
                $this->nullableString($account['email'] ?? null),
                $this->nullableString($account['profile_image'] ?? null),
                $passwordHash,
                $roleId,
            ]);
            $userId = (int)$this->pdo->lastInsertId();
            $this->syncUserRoles($userId, $targetRoles, $targetRole);
            $this->audit($actorId, $actorRole, 'User created', $userId, null, $this->auditSnapshot($this->get($userId)));
            return $userId;
        });
    }

    public function update(int $actorId, string $actorRole, int $userId, array $account): array
    {
        return $this->transaction(function () use ($actorId, $actorRole, $userId, $account): array {
            $minimum = new AdministratorAccessMinimum($this->pdo);
            $minimum->lock();
            $before = $this->get($userId, true);
            $this->requireManageable($actorId, $actorRole, $before, true);

            $targetRoles = $account['roles'] ?? ($account['role'] ?? $before['roles']);
            if (in_array('super_admin', array_merge([$before['role_name']], $before['roles']), true)) {
                // Platform governance is one workspace; store workspaces are never assigned to it.
                $targetRole = 'super_admin';
                $targetRoles = ['super_admin'];
            } elseif ($actorRole === 'super_admin') {
                if ((array)$targetRoles !== $before['roles']) {
                    throw new DomainException('Super Administrators cannot change assigned Workspaces.');
                }
                $targetRoles = $before['roles'];
                $targetRole = $before['role_name'];
            } else {
                $targetRoles = $this->requireAssignableRoles($actorRole, $targetRoles);
                $targetRole = $targetRoles[0];
                if ($actorId === $userId && !in_array('admin', $targetRoles, true)) {
                    throw new DomainException('You cannot remove your own Administrator role.');
                }
            }
            $rolesChanged = $targetRole !== $before['role_name'] || $targetRoles !== $before['roles'];
            if ($rolesChanged) {
                $this->requireNoOpenOperationalDuties($userId);
            }
            if (!in_array('admin', $targetRoles, true)) {
                $minimum->requireRemovable($userId);
            }
            $firstName = trim((string)($account['first_name'] ?? ''));
            $lastName = trim((string)($account['last_name'] ?? ''));
            $displayName = trim($firstName . ' ' . $lastName);
            $username = trim((string)($account['username'] ?? ''));
            if (mb_strlen($firstName, 'UTF-8') > 50 || mb_strlen($lastName, 'UTF-8') > 50 || mb_strlen($displayName, 'UTF-8') > 100) {
                throw new InvalidArgumentException('Keep each name part under 51 characters and the full display name under 101 characters.');
            }
            if ($firstName === '' || $username === '') {
                throw new InvalidArgumentException('First name and username are required.');
            }
            if ($shapeError = self::usernameShapeError($username)) {
                throw new InvalidArgumentException($shapeError);
            }

            $parts = ['first_name = ?', 'last_name = ?', 'display_name = ?', 'username = ?', 'role_id = ?'];
            $params = [
                $firstName,
                $lastName,
                $displayName,
                $username,
                $this->roleId($targetRole),
            ];
            if (array_key_exists('profile_image', $account)) {
                $parts[] = 'profile_image = ?';
                $params[] = $this->nullableString($account['profile_image']);
            }
            if ($rolesChanged) {
                $parts[] = 'session_version = session_version + 1';
            }
            $params[] = $userId;
            $statement = $this->pdo->prepare('UPDATE users SET ' . implode(', ', $parts) . ' WHERE user_id = ?');
            $statement->execute($params);
            if ($rolesChanged) {
                $this->pdo->prepare('DELETE FROM password_reset_tokens WHERE user_id = ?')->execute([$userId]);
            }
            $this->syncUserRoles($userId, $targetRoles, $targetRole);

            $after = $this->get($userId);
            $this->audit($actorId, $actorRole, 'User updated', $userId, $this->auditSnapshot($before), $this->auditSnapshot($after));
            return $after;
        });
    }

    public function requestRecoveryEmail(int $actorId, string $actorRole, string $email, string $password, array &$challenge, callable $deliver, bool $staffProfile = false): void
    {
        $user = $this->get($actorId);
        $this->requireRecoveryEmailSetup($actorRole, $user, $staffProfile);
        $now = time();
        if (($challenge['sent_at'] ?? 0) > $now - 60) {
            throw new InvalidArgumentException('Please wait 60 seconds before requesting another code.');
        }
        // Throttle password guesses and failed deliveries as well as successful requests.
        $challenge = ['sent_at' => $now];
        if (!password_verify($password, (string)$user['password_hash'])) {
            throw new InvalidArgumentException('Current password is incorrect.');
        }
        $email = trim($email);
        if (strlen($email) > 100 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new InvalidArgumentException('Enter a valid email address of at most 100 characters.');
        }
        if ($this->existsByColumn('email', $email)) {
            throw new InvalidArgumentException('This email address already belongs to an account.');
        }
        $code = (string)random_int(100000, 999999);
        if (!$deliver($email, $code)) {
            throw new \RuntimeException('The verification email could not be sent. Check email settings and try again.');
        }
        $challenge += [
            'user_id' => $actorId,
            'email' => $email,
            'code_hash' => hash('sha256', $code),
            'password_fingerprint' => hash('sha256', (string)$user['password_hash']),
            'session_version' => (int)$user['session_version'],
            'expires_at' => $now + 900,
            'attempts' => 0,
        ];
    }

    public function verifyRecoveryEmail(int $actorId, string $actorRole, string $code, array &$challenge, bool $staffProfile = false): array
    {
        if (($challenge['user_id'] ?? 0) !== $actorId || ($challenge['expires_at'] ?? 0) <= time()
            || ($challenge['attempts'] ?? 0) >= 5 || !isset($challenge['code_hash'])) {
            throw new InvalidArgumentException('Request a new email verification code. The previous code has expired or reached its attempt limit.');
        }
        $challenge['attempts']++;
        if (!preg_match('/^[0-9]{6}$/D', $code) || !hash_equals($challenge['code_hash'], hash('sha256', $code))) {
            throw new InvalidArgumentException('Incorrect verification code. Check your inbox or request a new code.');
        }
        $after = $this->transaction(function () use ($actorId, $actorRole, $challenge, $staffProfile): array {
            $user = $this->get($actorId, true);
            $this->requireRecoveryEmailSetup($actorRole, $user, $staffProfile);
            if (!hash_equals($challenge['password_fingerprint'], hash('sha256', (string)$user['password_hash']))
                || $challenge['session_version'] !== (int)$user['session_version']) {
                throw new InvalidArgumentException('Your account security changed. Request a new verification code.');
            }
            $statement = $this->pdo->prepare('UPDATE users SET email = ? WHERE user_id = ?'
                . ($staffProfile ? '' : " AND (email IS NULL OR TRIM(email) = '')"));
            $statement->execute([$challenge['email'], $actorId]);
            if ($statement->rowCount() !== 1) {
                throw new DomainException('This account already has an email address. It cannot be changed.');
            }
            $this->pdo->prepare('DELETE FROM password_reset_tokens WHERE user_id = ?')->execute([$actorId]);
            $after = $this->get($actorId);
            $action = $staffProfile ? 'Staff recovery email verified' : 'Super Administrator recovery email verified';
            $this->audit($actorId, $actorRole, $action, $actorId,
                ['email' => $user['email'], 'role' => $user['role_name']],
                ['email' => $after['email'], 'role' => $user['role_name']]);
            return $after;
        });
        $challenge = [];
        return $after;
    }

    private function requireRecoveryEmailSetup(string $actorRole, array $user, bool $staffProfile): void
    {
        if ($staffProfile) {
            if (!in_array($actorRole, ['admin', 'inventory_manager', 'cashier'], true)
                || !in_array($user['role_name'], ['admin', 'inventory_manager', 'cashier'], true)
                || (bool)$user['is_recovery_account'] || $user['status'] !== 'active') {
                throw new DomainException('Recovery email changes are unavailable in this Workspace.');
            }
            return;
        }
        if ($actorRole !== 'super_admin' || $user['role_name'] !== 'super_admin'
            || (bool)$user['is_recovery_account'] || $user['status'] !== 'active') {
            throw new DomainException('Only the primary Super Administrator can set its own recovery email.');
        }
        if (trim((string)$user['email']) !== '') {
            throw new DomainException('This account already has an email address. It cannot be changed.');
        }
    }

    public function setStatus(int $actorId, string $actorRole, int $userId, string $status): array
    {
        if (!in_array($status, ['active', 'disabled'], true)) {
            throw new InvalidArgumentException('Invalid account status.');
        }

        return $this->transaction(function () use ($actorId, $actorRole, $userId, $status): array {
            $minimum = new AdministratorAccessMinimum($this->pdo);
            $minimum->lock();
            $before = $this->get($userId, true);
            $this->requireManageable($actorId, $actorRole, $before, false);
            $changed = $before['status'] !== $status;
            if ($changed && $status === 'disabled') {
                $minimum->requireRemovable($userId);
            }
            if ($changed) {
                if ($status === 'disabled') {
                    $statement = $this->pdo->prepare(
                        'UPDATE users SET status = ?, disabled_at = CURRENT_TIMESTAMP, session_version = session_version + 1 WHERE user_id = ?'
                    );
                } else {
                    $statement = $this->pdo->prepare(
                        'UPDATE users SET status = ?, disabled_at = NULL, session_version = session_version + 1 WHERE user_id = ?'
                    );
                }
                $statement->execute([$status, $userId]);
                $this->pdo->prepare('DELETE FROM password_reset_tokens WHERE user_id = ?')->execute([$userId]);
            }
            $after = $this->get($userId);
            $after['pending_duties'] = $this->pendingDuties($userId);
            if ($changed) {
                if ($status === 'disabled') {
                    $this->notifier->disabledNotice($after['email'] ?? null);
                } else {
                    $this->notifier->enabledNotice($after['email'] ?? null);
                }
            }
            $action = $status === 'disabled' ? 'User disabled' : 'User enabled';
            $this->audit($actorId, $actorRole, $action, $userId, $this->auditSnapshot($before), $this->auditSnapshot($after));
            return $after;
        });
    }

    public function resetPassword(int $actorId, string $actorRole, int $userId, string $passwordHash): void
    {
        if ($passwordHash === '') {
            throw new InvalidArgumentException('A password is required.');
        }
        $this->transaction(function () use ($actorId, $actorRole, $userId, $passwordHash): void {
            $before = $this->get($userId);
            $this->requireManageable($actorId, $actorRole, $before, true);
            $statement = $this->pdo->prepare(
                'UPDATE users SET password_hash = ?, password_changed_at = CURRENT_TIMESTAMP,
                    must_change_password = 1, session_version = session_version + 1 WHERE user_id = ?'
            );
            $statement->execute([$passwordHash, $userId]);
            $this->pdo->prepare('DELETE FROM password_reset_tokens WHERE user_id = ?')->execute([$userId]);
            $this->audit($actorId, $actorRole, 'Password reset', $userId, null, [
                'target_role' => $before['role_name'],
                'roles' => $before['roles'],
                'sessions_revoked' => true,
                'password_change_required' => true,
            ]);
        });
    }

    public function revokeSessions(int $actorId, string $actorRole, int $userId): void
    {
        $this->transaction(function () use ($actorId, $actorRole, $userId): void {
            $target = $this->get($userId);
            $this->requireManageable($actorId, $actorRole, $target, false);
            $this->pdo->prepare('UPDATE users SET session_version = session_version + 1 WHERE user_id = ?')->execute([$userId]);
            $this->audit($actorId, $actorRole, 'Sessions revoked', $userId, null, [
                'target_role' => $target['role_name'],
                'roles' => $target['roles'],
                'sessions_revoked' => true,
            ]);
        });
    }

    public function pendingDuties(int $userId): array
    {
        $openShifts = [];
        $openGcash = [];
        $handoverLinks = [];

        try {
            $stmt = $this->pdo->prepare("SELECT shift_id, register_id, opened_at FROM cashier_shifts WHERE cashier_id = ? AND status = 'open'");
            $stmt->execute([$userId]);
            while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                $shiftId = (int)$row['shift_id'];
                $url = "components/administrator/shift_report.php?shift_id={$shiftId}";
                $openShifts[] = [
                    'shift_id' => $shiftId,
                    'register_id' => (int)($row['register_id'] ?? 1),
                    'opened_at' => $row['opened_at'],
                    'handover_url' => $url,
                ];
                $handoverLinks[] = [
                    'type' => 'shift',
                    'label' => "Open Shift #{$shiftId}",
                    'url' => $url,
                ];
            }
        } catch (Throwable) {
        }

        try {
            $stmt = $this->pdo->prepare("SELECT session_id, shift_id, opened_at FROM gcash_service_sessions WHERE cashier_id = ? AND status = 'open'");
            $stmt->execute([$userId]);
            while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                $sessionId = (int)$row['session_id'];
                $url = "components/administrator/gcash_overview.php?session_id={$sessionId}";
                $openGcash[] = [
                    'session_id' => $sessionId,
                    'shift_id' => (int)$row['shift_id'],
                    'opened_at' => $row['opened_at'],
                    'handover_url' => $url,
                ];
                $handoverLinks[] = [
                    'type' => 'gcash',
                    'label' => "Open GCash Session #{$sessionId}",
                    'url' => $url,
                ];
            }
        } catch (Throwable) {
        }

        return [
            'has_pending_duties' => (!empty($openShifts) || !empty($openGcash)),
            'open_shifts' => $openShifts,
            'open_gcash_sessions' => $openGcash,
            'handover_links' => $handoverLinks,
        ];
    }

    public function accountLockStatus(int $userId): array
    {
        $statement = $this->pdo->prepare("SELECT COUNT(*) FROM cashier_shifts WHERE cashier_id = ? AND status = 'open'");
        $statement->execute([$userId]);
        $openShifts = (int)$statement->fetchColumn();
        $statement = $this->pdo->prepare("SELECT COUNT(*) FROM gcash_service_sessions WHERE cashier_id = ? AND status = 'open'");
        $statement->execute([$userId]);
        $openGcashSessions = (int)$statement->fetchColumn();
        $reasons = [];
        if ($openShifts > 0) $reasons[] = 'open shift';
        if ($openGcashSessions > 0) $reasons[] = 'open GCash session';
        return [
            'locked' => $reasons !== [],
            'open_shifts' => $openShifts,
            'open_gcash_sessions' => $openGcashSessions,
            'reason' => $reasons === [] ? '' : 'Role access cannot be changed while this account has an ' . implode(', ', $reasons) . '. Close or hand over the open duties first.',
        ];
    }

    private function requireNoOpenOperationalDuties(int $userId): void
    {
        $status = $this->accountLockStatus($userId);
        if ($status['locked']) {
            throw new DomainException($status['reason']);
        }
    }

    public function delete(int $actorId, string $actorRole, int $userId, bool $confirmed = false): void
    {
        throw new DomainException(self::DELETION_DISABLED_MESSAGE);
    }

    private function requireAssignableRole(string $actorRole, string $targetRole): string
    {
        if ($targetRole === '' || $targetRole === 'super_admin' || $targetRole === 'seller'
            || !$this->policy->allows($actorRole, RoleCapabilityPolicy::ASSIGN_ROLES, $targetRole)
        ) {
            throw new DomainException('Your account cannot assign the selected role.');
        }
        return $targetRole;
    }

    private function requireAssignableRoles(string $actorRole, mixed $targetRoles): array
    {
        $roles = is_array($targetRoles) ? $targetRoles : [$targetRoles];
        $roles = array_values(array_unique(array_filter(array_map(static fn($role): string => trim((string)$role), $roles))));
        if ($roles === []) {
            throw new DomainException('Please choose at least one role.');
        }
        foreach ($roles as $role) {
            $this->requireAssignableRole($actorRole, $role);
        }
        return $roles;
    }

    public function canManageAccount(int $actorId, string $actorRole, array $target): bool
    {
        try {
            $this->requireManageable($actorId, $actorRole, $target, true);
            return true;
        } catch (DomainException) {
            return false;
        }
    }

    public function canViewPicture(int $actorId, string $actorRole, array $target): bool
    {
        return !(bool)($target['is_recovery_account'] ?? false)
            && ($actorId === (int)$target['user_id'] || $this->canManageAccount($actorId, $actorRole, $target));
    }

    public function removePicture(int $actorId, string $actorRole, int $userId, ProfileImageStorage $storage): array
    {
        // Own the commit so storage can restore the old bytes if the commit fails.
        if ($this->pdo->inTransaction()) {
            throw new DomainException('Finish the current account change before removing its picture.');
        }
        $this->pdo->beginTransaction();
        try {
            if ((bool)$this->get($actorId)['is_recovery_account']) {
                throw new DomainException('Recovery Account picture management is unavailable.');
            }
            $before = $this->get($userId, true);
            $this->requireManageable($actorId, $actorRole, $before, true);
            $storage->remove($before['profile_image'], function () use ($actorId, $actorRole, $userId, $before): void {
                $this->pdo->prepare('UPDATE users SET profile_image = NULL WHERE user_id = ?')->execute([$userId]);
                $this->audit($actorId, $actorRole, 'User profile picture removal', $userId,
                    $this->auditSnapshot($before), $this->auditSnapshot($this->get($userId)));
            }, fn() => $this->pdo->commit());
            return $this->get($userId);
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $exception;
        }
    }

    private function requireManageable(int $actorId, string $actorRole, array $target, bool $allowProtectedSelf): void
    {
        if ((bool)($target['is_recovery_account'] ?? false)) {
            throw new DomainException('The Recovery Account can be managed only through the offline recovery procedure.');
        }
        $targetRoles = array_values(array_unique(array_merge([$target['role_name']], array_map('strval', $target['roles'] ?? []))));
        if ($actorId !== (int)$target['user_id'] && in_array('super_admin', $targetRoles, true)) {
            throw new DomainException('This privileged account is protected.');
        }
        if ($actorRole === 'super_admin' && $actorId !== (int)$target['user_id']) {
            if (!in_array('admin', $targetRoles, true)) {
                throw new DomainException('Super Administrators cannot manage staff accounts without Administrator access.');
            }
        }
        foreach ($targetRoles as $targetRole) {
            if ($actorRole === 'super_admin' && in_array('admin', $targetRoles, true) && $targetRole !== 'super_admin') {
                continue;
            }
            if (!$this->policy->allows($actorRole, RoleCapabilityPolicy::MANAGE_USERS, $targetRole)) {
                throw new DomainException('Your account cannot manage this privileged user.');
            }
        }
        $targetRole = (string)$target['role_name'];
        if (in_array('super_admin', $targetRoles, true) && (!$allowProtectedSelf || $actorId !== (int)$target['user_id'])) {
            throw new DomainException('The Super Administrator account is protected.');
        }
        if (!$allowProtectedSelf && $actorId === (int)$target['user_id']) {
            throw new DomainException('You cannot revoke or disable your current session.');
        }
    }

    private function roleId(string $role): int
    {
        $statement = $this->pdo->prepare("SELECT role_id FROM roles WHERE role_name = ? AND role_name <> 'seller'");
        $statement->execute([$role]);
        $roleId = (int)$statement->fetchColumn();
        if ($roleId <= 0) {
            throw new InvalidArgumentException('Please choose a valid role.');
        }
        return $roleId;
    }

    private function roleNamesForUser(int $userId, string $fallbackRole, bool $lock = false): array
    {
        try {
            $statement = $this->pdo->prepare(
                "SELECT r.role_name
                 FROM user_roles ur
                 JOIN roles r ON r.role_id = ur.role_id
                 WHERE ur.user_id = ? AND r.role_name <> 'seller'
                 ORDER BY ur.is_primary DESC, r.role_id" . ($lock && $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '')
            );
            $statement->execute([$userId]);
            $roles = array_values(array_unique(array_map('strval', $statement->fetchAll(PDO::FETCH_COLUMN))));
            if ($roles !== []) {
                return $roles;
            }
        } catch (Throwable $exception) {
            if ($lock) throw $exception;
        }
        return [$fallbackRole];
    }

    private function syncUserRoles(int $userId, array $roles, string $primaryRole): void
    {
        $this->pdo->prepare('DELETE FROM user_roles WHERE user_id = ?')->execute([$userId]);
        $statement = $this->pdo->prepare(
            'INSERT INTO user_roles (user_id, role_id, is_primary) VALUES (?, ?, ?)'
        );
        foreach ($roles as $role) {
            $statement->execute([$userId, $this->roleId($role), $role === $primaryRole ? 1 : 0]);
        }
    }

    private function audit(int $actorId, string $actorRole, string $action, int $recordId, ?array $before, ?array $after): void
    {
        $statement = $this->pdo->prepare(
            'INSERT INTO activity_log (user_id, action, category, module, record_id, previous_value, new_value, ip_address)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $payload = $after ?? [];
        $payload['actor_role'] = $actorRole;
        $targetRoles = array_merge(
            (array)($before['roles'] ?? []),
            [(string)($before['role'] ?? $before['target_role'] ?? '')],
            (array)($payload['roles'] ?? []),
            [(string)($payload['role'] ?? $payload['target_role'] ?? '')]
        );
        $category = in_array('super_admin', $targetRoles, true)
            ? AuditRecordCategory::SECURITY
            : AuditRecordCategory::STORE_OPERATION;
        $statement->execute([
            $actorId,
            $action,
            $category,
            'User Access',
            $recordId,
            $before === null ? null : json_encode($before, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            'system',
        ]);
    }

    private function auditSnapshot(array $user): array
    {
        return [
            'user_id' => (int)$user['user_id'],
            'username' => (string)$user['username'],
            'role' => (string)$user['role_name'],
            'roles' => array_values(array_map('strval', $user['roles'] ?? [$user['role_name']])),
            'status' => (string)$user['status'],
        ];
    }

    private function nullableString($value): ?string
    {
        $value = trim((string)$value);
        return $value === '' ? null : $value;
    }

    private function transaction(callable $operation)
    {
        $started = !$this->pdo->inTransaction();
        if ($started) {
            $this->pdo->beginTransaction();
        }
        try {
            $result = $operation();
            if ($started) {
                $this->pdo->commit();
            }
            return $result;
        } catch (Throwable $exception) {
            if ($started && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }
}
