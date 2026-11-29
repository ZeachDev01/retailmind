<?php
require_once __DIR__ . '/../../../backend/includes/auth.php';
if (!is_logged_in()) { header('Location: ' . app_url('?login=1')); exit; }
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    http_response_code(410);
    echo 'Personal notification settings have been retired. Store policy is managed by an Administrator.';
    exit;
}
header('Location: ' . app_url(current_role() === 'admin'
    ? 'components/administrator/store_settings.php?section=notifications'
    : 'components/notification/notifications.php'));
exit;
