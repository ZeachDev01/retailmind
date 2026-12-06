<?php
require_once __DIR__ . '/../../../backend/includes/auth.php';
header('Content-Type: application/json');
header('Cache-Control: no-store');
if (!is_logged_in()) {
    http_response_code(401);
    echo json_encode(['error' => 'Sign in to continue.']);
    exit;
}
validate_current_session($pdo);
if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);
    header('Allow: GET');
    exit;
}
$role = current_role();
if (!in_array($role, ['admin', 'cashier', 'inventory_manager', 'super_admin'], true)) {
    http_response_code(403);
    echo json_encode(['error' => 'This workspace cannot view pending work.']);
    exit;
}
try {
    $userId = (int)$_SESSION['user_id'];
    $actionNeeded = (new \App\Services\ActionNeeded($pdo))->current($userId, $role);
    $workHtml = null;
    if (($_GET['include_work'] ?? '') === '1') {
        $view_query = '';
        ob_start();
        try {
            require __DIR__ . '/../../../backend/app/Views/action_needed_section.php';
            $workHtml = trim(ob_get_contents());
        } finally {
            ob_end_clean();
        }
    }
    $shift = $role === 'cashier' ? (new \App\Services\CashierShiftService($pdo))->getOpenShift($userId) : null;
    echo json_encode([
        'user' => $userId,
        'workspace' => $role,
        'day' => $actionNeeded['day'],
        'locked' => !empty($shift['locked_at']),
        'reminders' => $actionNeeded['reminders'],
        'pending' => $actionNeeded['count'],
        'unread' => get_notification_count($pdo, $userId),
        'work_html' => $workHtml,
    ], JSON_THROW_ON_ERROR);
} catch (Throwable $error) {
    error_log('Pending notifications unavailable: ' . $error->getMessage());
    http_response_code(503);
    echo json_encode(['error' => 'Pending work is unavailable. Try again shortly.']);
}
