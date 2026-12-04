<?php
// Run on the Store PC after importing schema.sql. Do not redirect the credential to a log.
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only\n");
}

require_once __DIR__ . '/../bootstrap/app.php';
require_once __DIR__ . '/../includes/password_policy.php';

try {
    $minimum = password_minimum_length();
    if ($minimum > 72) {
        throw new DomainException('The configured password minimum exceeds the supported limit of 72 bytes.');
    }
    $password = 'Aa1' . substr(bin2hex(random_bytes(35)), 0, max(32, $minimum - 3));
    $pdo = App\Core\Database::connection();
    $pdo->beginTransaction();
    $updated = $pdo->prepare("UPDATE users SET password_hash = ?, status = 'active', disabled_at = NULL,
            password_changed_at = CURRENT_TIMESTAMP, must_change_password = 1,
            session_version = session_version + 1, failed_login_attempts = 0, locked_until = NULL
        WHERE user_id = 1 AND username = 'superadmin' AND is_recovery_account = 0
          AND role_id = (SELECT role_id FROM roles WHERE role_name = 'super_admin')
          AND must_change_password = 1 AND (
              (status = 'disabled' AND password_hash = '') OR (status = 'active' AND password_hash = ?)
          )");
    // Also allow replacement of the exact, unchanged credential from older fresh installs.
    $updated->execute([password_hash($password, PASSWORD_DEFAULT), '$2y$12$NyXeX.4NatKwKV7BTtORJOlgve1O9ZaxtEEs1gUZihUecU6rkPcIS']);
    if ($updated->rowCount() !== 1) {
        throw new DomainException('No unprovisioned Super Administrator account was found.');
    }
    $pdo->exec('DELETE FROM password_reset_tokens WHERE user_id = 1');
    $pdo->commit();
    echo "Username: superadmin\nTemporary password: {$password}\nSign in locally and change this password immediately.\n";
} catch (Throwable $exception) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, ($exception instanceof DomainException ? $exception->getMessage() : 'Super Administrator provisioning failed.') . PHP_EOL);
    exit(1);
}
