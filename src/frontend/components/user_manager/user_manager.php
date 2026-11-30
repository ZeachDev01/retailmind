<?php
require_once __DIR__ . '/../../../backend/includes/auth.php';
require_once __DIR__ . '/../../../backend/includes/functions.php';
require_capability(\App\Authorization\RoleCapabilityPolicy::MANAGE_USERS);

use App\Authorization\RoleCapabilityPolicy;
use App\Authorization\DormancyStatusTab;
use App\Authorization\AdministratorAccessMinimum;
use App\Services\UserLifecycleService;
$lifecycle = new UserLifecycleService($pdo, role_capability_policy());
$dormancyStatusTab = new DormancyStatusTab($pdo);
$actorId = (int)$_SESSION['user_id'];
$actorRole = (string)current_role();
$pageTitle = $actorRole === 'super_admin' ? 'Users & Access' : 'Store Staff';
$message = (string)($_SESSION['_recovery_email_message'] ?? '');
unset($_SESSION['_recovery_email_message']);
$messageClass = $message === '' ? '' : 'tag-success';
$createFormSubmitted = false;
$createSucceeded = false;
$createFormValues = ['first_name' => '', 'last_name' => '', 'username' => '', 'email' => '', 'role_ids' => []];

function display_label(string $value): string
{
    return ucwords(str_replace(['_', '-'], ' ', strtolower(trim($value))));
}

function display_person_name(string $value): string
{
    $value = trim($value);
    return $value === strtoupper($value) ? ucwords(strtolower($value)) : $value;
}

function role_name_for_id(PDO $pdo, int $roleId): ?string
{
    $statement = $pdo->prepare("SELECT role_name FROM roles WHERE role_id = ? AND role_name <> 'seller'");
    $statement->execute([$roleId]);
    $role = $statement->fetchColumn();
    return $role === false ? null : (string)$role;
}

function role_names_for_ids(PDO $pdo, array $roleIds): array
{
    $roles = [];
    foreach (array_values(array_unique(array_map('intval', $roleIds))) as $roleId) {
        $role = role_name_for_id($pdo, $roleId);
        if ($role !== null) {
            $roles[] = $role;
        }
    }
    return $roles;
}

$action = (string)($_POST['action'] ?? '');
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && in_array($action, ['request_recovery_email', 'verify_recovery_email'], true)) {
    csrf_verify();
    header('Content-Type: application/json; charset=UTF-8');
    $_SESSION['_superadmin_email_challenge'] ??= [];
    $challenge = &$_SESSION['_superadmin_email_challenge'];
    try {
        if ((int)($_POST['user_id'] ?? 0) !== $actorId) {
            throw new DomainException('You can set only your own recovery email.');
        }
        if ($action === 'request_recovery_email') {
            $lifecycle->requestRecoveryEmail($actorId, $actorRole, (string)($_POST['email'] ?? ''), (string)($_POST['current_password'] ?? ''), $challenge,
                static function (string $email, string $code): bool {
                    $body = "Your RetailMind recovery email verification code is: {$code}\n\nThis code expires in 15 minutes. After verification, this email address cannot be changed.\n\nIf you did not request this, do not share this code.";
                    return send_email_notification($email, 'RetailMind recovery email verification', $body);
                });
            echo json_encode(['message' => 'Code sent. Enter it below to save and permanently lock this email.', 'email' => $challenge['email']]);
        } else {
            $lifecycle->verifyRecoveryEmail($actorId, $actorRole, trim((string)($_POST['code'] ?? '')), $challenge);
            $_SESSION['_recovery_email_message'] = 'Recovery email verified and saved. This email cannot be changed.';
            echo json_encode(['verified' => true]);
        }
    } catch (InvalidArgumentException | DomainException $exception) {
        http_response_code(422);
        echo json_encode(['error' => $exception->getMessage()]);
    } catch (Throwable $exception) {
        http_response_code(500);
        echo json_encode(['error' => \App\Support\OperatorAlert::message($exception, 'The recovery email could not be saved or sent. Check email settings and try again.')]);
    }
    exit;
}
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET' && (string)($_GET['action'] ?? '') === 'availability') {
    header('Content-Type: application/json; charset=UTF-8');
    try {
        $availability = $lifecycle->availability($actorRole, (string)($_GET['username'] ?? ''), (string)($_GET['email'] ?? ''));
    } catch (DomainException $exception) {
        http_response_code(403);
        echo json_encode(['error' => 'Access denied.']);
        exit;
    }
    echo json_encode(['username_taken' => $availability['username_taken'], 'email_taken' => $availability['email_taken']]);
    exit;
}
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    profile_image_check_request_size();
    csrf_verify();
    try {
        if ($action === 'remove_profile_image') {
            $userId = (int)($_POST['user_id'] ?? 0);
            $lifecycle->removePicture($actorId, $actorRole, $userId, profile_image_storage());
            if ($userId === $actorId) $_SESSION['profile_image'] = null;
            $message = 'Profile picture removed. Initials are now shown.';
            $messageClass = 'tag-success';
        } elseif ($action === 'create') {
            $createFormSubmitted = true;
            $firstName = trim((string)($_POST['first_name'] ?? ''));
            $lastName = trim((string)($_POST['last_name'] ?? ''));
            $createFormValues = [
                'first_name' => $firstName,
                'last_name' => $lastName,
                'username' => trim((string)($_POST['username'] ?? '')),
                'email' => trim((string)($_POST['email'] ?? '')),
                'role_ids' => array_map('strval', (array)($_POST['role_ids'] ?? [])),
            ];
            $password = (string)($_POST['password'] ?? '');
            if ($passwordError = password_policy_error($password)) {
                throw new InvalidArgumentException($passwordError);
            }
            $selectedRoles = role_names_for_ids($pdo, (array)($_POST['role_ids'] ?? []));
            if ($selectedRoles === []) {
                throw new InvalidArgumentException('Please choose at least one valid role template.');
            }
            $profileImage = profile_image_storage()->store($_FILES['profile_image'] ?? null);
            try {
                $lifecycle->create($actorId, $actorRole, [
                    'first_name' => $firstName,
                    'last_name' => $lastName,
                    'username' => $createFormValues['username'],
                    'email' => $createFormValues['email'],
                    'profile_image' => $profileImage,
                    'password_hash' => password_hash($password, PASSWORD_DEFAULT),
                    'roles' => $selectedRoles,
                ]);
                $createSucceeded = true;
            } catch (Throwable $exception) {
                if ($profileImage !== null) profile_image_storage()->delete($profileImage);
                throw $exception;
            }
            $message = 'User created successfully in the Store.';
            $messageClass = 'tag-success';
            if ($actorRole === 'super_admin') {
                try {
                    $emailSent = send_email_notification(
                        $createFormValues['email'],
                        'Your RetailMind Administrator account is ready',
                        "Hi {$firstName},\n\nYour Super Administrator has created your RetailMind Administrator account.\n\nUsername: {$createFormValues['username']}\nTemporary password: {$password}\n\nSign in using the Store link provided by your Super Administrator. You must change this temporary password at your first sign-in before you can access RetailMind.\n\nKeep these details private. If you were not expecting this account, contact your Super Administrator.",
                        administrator_welcome_email_html($firstName, $createFormValues['username'], $password)
                    );
                } catch (Throwable $exception) {
                    $emailSent = false;
                }
                $message = $emailSent
                    ? 'Administrator account created. Welcome email submitted for delivery.'
                    : 'Administrator account created, but the welcome email could not be sent. Check Brevo settings and share the temporary sign-in details securely. Do not create the account again.';
                $messageClass = $emailSent ? 'tag-success' : 'tag-warning';
            }
            $createFormValues = ['first_name' => '', 'last_name' => '', 'username' => '', 'email' => '', 'role_ids' => []];
        } elseif ($action === 'update') {
            $pdo->beginTransaction();
            (new AdministratorAccessMinimum($pdo))->lock();
            $userId = (int)($_POST['user_id'] ?? 0);
            $before = $lifecycle->get($userId);
            $firstName = trim((string)($_POST['first_name'] ?? ''));
            $lastName = trim((string)($_POST['last_name'] ?? ''));
            $selectedRoles = role_names_for_ids($pdo, (array)($_POST['role_ids'] ?? []));
            if ($selectedRoles === [] && !($before['role_name'] === 'super_admin'
                && $actorRole === 'super_admin' && $userId === $actorId
                && ($_POST['role_access_present'] ?? '') === '1')) {
                $selectedRoles = (array)($before['roles'] ?? [$before['role_name']]);
            }
            $account = [
                'first_name' => $firstName,
                'last_name' => $lastName,
                'username' => trim((string)($_POST['username'] ?? '')),
                'email' => trim((string)($_POST['email'] ?? '')),
                'roles' => $selectedRoles,
            ];
            $newPassword = (string)($_POST['new_password'] ?? '');
            if ($newPassword !== '' && ($passwordError = password_policy_error($newPassword))) {
                throw new InvalidArgumentException($passwordError);
            }
            $newProfileImage = null;
            if (\App\Services\ProfileImageStorage::hasUpload($_FILES['profile_image'] ?? null)) {
                $newProfileImage = profile_image_storage()->store($_FILES['profile_image']);
                $account['profile_image'] = $newProfileImage;
            } elseif (isset($_POST['remove_profile_image'])) {
                throw new InvalidArgumentException('Use Remove picture to remove the current picture separately.');
            }
            $after = $lifecycle->update($actorId, $actorRole, $userId, $account);
            if ($newPassword !== '') {
                $lifecycle->resetPassword($actorId, $actorRole, $userId, password_hash($newPassword, PASSWORD_DEFAULT));
            }
            $requestedStatus = (string)($_POST['status'] ?? $before['status']);
            if ($requestedStatus !== $before['status']) {
                $lifecycle->setStatus($actorId, $actorRole, $userId, $requestedStatus);
            }
            $pdo->commit();
            $newProfileImage = null;
            if (array_key_exists('profile_image', $account) && !empty($before['profile_image']) && $before['profile_image'] !== ($after['profile_image'] ?? null)) {
                profile_image_storage()->delete((string)$before['profile_image']);
            }
            if ($userId === $actorId) {
                $_SESSION['display_name'] = $after['display_name'];
                $_SESSION['profile_image'] = $after['profile_image'] ?? null;
            }
            $message = 'User account updated successfully.';
            $messageClass = 'tag-success';
        } elseif ($action === 'delete') {
            $lifecycle->delete($actorId, $actorRole, (int)($_POST['user_id'] ?? 0), ($_POST['confirm_delete'] ?? '') === '1');
        } elseif ($action === 'toggle') {
            $userId = (int)($_POST['user_id'] ?? 0);
            $target = $lifecycle->get($userId);
            $lifecycle->setStatus($actorId, $actorRole, $userId, $target['status'] === 'active' ? 'disabled' : 'active');
            $message = 'User status updated and active sessions revoked.';
            $messageClass = 'tag-success';
        } elseif ($action === 'revoke_sessions') {
            $lifecycle->revokeSessions($actorId, $actorRole, (int)($_POST['user_id'] ?? 0));
            $message = 'Active sessions revoked.';
            $messageClass = 'tag-success';
        }
    } catch (PDOException $exception) {
        $accountFailureMessage = 'Unable to save the account. Username or email may already exist. Tell your Administrator if this keeps happening.';
        if ($pdo->inTransaction()) $pdo->rollBack();
        if (!empty($newProfileImage)) profile_image_storage()->delete($newProfileImage);
        $message = \App\Support\OperatorAlert::message($exception, $action === 'remove_profile_image'
            ? 'The profile picture could not be removed. Please try again. Tell your Administrator if this keeps happening.'
            : $accountFailureMessage);
        $messageClass = 'tag-warning';
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        if (!empty($newProfileImage)) profile_image_storage()->delete($newProfileImage);
        $message = \App\Support\OperatorAlert::message($exception, 'The account could not be saved. Check the details and try again. Tell your Administrator if this keeps happening.');
        $messageClass = 'tag-warning';
    }
}

$roles = array_values(array_filter(
    $pdo->query("SELECT role_id, role_name FROM roles WHERE role_name <> 'seller' ORDER BY role_id")->fetchAll(PDO::FETCH_ASSOC),
    static fn(array $role): bool => has_capability(RoleCapabilityPolicy::MANAGE_USERS, (string)$role['role_name'])
        && $role['role_name'] !== 'super_admin'
));
$users = $pdo->query(
    "SELECT u.*, r.role_name,
            COALESCE(GROUP_CONCAT(DISTINCT ar.role_name ORDER BY ur.is_primary DESC, ar.role_id SEPARATOR ','), r.role_name) AS assigned_roles,
            COALESCE(GROUP_CONCAT(DISTINCT ar.role_id ORDER BY ur.is_primary DESC, ar.role_id SEPARATOR ','), u.role_id) AS assigned_role_ids
     FROM users u
     JOIN roles r ON r.role_id = u.role_id
     LEFT JOIN user_roles ur ON ur.user_id = u.user_id
     LEFT JOIN roles ar ON ar.role_id = ur.role_id AND ar.role_name <> 'seller'
     WHERE u.is_recovery_account = 0
     GROUP BY u.user_id
     ORDER BY u.created_at DESC, u.user_id DESC"
)->fetchAll(PDO::FETCH_ASSOC);
$totalRows = count($users);
$activeCount = count(array_filter($users, static fn(array $user): bool => $user['status'] === 'active'));
$disabledCount = $totalRows - $activeCount;
$pageSize = filter_var($_GET['length'] ?? 15, FILTER_VALIDATE_INT);
$pageSize = in_array($pageSize, [10, 15, 25, 50, 100], true) ? $pageSize : 15;
$totalPages = max(1, (int)ceil($totalRows / $pageSize));
$page = filter_var($_GET['page'] ?? 1, FILTER_VALIDATE_INT);
$page = is_int($page) ? min(max(1, $page), $totalPages) : 1;
$hasNext = $page < $totalPages;
$users = array_slice($users, ($page - 1) * $pageSize, $pageSize);
$paginationFilters = [];
$paginationLabel = 'User account pages';
$url = static fn(array $params): string => app_url('components/user_manager/user_manager.php?' . http_build_query($params + ['length' => $pageSize]));
$lastAdministratorId = (new AdministratorAccessMinimum($pdo))->lastAdministratorId();
?>
<!DOCTYPE html>
<html lang="en">
<head><?php retailmind_theme_head(); ?>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars($pageTitle) ?></title>
    <link rel="stylesheet" href="<?= htmlspecialchars(app_url('assets/vendor/bootstrap-icons/bootstrap-icons.min.css')) ?>" data-bootstrap-icons>
    <link rel="stylesheet" href="<?= htmlspecialchars(theme_url('assets/css/style.css') . '?v=' . filemtime(__DIR__ . '/../../assets/css/style.css')) ?>">
    <link rel="stylesheet" href="<?= htmlspecialchars(app_url('assets/css/avatars.css')) ?>?v=<?= (int)@filemtime(__DIR__ . '/../../assets/css/avatars.css') ?>" data-avatar-styles>
</head>
<body class="manage-users-page">
<div class="app-shell">
    <?php include __DIR__ . '/../sidebar.php'; ?>
    <main class="main-content">
        <header class="topbar">
            <div><h1><?= htmlspecialchars($pageTitle) ?></h1><p class="page-subtitle">Manage staff accounts and permissions.</p></div>
        </header>
        <?php if ($message): ?><div class="alert <?= htmlspecialchars($messageClass) ?>" role="status"><?= htmlspecialchars($message) ?></div><?php endif; ?>
        <div class="card-grid">
            <article class="stat-card with-icon"><span class="stat-icon"><i class="bi bi-people-fill" aria-hidden="true"></i></span><div class="value"><?= $totalRows ?></div><div class="label">Total Users</div></article>
            <article class="stat-card with-icon success"><span class="stat-icon"><i class="bi bi-person-check-fill" aria-hidden="true"></i></span><div class="value"><?= $activeCount ?></div><div class="label">Active Users</div></article>
            <article class="stat-card with-icon <?= $disabledCount ? 'warning' : '' ?>"><span class="stat-icon"><i class="bi bi-person-x-fill" aria-hidden="true"></i></span><div class="value"><?= $disabledCount ?></div><div class="label">Disabled Users</div></article>
        </div>
        <section class="dashboard-section manage-users-list" id="usersPanel">
            <div class="section-header">
                <div><h2 id="usersHeading">Store accounts</h2></div>
                <button type="button" class="btn manage-users-primary manage-users-section-action" id="openUserModal"><i class="bi bi-person-plus" aria-hidden="true"></i> Add Staff User</button>
            </div>
            <div class="table-wrap" role="region" aria-labelledby="usersHeading" tabindex="0">
                <table class="users-table" aria-label="User accounts">
                    <thead><tr><th scope="col">Name</th><th scope="col">Email</th><th scope="col">Role</th><th scope="col">Status</th><th scope="col">Password</th><th scope="col">Action</th></tr></thead>
                    <tbody>
                    <?php if ($users === []): ?>
                        <tr class="table-empty-row"><td colspan="6" class="text-muted">No staff accounts registered yet.</td></tr>
                    <?php endif; ?>
                    <?php foreach ($users as $user):
                        $pictureTarget = $user;
                        $pictureTarget['roles'] = explode(',', (string)($user['assigned_roles'] ?? $user['role_name']));
                        $canManage = !(bool)($_SESSION['is_recovery_account'] ?? false)
                            && $lifecycle->canManageAccount($actorId, $actorRole, $pictureTarget);
                        $isSelf = (int)$user['user_id'] === $actorId;
                        $isSuper = in_array('super_admin', array_merge([$user['role_name']], $pictureTarget['roles']), true);
                        $isLastAdministrator = (int)$user['user_id'] === $lastAdministratorId;
                        $hasImage = !empty($user['profile_image']) && profile_image_storage()->exists((string)$user['profile_image']);
                        $canViewImage = $hasImage && $lifecycle->canViewPicture($actorId, $actorRole, $pictureTarget);
                        $statusView = $dormancyStatusTab->view($user);
                        $displayName = display_person_name((string)$user['display_name']);
                        $pendingDuties = $lifecycle->pendingDuties((int)$user['user_id']);
                        $accountLock = $lifecycle->accountLockStatus((int)$user['user_id']);
                    ?>
                        <tr>
                            <td><div class="user-name-cell"><?= profile_avatar_html((int)$user['user_id'], (string)$user['display_name'], $canViewImage ? ($user['profile_image'] ?? null) : null, 'user-avatar') ?><strong><?= htmlspecialchars($displayName) ?></strong></div></td>
                            <td><?= htmlspecialchars((string)($user['email'] ?: $user['username'])) ?></td>
                            <td><?= htmlspecialchars(implode(', ', array_map('display_label', array_filter(explode(',', (string)($user['assigned_roles'] ?? $user['role_name'])))))) ?></td>
                            <td><span class="<?= $user['status'] === 'active' ? 'tag-success' : 'tag-warning' ?>"><?= htmlspecialchars(display_label((string)$user['status'])) ?></span></td>
                            <td><?= ((int)($user['must_change_password'] ?? 0) === 1) ? '<span class="tag-warning">Change required</span>' : '<span class="tag-success">Current</span>' ?></td>
                            <td class="action-cell">
                                <?php if ($isLastAdministrator): ?><span class="field-help">Last active Administrator</span><?php endif; ?>
                                <?php if (!$canManage): ?>
                                    <span class="user-protected-label"><i class="bi bi-lock-fill" aria-hidden="true"></i> Protected</span>
                                <?php else: ?>
                                    <button type="button" class="btn btn-secondary btn-small open-user-drawer"
                                        aria-label="Manage <?= htmlspecialchars($displayName, ENT_QUOTES, 'UTF-8') ?>"
                                        data-user-id="<?= (int)$user['user_id'] ?>"
                                        data-first-name="<?= htmlspecialchars((string)($user['first_name'] ?? ''), ENT_QUOTES, 'UTF-8') ?>"
                                        data-last-name="<?= htmlspecialchars((string)($user['last_name'] ?? ''), ENT_QUOTES, 'UTF-8') ?>"
                                        data-name-review="<?= empty($user['first_name']) ? '1' : '0' ?>"
                                        data-username="<?= htmlspecialchars((string)$user['username'], ENT_QUOTES, 'UTF-8') ?>"
                                        data-email="<?= htmlspecialchars((string)($user['email'] ?? ''), ENT_QUOTES, 'UTF-8') ?>"
                                        data-role-id="<?= (int)$user['role_id'] ?>"
                                        data-role-ids="<?= htmlspecialchars((string)($user['assigned_role_ids'] ?? $user['role_id']), ENT_QUOTES, 'UTF-8') ?>"
                                        data-status="<?= htmlspecialchars((string)$user['status']) ?>"
                                        data-is-last-administrator="<?= $isLastAdministrator ? '1' : '0' ?>"
                                        data-last-login="<?= htmlspecialchars($statusView['last_login'], ENT_QUOTES, 'UTF-8') ?>"
                                        data-auto-disable-date="<?= htmlspecialchars((string)($statusView['auto_disable_date'] ?? ''), ENT_QUOTES, 'UTF-8') ?>"
                                        data-policy-disabled="<?= htmlspecialchars((string)($statusView['policy_disabled_line'] ?? ''), ENT_QUOTES, 'UTF-8') ?>"
                                        data-is-self="<?= $isSelf ? '1' : '0' ?>" data-is-super-admin="<?= $isSuper ? '1' : '0' ?>"
                                        data-profile-initials="<?= htmlspecialchars(profile_initials((string)$user['display_name'])) ?>"
                                        data-profile-url="<?= $canViewImage ? htmlspecialchars(profile_image_url((int)$user['user_id'])) : '' ?>"
                                        data-has-profile-image="<?= $hasImage ? '1' : '0' ?>"
                                        data-account-locked="<?= $accountLock['locked'] ? '1' : '0' ?>"
                                        data-account-lock-reason="<?= htmlspecialchars($accountLock['reason'], ENT_QUOTES, 'UTF-8') ?>"
                                        data-pending-duties="<?= htmlspecialchars(json_encode($pendingDuties), ENT_QUOTES, 'UTF-8') ?>">Manage</button>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php $rows = $users; require __DIR__ . '/../../../backend/app/Views/table_pagination.php'; ?>
        </section>
    </main>
</div>
<?php include __DIR__ . '/modals/manage_user_modal.php'; ?>
<?php include __DIR__ . '/modals/add_user_modal.php'; ?>
<script src="<?= htmlspecialchars(app_url('assets/js/password-feedback.js')) ?>"></script>
<script src="<?= htmlspecialchars(app_url('assets/js/password-criteria.js')) ?>"></script>
<script src="<?= htmlspecialchars(app_url('assets/js/store-staff-availability.js')) ?>"></script>
<script>
document.addEventListener('DOMContentLoaded', function () {
    const addOverlay = document.getElementById('userModalOverlay');
    const drawerOverlay = document.getElementById('userDrawerOverlay');
    const resetPasswordToggles = (root) => {
        (root || document).querySelectorAll('[data-password-toggle]').forEach(toggle => {
            const input = document.getElementById(toggle.dataset.passwordToggle);
            if (input) input.type = 'password';
            toggle.setAttribute('aria-label', 'Show password');
            toggle.setAttribute('aria-pressed', 'false');
            const icon = toggle.querySelector('i');
            if (icon) {
                icon.classList.remove('bi-eye-slash');
                icon.classList.add('bi-eye');
            }
        });
    };
    const setOpen = (overlay, open) => {
        if (!overlay) return;
        if (!open) resetPasswordToggles(overlay);
        if (open) {
            if (window.RetailMindUI?.openOverlay) {
                RetailMindUI.openOverlay(overlay);
            } else {
                overlay.classList.add('open');
                overlay.setAttribute('aria-hidden', 'false');
                document.body.classList.add('no-scroll');
            }
        } else {
            if (window.RetailMindUI?.closeOverlay) {
                RetailMindUI.closeOverlay(overlay);
            } else {
                overlay.classList.remove('open');
                overlay.setAttribute('aria-hidden', 'true');
                document.body.classList.remove('no-scroll');
            }
        }
    };
    document.getElementById('openUserModal')?.addEventListener('click', () => setOpen(addOverlay, true));
    document.querySelectorAll('#closeUserModal, #cancelUserModal').forEach(button => button.addEventListener('click', () => setOpen(addOverlay, false)));
    document.querySelectorAll('#closeUserDrawer, #cancelUserDrawer').forEach(button => button.addEventListener('click', () => setOpen(drawerOverlay, false)));

    const createProfileImage = document.getElementById('createProfileImage');
    const createRemoveProfileImage = document.getElementById('createRemoveProfileImage');
    createProfileImage.addEventListener('change', () => {
        createRemoveProfileImage.hidden = createProfileImage.files.length === 0;
    });
    createRemoveProfileImage.addEventListener('click', () => {
        createProfileImage.value = '';
        createRemoveProfileImage.hidden = true;
        createProfileImage.focus();
    });

    const drawerTabs = Array.from(document.querySelectorAll('[data-user-drawer-tab]'));
    const drawerPanels = Array.from(document.querySelectorAll('[data-user-drawer-panel]'));
    let activeUserTabIndex = 0;
    function selectDrawerTab(name, focusTab = false) {
        const nextIndex = drawerTabs.findIndex(tab => tab.dataset.userDrawerTab === name);
        const isForward = nextIndex >= activeUserTabIndex;
        drawerTabs.forEach(tab => {
            const selected = tab.dataset.userDrawerTab === name;
            tab.classList.toggle('is-active', selected);
            tab.setAttribute('aria-selected', selected ? 'true' : 'false');
            tab.setAttribute('tabindex', selected ? '0' : '-1');
            if (selected && focusTab) tab.focus();
        });
        drawerPanels.forEach(panel => {
            const isTarget = panel.dataset.userDrawerPanel === name;
            if (isTarget && panel.hidden) {
                panel.hidden = false;
                panel.classList.toggle('is-active', true);
                panel.classList.remove('anim-panel-in-right', 'anim-panel-in-left');
                panel.classList.add(isForward ? 'anim-panel-in-right' : 'anim-panel-in-left');
            } else if (!isTarget) {
                panel.hidden = true;
                panel.classList.remove('is-active', 'anim-panel-in-right', 'anim-panel-in-left');
            }
        });
        if (nextIndex >= 0) activeUserTabIndex = nextIndex;
    }
    drawerTabs.forEach((tab, index) => {
        tab.addEventListener('click', () => selectDrawerTab(tab.dataset.userDrawerTab));
        tab.addEventListener('keydown', (event) => {
            let nextIndex = -1;
            if (event.key === 'ArrowRight') nextIndex = (index + 1) % drawerTabs.length;
            else if (event.key === 'ArrowLeft') nextIndex = (index - 1 + drawerTabs.length) % drawerTabs.length;
            else if (event.key === 'Home') nextIndex = 0;
            else if (event.key === 'End') nextIndex = drawerTabs.length - 1;
            if (nextIndex >= 0) {
                event.preventDefault();
                selectDrawerTab(drawerTabs[nextIndex].dataset.userDrawerTab, true);
            }
        });
    });

    const drawerForm = document.getElementById('userDrawerForm');
    drawerForm?.addEventListener('invalid', (event) => {
        const panel = event.target instanceof HTMLElement ? event.target.closest('[data-user-drawer-panel]') : null;
        if (panel && panel.hidden) {
            selectDrawerTab(panel.dataset.userDrawerPanel);
        }
    }, true);

    function syncDrawerStatusUI(statusValue) {
        const chip = document.getElementById('drawerHeaderStatusChip');
        const text = document.getElementById('drawerHeaderStatusText');
        const isActive = statusValue === 'active';
        if (chip) {
            chip.classList.toggle('is-active', isActive);
            chip.classList.toggle('is-disabled', !isActive);
        }
        if (text) {
            text.textContent = isActive ? 'Active' : 'Disabled';
        }
    }
    document.getElementById('drawerStatus')?.addEventListener('change', function () {
        syncDrawerStatusUI(this.value);
    });

    const drawerProfileImageInput = document.getElementById('drawerProfileImage');
    const drawerFileNameDisplay = document.getElementById('drawerFileNameDisplay');
    drawerProfileImageInput?.addEventListener('change', function () {
        if (this.files && this.files.length > 0) {
            if (drawerFileNameDisplay) {
                drawerFileNameDisplay.textContent = this.files[0].name;
                drawerFileNameDisplay.hidden = false;
            }
        } else if (drawerFileNameDisplay) {
            drawerFileNameDisplay.textContent = '';
            drawerFileNameDisplay.hidden = true;
        }
    });

    document.getElementById('drawerRoles')?.addEventListener('change', function (event) {
        const input = event.target;
        if (input && input.name === 'role_ids[]') {
            const tile = input.closest('.drawer-role-tile');
            if (tile) tile.classList.toggle('is-checked', input.checked);
        }
    });

    document.querySelectorAll('.open-user-drawer').forEach(button => button.addEventListener('click', function () {
        document.getElementById('drawerUserId').value = button.dataset.userId || '';
        document.getElementById('drawerRevokeUserId').value = button.dataset.userId || '';
        document.getElementById('drawerUsername').value = button.dataset.username || '';
        document.getElementById('drawerFirstName').value = button.dataset.firstName || '';
        document.getElementById('drawerLastName').value = button.dataset.lastName || '';
        document.getElementById('drawerNameReview').hidden = button.dataset.nameReview !== '1';
        document.getElementById('drawerEmail').value = button.dataset.email || '';
        const drawerPassword = document.getElementById('drawerPassword');
        if (drawerPassword) {
            drawerPassword.value = '';
            drawerPassword.setCustomValidity('');
            drawerPassword.dispatchEvent(new Event('input'));
        }
        const drawerProfileImage = document.getElementById('drawerProfileImage');
        if (drawerProfileImage) drawerProfileImage.value = '';
        if (drawerFileNameDisplay) {
            drawerFileNameDisplay.textContent = '';
            drawerFileNameDisplay.hidden = true;
        }
        resetPasswordToggles(drawerOverlay);
        const avatar = document.getElementById('drawerProfileAvatar');
        if (avatar) {
            const fallback = avatar.querySelector('.profile-avatar-fallback');
            if (fallback) fallback.textContent = button.dataset.profileInitials || 'RM';
            const existingImg = avatar.querySelector('.profile-avatar-image');
            if (existingImg) existingImg.remove();
            if (button.dataset.profileUrl) {
                const img = document.createElement('img');
                img.className = 'profile-avatar-image';
                img.src = button.dataset.profileUrl;
                img.alt = '';
                img.loading = 'lazy';
                img.decoding = 'async';
                img.onerror = function () { this.remove(); };
                avatar.appendChild(img);
            }
        }
        const selectedRoleIds = (button.dataset.roleIds || button.dataset.roleId || '').split(',').filter(Boolean);
        document.querySelectorAll('#drawerRoles input[name="role_ids[]"]').forEach(input => {
            input.checked = selectedRoleIds.includes(input.value);
            const tile = input.closest('.drawer-role-tile');
            if (tile) tile.classList.toggle('is-checked', input.checked);
        });
        const currentStatus = button.dataset.status || 'active';
        document.getElementById('drawerStatus').value = currentStatus;
        syncDrawerStatusUI(currentStatus);
        document.getElementById('drawerLastLogin').textContent = button.dataset.lastLogin || 'Never';
        const autoDisableDate = button.dataset.autoDisableDate || '';
        document.getElementById('drawerAutoDisableDate').textContent = autoDisableDate;
        document.getElementById('drawerAutoDisableRow').hidden = autoDisableDate === '';
        const policyDisabledLine = button.dataset.policyDisabled || '';
        document.getElementById('drawerPolicyDisabledLine').textContent = policyDisabledLine;
        document.getElementById('drawerPolicyDisabledLine').hidden = policyDisabledLine === '';
        document.getElementById('userDrawerMeta').textContent = '@' + (button.dataset.username || '');
        const isSelf = button.dataset.isSelf === '1';
        const isSuper = button.dataset.isSuperAdmin === '1';
        const canSetRecoveryEmail = isSelf && isSuper && <?= json_encode($actorRole === 'super_admin') ?> && !(button.dataset.email || '').trim();
        const recoveryEmailSetup = document.getElementById('drawerRecoveryEmailSetup');
        document.getElementById('drawerEmail').readOnly = !canSetRecoveryEmail;
        document.getElementById('drawerEmailHelp').textContent = canSetRecoveryEmail
            ? 'Optional. Verify below to save; this email cannot be changed afterward.'
            : 'Email cannot be changed after the account is created.';
        if (recoveryEmailSetup) {
            recoveryEmailSetup.hidden = !canSetRecoveryEmail;
            document.getElementById('drawerEmailCurrentPassword').value = '';
            document.getElementById('drawerEmailCode').value = '';
            document.getElementById('drawerEmailCodeGroup').hidden = true;
            document.getElementById('drawerEmailFeedback').textContent = '';
        }
        const isLastAdministrator = button.dataset.isLastAdministrator === '1';
        const accountLocked = button.dataset.accountLocked === '1';
        document.getElementById('drawerAdministratorMinimumHelp').hidden = !isLastAdministrator;
        const canEditOwnSuperRoles = isSelf && isSuper && <?= json_encode($actorRole === 'super_admin') ?>;
        document.getElementById('drawerStatus').disabled = isSelf || isSuper;
        document.querySelector('#drawerStatus option[value="disabled"]').disabled = isLastAdministrator;
        const retainedAdministrator = document.getElementById('drawerRetainedAdministrator');
        retainedAdministrator.disabled = accountLocked || <?= json_encode($actorRole === 'super_admin') ?> || !(isLastAdministrator || (isSelf && !isSuper));
        document.getElementById('drawerStatusButton').disabled = isSuper && !canEditOwnSuperRoles;
        document.getElementById('drawerRevokeButton').disabled = isSelf || isSuper;
        const accountLockNotice = document.getElementById('drawerAccountLockNotice');
        if (accountLockNotice) {
            accountLockNotice.textContent = button.dataset.accountLockReason || '';
            accountLockNotice.hidden = !accountLocked;
        }
        const remove = document.getElementById('drawerRemoveProfileImage');
        remove.disabled = button.dataset.hasProfileImage !== '1';
        const pendingDuties = JSON.parse(button.dataset.pendingDuties || '{}');
        const pendingBox = document.getElementById('drawerPendingDuties');
        const pendingLinks = document.getElementById('drawerPendingLinks');
        if (pendingBox && pendingLinks) {
            if (pendingDuties.has_pending_duties) {
                pendingBox.hidden = false;
                pendingLinks.innerHTML = (pendingDuties.handover_links || []).map(l => `<a href="${l.url}" class="btn btn-small btn-secondary" style="margin-right: 8px; margin-top: 4px;">${l.label}</a>`).join('');
            } else {
                pendingBox.hidden = true;
                pendingLinks.innerHTML = '';
            }
        }
        selectDrawerTab('user');
        document.querySelectorAll('#drawerRoles input[name="role_ids[]"]').forEach(input => {
            input.disabled = accountLocked
                || (isSuper && !canEditOwnSuperRoles)
                || (input.dataset.role === 'admin' && (isLastAdministrator || (isSelf && !isSuper)));
        });
        setOpen(drawerOverlay, true);
    }));



    document.getElementById('drawerEmail')?.addEventListener('input', function () {
        const group = document.getElementById('drawerEmailCodeGroup');
        if (group) {
            group.hidden = true;
            document.getElementById('drawerEmailCode').value = '';
            document.getElementById('drawerEmailFeedback').textContent = '';
        }
    });
    ['drawerEmail', 'drawerEmailCurrentPassword', 'drawerEmailCode'].forEach(id => {
        document.getElementById(id)?.addEventListener('keydown', function (event) {
            if (event.key !== 'Enter' || document.getElementById('drawerRecoveryEmailSetup')?.hidden !== false) return;
            event.preventDefault();
            const action = id === 'drawerEmailCode' ? 'verify_recovery_email' : 'request_recovery_email';
            document.querySelector('[data-recovery-email-action="' + action + '"]').click();
        });
    });
    document.querySelectorAll('[data-recovery-email-action]').forEach(button => button.addEventListener('click', async function () {
        const email = document.getElementById('drawerEmail');
        const password = document.getElementById('drawerEmailCurrentPassword');
        const code = document.getElementById('drawerEmailCode');
        const feedback = document.getElementById('drawerEmailFeedback');
        const requesting = button.dataset.recoveryEmailAction === 'request_recovery_email';
        if (requesting && (!email.value.trim() || !email.reportValidity() || !password.value)) {
            feedback.textContent = 'Enter a valid email and your current password.';
            (email.value.trim() ? password : email).focus();
            return;
        }
        if (!requesting && !/^[0-9]{6}$/.test(code.value.trim())) {
            feedback.textContent = 'Enter the 6-digit verification code.';
            code.focus();
            return;
        }
        const data = new FormData();
        const form = document.getElementById('userDrawerForm');
        const token = form.querySelector('input[name="csrf_token"]');
        data.set('csrf_token', token.value);
        data.set('action', button.dataset.recoveryEmailAction);
        data.set('user_id', document.getElementById('drawerUserId').value);
        data.set('email', email.value.trim());
        data.set('current_password', password.value);
        data.set('code', code.value.trim());
        const controls = document.querySelectorAll('[data-recovery-email-action]');
        controls.forEach(control => { control.disabled = true; });
        feedback.textContent = requesting ? 'Sending verification code…' : 'Verifying email…';
        try {
            const response = await fetch(window.location.pathname, {method: 'POST', body: data});
            const result = await response.json();
            if (!response.ok) throw new Error(result.error || 'Unable to verify email. Try again.');
            password.value = '';
            if (result.verified) { window.location.reload(); return; }
            email.value = result.email;
            document.getElementById('drawerEmailCodeGroup').hidden = false;
            document.getElementById('drawerEmailPendingAddress').textContent = 'Code sent to ' + result.email + '. Expires in 15 minutes.';
            feedback.textContent = result.message;
            code.focus();
        } catch (error) {
            feedback.textContent = error.message;
        } finally {
            controls.forEach(control => { control.disabled = false; });
        }
    }));

    document.querySelectorAll('[data-password-toggle]').forEach(button => button.addEventListener('click', function () {
        const input = document.getElementById(button.dataset.passwordToggle);
        if (!input) return;
        const showing = input.type === 'password';
        input.type = showing ? 'text' : 'password';
        button.setAttribute('aria-label', showing ? 'Hide password' : 'Show password');
        button.setAttribute('aria-pressed', showing ? 'true' : 'false');
        const icon = button.querySelector('i');
        if (icon) {
            icon.classList.toggle('bi-eye', !showing);
            icon.classList.toggle('bi-eye-slash', showing);
        }
    }));
    if (!window.RetailMindUI?.openOverlay) {
        [addOverlay, drawerOverlay].forEach(overlay => overlay?.addEventListener('click', event => { if (event.target === overlay) setOpen(overlay, false); }));
    }
    <?php if ($createFormSubmitted && !$createSucceeded): ?>setOpen(addOverlay, true);<?php endif; ?>
});
</script>
</body>
</html>
