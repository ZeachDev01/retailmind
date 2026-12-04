<?php
require_once __DIR__ . '/../../../backend/includes/auth.php';

if (!is_logged_in()) {
    header('Location: ' . app_url('?login=1'));
    exit;
}
if ((bool)($_SESSION['is_recovery_account'] ?? false)) {
    http_response_code(403);
    exit('Recovery Account credentials can be rotated only through the offline recovery procedure.');
}

// Dual-mode screen (ticket #44, part of #42): the Temporary Password flag
// selects Mandatory mode (forced copy, navigation blocked by the session
// gate) versus Voluntary mode (standard copy, reachable from Profile).
// Validation, flag clearing, session revocation, and workspace landing are
// shared by both modes on the single code path below.
$isMandatory = (bool)($_SESSION['must_change_password'] ?? false);

$message = '';
$fieldErrors = [];  // Fields this submit rejected; only these are cleared.
$remembered = [];   // Values kept so a rejected submit does not lose accepted fields.
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $currentPassword = (string)($_POST['current_password'] ?? '');
    $newPassword = (string)($_POST['new_password'] ?? '');
    $confirmPassword = (string)($_POST['confirm_password'] ?? '');
    $remembered = [
        'current_password' => $currentPassword,
        'new_password' => $newPassword,
        'confirm_password' => $confirmPassword,
    ];

    $stmt = $pdo->prepare('SELECT password_hash, session_version FROM users WHERE user_id = ? LIMIT 1');
    $stmt->execute([(int)$_SESSION['user_id']]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$user || !password_verify($currentPassword, (string)$user['password_hash'])) {
        $message = 'The current password is incorrect.';
        $fieldErrors['current_password'] = true;
        $remembered['current_password'] = '';
    } elseif ($newPassword !== $confirmPassword) {
        $message = 'The new passwords do not match.';
        $fieldErrors['confirm_password'] = true;
        $remembered['confirm_password'] = '';
    } elseif ($newPassword === $currentPassword) {
        $message = 'Choose a new password that is different from the current password.';
        $fieldErrors['new_password'] = true;
        $fieldErrors['confirm_password'] = true;
        $remembered['new_password'] = '';
        $remembered['confirm_password'] = '';
    } elseif ($policyError = password_policy_error($newPassword)) {
        $message = $policyError;
        $fieldErrors['new_password'] = true;
        $fieldErrors['confirm_password'] = true;
        $remembered['new_password'] = '';
        $remembered['confirm_password'] = '';
    } else {
        try {
            $pdo->beginTransaction();
            $changed = $pdo->prepare(
                "UPDATE users SET password_hash = ?, password_changed_at = NOW(), must_change_password = 0, session_version = session_version + 1, failed_login_attempts = 0, locked_until = NULL WHERE user_id = ? AND session_version = ? AND status = 'active'"
            );
            $changed->execute([password_hash($newPassword, PASSWORD_DEFAULT), (int)$_SESSION['user_id'], (int)$user['session_version']]);
            if ($changed->rowCount() !== 1) {
                throw new DomainException('Your account security changed. Sign in again before changing your password.');
            }
            $pdo->prepare('DELETE FROM password_reset_tokens WHERE user_id = ?')->execute([(int)$_SESSION['user_id']]);
            $version = $pdo->prepare('SELECT session_version FROM users WHERE user_id = ?');
            $version->execute([(int)$_SESSION['user_id']]);
            $newVersion = (int)$version->fetchColumn();

            if (isset($_SESSION['_cashier_login_token'])) {
                $pdo->prepare('UPDATE cashier_login_sessions SET session_version = ?, pending_hash = NULL, pending_until = NULL, approved = 0
                    WHERE user_id = ? AND owner_hash = ?')->execute([
                        $newVersion, (int)$_SESSION['user_id'], hash('sha256', $_SESSION['_cashier_login_token']),
                    ]);
            }
            $pdo->commit();
            $_SESSION['session_version'] = $newVersion;
            $_SESSION['must_change_password'] = false;
            $_SESSION['_flash_success'] = 'Password changed successfully.';
            if ($isMandatory) {
                $userRoles = $_SESSION['roles'] ?? [current_role()];
                if (in_array('admin', $userRoles, true) || current_role() === 'admin') {
                    \App\Guidance\WorkspaceWalkthroughService::inviteAdministrator($pdo, (int)$_SESSION['user_id']);
                }
            }
            log_activity(
                $pdo,
                (int)$_SESSION['user_id'],
                $isMandatory ? 'Mandatory password change completed' : 'Voluntary password change completed',
                'Authentication',
                (int)$_SESSION['user_id'],
                null,
                ['status' => 'completed', 'mode' => $isMandatory ? 'mandatory' : 'voluntary']
            );
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            $message = \App\Support\OperatorAlert::message($exception, 'Your password could not be changed. Check your connection and try again. Tell your Administrator if this keeps happening.');
        }
        if ($message === '') {
            redirect_by_role();
        }
    }
}

$brandBaseUrl = htmlspecialchars(app_url('assets/img/retailmind-web-assets%20dark%20mode/'), ENT_QUOTES, 'UTF-8');
$brandLogoUrl = $brandBaseUrl . 'logos/light/logo-header.png';
$remember = static fn(string $field): string => htmlspecialchars((string)($remembered[$field] ?? ''), ENT_QUOTES, 'UTF-8');
?>
<!DOCTYPE html>
<html lang="en" class="cp-document">

<head><?php retailmind_theme_head(); ?>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= $isMandatory ? 'Security Update — RetailMind' : 'Change Password — RetailMind' ?></title>
    <link rel="stylesheet" href="<?= htmlspecialchars(theme_url('assets/css/style.css')) ?>">
    <link rel="stylesheet" href="<?= htmlspecialchars(app_url('assets/vendor/bootstrap-icons/bootstrap-icons.min.css')) ?>">
    <link rel="stylesheet" href="<?= htmlspecialchars(theme_url('assets/css/change-password.css')) ?>">
</head>

<body class="cp-page">
    <main class="cp-main">
        <a class="cp-brand-header" href="<?= htmlspecialchars(app_url(), ENT_QUOTES, 'UTF-8') ?>" title="RetailMind">
            <img class="cp-brand-logo" src="<?= $brandLogoUrl ?>" data-brand-base="<?= $brandBaseUrl ?>" data-brand-variant="logos/STYLE/logo-header.png" alt="RetailMind">
        </a>

        <section class="cp-card" aria-labelledby="auth_title">
            <header>
                <h1 id="auth_title"><?= $isMandatory ? 'Create a new password' : 'Change password' ?></h1>
                <?php if ($isMandatory): ?>
                    <p class="cp-subtitle">The temporary password must be replaced before you can access RetailMind.</p>
                <?php endif; ?>
            </header>

            <?php if ($message): ?>
                <div class="cp-alert" id="password-error" role="alert">
                    <i class="bi bi-exclamation-circle" aria-hidden="true"></i>
                    <div><?= htmlspecialchars($message) ?></div>
                </div>
            <?php endif; ?>

            <form method="POST" class="cp-form" autocomplete="off">
                <?= csrf_field() ?>

                <div class="cp-field">
                    <label for="current_password" class="cp-label">Current password</label>
                    <div class="cp-input-wrap">
                        <input type="password" id="current_password" name="current_password" required autocomplete="current-password"<?= isset($fieldErrors['current_password']) ? ' aria-describedby="password-error"' : '' ?> value="<?= $remember('current_password') ?>"<?= isset($fieldErrors['current_password']) ? ' aria-invalid="true"' : '' ?>>
                        <button type="button" class="cp-toggle" data-password-toggle="current_password" aria-controls="current_password" aria-pressed="false" aria-label="Show current password">
                            <i class="bi bi-eye" aria-hidden="true"></i>
                            <span>Show</span>
                        </button>
                    </div>
                </div>

                <div class="cp-field">
                    <label for="new_password" class="cp-label">New password</label>
                    <div class="cp-input-wrap">
                        <input type="password" id="new_password" name="new_password" required minlength="8" autocomplete="new-password" aria-describedby="new_password_help<?= isset($fieldErrors['new_password']) ? ' password-error' : '' ?>" value="<?= $remember('new_password') ?>"<?= isset($fieldErrors['new_password']) ? ' aria-invalid="true"' : '' ?>>
                        <button type="button" class="cp-toggle" data-password-toggle="new_password" aria-controls="new_password" aria-pressed="false" aria-label="Show new password">
                            <i class="bi bi-eye" aria-hidden="true"></i>
                            <span>Show</span>
                        </button>
                    </div>
                    <small id="new_password_help" class="sr-only">Use at least 8 characters with uppercase, lowercase, and a number.</small>

                    <div class="cp-meter-container" aria-hidden="true">
                        <div class="cp-meter-bars">
                            <span class="cp-meter-bar" id="bar1"></span>
                            <span class="cp-meter-bar" id="bar2"></span>
                            <span class="cp-meter-bar" id="bar3"></span>
                            <span class="cp-meter-bar" id="bar4"></span>
                        </div>
                        <ul class="cp-requirements">
                            <li id="req-len"><i class="bi bi-circle"></i> 8+ characters</li>
                            <li id="req-upper"><i class="bi bi-circle"></i> Uppercase letter</li>
                            <li id="req-lower"><i class="bi bi-circle"></i> Lowercase letter</li>
                            <li id="req-num"><i class="bi bi-circle"></i> Number</li>
                        </ul>
                    </div>
                </div>

                <div class="cp-field">
                    <label for="confirm_password" class="cp-label">Confirm new password</label>
                    <div class="cp-input-wrap">
                        <input type="password" id="confirm_password" name="confirm_password" required minlength="8" autocomplete="new-password" aria-describedby="match-status<?= isset($fieldErrors['confirm_password']) ? ' password-error' : '' ?>" value="<?= $remember('confirm_password') ?>"<?= isset($fieldErrors['confirm_password']) ? ' aria-invalid="true"' : '' ?>>
                        <button type="button" class="cp-toggle" data-password-toggle="confirm_password" aria-controls="confirm_password" aria-pressed="false" aria-label="Show confirmation password">
                            <i class="bi bi-eye" aria-hidden="true"></i>
                            <span>Show</span>
                        </button>
                    </div>
                    <span class="cp-match" id="match-status" aria-live="polite"></span>
                </div>

                <div class="cp-actions">
                    <button class="cp-btn-primary" type="submit">Save new password</button>
                    <a class="cp-btn-quiet" href="<?= htmlspecialchars(app_url('components/auth/logout.php')) ?>">Log out</a>
                </div>
            </form>
        </section>
    </main>

    <link rel="stylesheet" href="<?= htmlspecialchars(app_url('assets/vendor/sweetalert2/sweetalert2.min.css')) ?>">
    <script src="<?= htmlspecialchars(app_url('assets/vendor/sweetalert2/sweetalert2.all.min.js')) ?>"></script>
    <script src="<?= htmlspecialchars(app_url('assets/js/ui.js')) ?>"></script>
    <script src="<?= htmlspecialchars(app_url('assets/js/password-feedback.js')) ?>"></script>
    <script>
        // Password visibility toggle with icon & aria sync
        document.querySelectorAll('[data-password-toggle]').forEach(function(toggle) {
            var input = document.getElementById(toggle.dataset.passwordToggle);
            if (!input) return;
            var targetName = (toggle.getAttribute('aria-label') || '').replace(/^Show\s+/i, '');
            toggle.addEventListener('click', function() {
                var isVisible = input.type === 'text';
                input.type = isVisible ? 'password' : 'text';
                var icon = toggle.querySelector('i');
                var span = toggle.querySelector('span');
                if (icon) {
                    icon.className = isVisible ? 'bi bi-eye' : 'bi bi-eye-slash';
                }
                if (span) {
                    span.textContent = isVisible ? 'Show' : 'Hide';
                } else {
                    toggle.textContent = isVisible ? 'Show' : 'Hide';
                }
                toggle.setAttribute('aria-pressed', isVisible ? 'false' : 'true');
                toggle.setAttribute('aria-label', (isVisible ? 'Show ' : 'Hide ') + targetName);
            });
        });

        // Real-time password strength & requirements checklist
        var newPasswordInput = document.getElementById('new_password');
        var confirmPasswordInput = document.getElementById('confirm_password');
        var reqLen = document.getElementById('req-len');
        var reqUpper = document.getElementById('req-upper');
        var reqLower = document.getElementById('req-lower');
        var reqNum = document.getElementById('req-num');
        var bar1 = document.getElementById('bar1');
        var bar2 = document.getElementById('bar2');
        var bar3 = document.getElementById('bar3');
        var bar4 = document.getElementById('bar4');
        var matchStatus = document.getElementById('match-status');

        function updateReq(el, valid) {
            if (!el) return;
            if (valid) {
                el.classList.add('valid');
                el.querySelector('i').className = 'bi bi-check-circle';
            } else {
                el.classList.remove('valid');
                el.querySelector('i').className = 'bi bi-circle';
            }
        }

        function updateStrength() {
            var val = (newPasswordInput && newPasswordInput.value) || '';
            var hasLen = val.length >= 8;
            var hasUpper = /[A-Z]/.test(val);
            var hasLower = /[a-z]/.test(val);
            var hasNum = /[0-9]/.test(val);

            updateReq(reqLen, hasLen);
            updateReq(reqUpper, hasUpper);
            updateReq(reqLower, hasLower);
            updateReq(reqNum, hasNum);

            var score = (hasLen ? 1 : 0) + (hasUpper ? 1 : 0) + (hasLower ? 1 : 0) + (hasNum ? 1 : 0);
            var bars = [bar1, bar2, bar3, bar4];
            bars.forEach(function(bar, index) {
                bar.classList.toggle('is-met', index < score);
            });

            validatePasswordMatch();
        }

        function validatePasswordMatch() {
            if (!confirmPasswordInput || !newPasswordInput) return;
            var nVal = newPasswordInput.value || '';
            var cVal = confirmPasswordInput.value || '';

            if (!cVal) {
                if (matchStatus) {
                    matchStatus.className = 'cp-match';
                    matchStatus.innerHTML = '';
                }
                confirmPasswordInput.setCustomValidity('');
                return;
            }

            var matches = (nVal === cVal);
            if (matches) {
                confirmPasswordInput.setCustomValidity('');
                if (matchStatus) {
                    matchStatus.className = 'cp-match valid';
                    matchStatus.innerHTML = '<i class="bi bi-check-circle" aria-hidden="true"></i> Passwords match';
                }
            } else {
                confirmPasswordInput.setCustomValidity('Passwords do not match.');
                if (matchStatus) {
                    matchStatus.className = 'cp-match invalid';
                    matchStatus.innerHTML = '<i class="bi bi-x-circle" aria-hidden="true"></i> Passwords do not match';
                }
            }
        }

        if (newPasswordInput) {
            newPasswordInput.addEventListener('input', updateStrength);
        }
        document.addEventListener('DOMContentLoaded', function() {
            // Apply match feedback after the shared length check updates validity.
            confirmPasswordInput.addEventListener('input', validatePasswordMatch);
        });
        // Remembered values from a rejected submit still drive the meter and match status.
        if (newPasswordInput && newPasswordInput.value) {
            updateStrength();
        }
    </script>
<?php require __DIR__ . '/session_activity_client.php'; ?>
</body>

</html>
