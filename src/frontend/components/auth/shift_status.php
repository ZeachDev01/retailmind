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
if (!in_array($_SERVER['REQUEST_METHOD'], ['GET', 'POST'], true)) {
    http_response_code(405);
    header('Allow: GET, POST');
    exit;
}
if (!in_array(current_role(), ['admin', 'cashier'], true)) {
    http_response_code(403);
    echo json_encode(['error' => 'This workspace cannot view shift status.']);
    exit;
}
try {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        csrf_verify();
        if (current_role() !== 'cashier') {
            http_response_code(403);
            exit;
        }
    }
    $shifts = new \App\Services\CashierShiftService($pdo);
    if (current_role() === 'admin') {
        $openShifts = $shifts->openShifts();
        ob_start();
        require __DIR__ . '/../../../backend/app/Views/open_cashier_shifts.php';
        $html = ob_get_clean();
        echo json_encode(['html' => $html]);
    } else {
        $shift = $shifts->getOpenShift((int)$_SESSION['user_id']);
        $due = \App\Services\ShiftReminder::dueAt(get_store_settings($pdo), $shift);
        $now = ($shiftReminderClock ?? new \App\Attention\SystemClock())->now()->setTimezone(new DateTimeZone('Asia/Manila'));
        $day = $now->format('Y-m-d');
        $previousDay = $due !== null && (new DateTimeImmutable($shift['opened_at'], new DateTimeZone('Asia/Manila')))
            ->setTimezone(new DateTimeZone('Asia/Manila'))->format('Y-m-d') < $day;
        $acknowledgement = ($shift['shift_id'] ?? 0) . ':' . $day;
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            if (!$previousDay || (string)($_POST['shift_id'] ?? '') !== (string)$shift['shift_id'] || ($_POST['day'] ?? '') !== $day) {
                http_response_code(409);
                echo json_encode(['error' => 'Shift reminder changed. Check again.']);
                exit;
            }
            $_SESSION['_previous_day_shift_ack'] = $acknowledgement;
        }
        echo json_encode([
            'shift_id' => (int)($shift['shift_id'] ?? 0),
            'locked' => !empty($shift['locked_at']),
            'due_at' => $due?->getTimestamp(),
            'now' => $now->getTimestamp(),
            'day' => $day,
            'previous_day' => $previousDay,
            'previous_day_acknowledged' => ($_SESSION['_previous_day_shift_ack'] ?? '') === $acknowledgement,
            'csrf_token' => csrf_token(),
        ]);
    }
} catch (Throwable $error) {
    error_log('Shift status unavailable: ' . $error->getMessage());
    http_response_code(503);
    echo json_encode(['error' => 'Shift information is unavailable. Try again shortly.']);
}
