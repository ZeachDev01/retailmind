<?php
namespace App\Services;

use App\Attention\Clock;
use DateTimeImmutable;
use DateTimeZone;
use PDO;

final class ShiftEmailReminder
{
    public function __construct(private PDO $pdo, private Clock $clock, private mixed $transport = null) {}

    public function run(): array
    {
        foreach ($this->pdo->query("SELECT shift_id FROM cashier_shifts WHERE status='open' ORDER BY shift_id")->fetchAll(PDO::FETCH_COLUMN) as $id) {
            foreach ($this->recipients((int)$id) as $recipient) $this->dispatch((int)$id, (int)$recipient['user_id']);
        }
        $counts = array_fill_keys(['accepted', 'failed', 'skipped', 'expired', 'unknown'], 0);
        foreach ($this->pdo->query('SELECT outcome, COUNT(*) AS total FROM shift_email_deliveries GROUP BY outcome')->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $counts[$row['outcome']] = (int)$row['total'];
        }
        return $counts;
    }

    private function recipients(int $shift): array
    {
        $stmt = $this->pdo->prepare("SELECT u.*, CASE WHEN u.user_id=s.cashier_id THEN 'cashier' ELSE 'admin' END AS workspace,
            EXISTS (SELECT 1 FROM roles cr WHERE cr.role_name='cashier' AND (
                EXISTS (SELECT 1 FROM user_roles ur WHERE ur.user_id=u.user_id AND ur.role_id=cr.role_id)
                OR (u.role_id=cr.role_id AND NOT EXISTS (SELECT 1 FROM user_roles ur WHERE ur.user_id=u.user_id)))) AS cashier_assigned
            FROM users u JOIN cashier_shifts s ON s.shift_id=?
            WHERE u.user_id=s.cashier_id OR (u.status='active' AND NOT EXISTS (
                SELECT 1 FROM roles sr WHERE sr.role_name='super_admin' AND (
                    EXISTS (SELECT 1 FROM user_roles ur WHERE ur.user_id=u.user_id AND ur.role_id=sr.role_id)
                    OR (u.role_id=sr.role_id AND NOT EXISTS (SELECT 1 FROM user_roles ur WHERE ur.user_id=u.user_id)))) AND EXISTS (
                SELECT 1 FROM roles r WHERE r.role_name='admin' AND (
                    EXISTS (SELECT 1 FROM user_roles ur WHERE ur.user_id=u.user_id AND ur.role_id=r.role_id)
                    OR (u.role_id=r.role_id AND NOT EXISTS (SELECT 1 FROM user_roles ur WHERE ur.user_id=u.user_id)))))
            ORDER BY u.user_id");
        $stmt->execute([$shift]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    private function context(int $id, int $user): ?array
    {
        $settings = \get_store_settings($this->pdo);
        if (($settings['shift_reminder_enabled'] ?? '0') !== '1'
            || ($settings['shift_reminder_email_enabled'] ?? '0') !== '1'
            || ($settings['store_email_alerts_enabled'] ?? '0') !== '1'
            || !OperationalNotificationPolicy::enabled($this->pdo, 'notify_email')
            || strtolower((string)\env('MAIL_MAILER', '')) === 'disabled') return null;
        $stmt = $this->pdo->prepare("SELECT s.*, u.display_name AS cashier_name, r.name AS counter FROM cashier_shifts s
            JOIN users u ON u.user_id=s.cashier_id LEFT JOIN registers r ON r.register_id=s.register_id WHERE s.shift_id=? AND s.status='open'");
        $stmt->execute([$id]);
        $shift = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$shift) return null;
        $recipient = null;
        foreach ($this->recipients($id) as $candidate) if ((int)$candidate['user_id'] === $user) $recipient = $candidate;
        if ($recipient === null) return null;
        $deadline = ShiftReminder::dueAt($settings, $shift)?->modify('+30 minutes');
        $now = $this->clock->now()->setTimezone(new DateTimeZone('Asia/Manila'));
        if ($deadline === null || $now < $deadline) return null;
        return compact('settings', 'shift', 'recipient', 'deadline', 'now');
    }

    private function dispatch(int $id, int $user): void
    {
        $this->pdo->beginTransaction();
        try {
            // Serialize claims for this shift; unknown is committed BEFORE contacting Brevo.
            $lock = $this->pdo->prepare('SELECT shift_id FROM cashier_shifts WHERE shift_id=? FOR UPDATE');
            $lock->execute([$id]);
            $context = $this->context($id, $user);
            if ($context === null) { $this->pdo->commit(); return; }
            extract($context);
            $stmt = $this->pdo->prepare('SELECT * FROM shift_email_deliveries WHERE shift_id=? AND user_id=?');
            $stmt->execute([$id, $user]);
            $previous = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($previous && in_array($previous['outcome'], ['accepted', 'unknown'], true)) { $this->pdo->commit(); return; }
            $address = strtolower(trim((string)($recipient['email'] ?? '')));
            $outcome = 'unknown';
            $detail = 'Dispatch claimed; provider acceptance not yet known.';
            $end = $deadline->modify('+30 minutes');
            // A retry keeps the first attempt's complete 30-minute window.
            if ($previous && $previous['original_deadline']) $end = min($deadline->modify('+30 minutes'), new DateTimeImmutable($previous['original_deadline'] . ' +30 minutes', new DateTimeZone('Asia/Manila')));
            if ($now > $end) { $outcome = 'expired'; $detail = 'Delivery window expired.'; }
            elseif (($recipient['workspace'] === 'cashier' && !$recipient['cashier_assigned']) || $recipient['status'] !== 'active' || !filter_var($address, FILTER_VALIDATE_EMAIL)) {
                $outcome = 'skipped'; $detail = $recipient['status'] !== 'active' || ($recipient['workspace'] === 'cashier' && !$recipient['cashier_assigned']) ? 'Owning Cashier is inactive or no longer assigned.' : 'Missing or invalid account email address.';
            } elseif ($previous && $previous['next_attempt_at'] && $now < new DateTimeImmutable($previous['next_attempt_at'], new DateTimeZone('Asia/Manila'))) {
                $this->pdo->commit(); return;
            }
            if ($outcome === 'unknown') {
                $same = $this->pdo->prepare('SELECT outcome FROM shift_email_deliveries WHERE shift_id=? AND address=? AND user_id<>?');
                $same->execute([$id, $address, $user]);
                if ($same->fetchColumn()) { $outcome = 'skipped'; $detail = 'Address already claimed for this shift.'; }
            }
            $save = $this->pdo->prepare('INSERT INTO shift_email_deliveries (shift_id,user_id,address,outcome,original_deadline,attempted_at,detail)
                VALUES (?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE address=VALUES(address),outcome=VALUES(outcome),original_deadline=COALESCE(original_deadline,VALUES(original_deadline)),attempted_at=VALUES(attempted_at),detail=VALUES(detail)');
            $save->execute([$id, $user, $outcome === 'unknown' ? $address : null, $outcome,
                $outcome === 'unknown' ? $deadline->format('Y-m-d H:i:s') : null, $now->format('Y-m-d H:i:s'), $detail]);
            $this->pdo->commit();
            if ($outcome !== 'unknown') return;
        } catch (\Throwable $error) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $error;
        }
        // Changes made while another recipient was sent must suppress this dispatch.
        $current = $this->context($id, $user);
        if ($current !== null && ($current['now'] > $end || $current['now'] > $current['deadline']->modify('+30 minutes'))) {
            $this->finish($id, $user, ['outcome' => 'expired', 'error' => 'Delivery window expired.', 'message_id' => null]);
            return;
        }
        if ($current === null
            || strtolower(trim((string)$current['recipient']['email'])) !== $address
            || $current['recipient']['status'] !== 'active'
            || ($current['recipient']['workspace'] === 'cashier' && !$current['recipient']['cashier_assigned'])) {
            $this->finish($id, $user, ['outcome' => 'skipped', 'error' => 'Delivery suppressed by current shift, policy or recipient state.', 'message_id' => null]);
            return;
        }
        extract($current);
        $store = (string)($settings['store_name'] ?: 'RetailMind');
        $link = $recipient['workspace'] === 'cashier' ? 'components/cashier/shifts.php?tab=close'
            : 'components/administrator/shift_report.php?shift_id=' . $id;
        $opened = new DateTimeImmutable($shift['opened_at'], new DateTimeZone('Asia/Manila'));
        $app = require dirname(__DIR__, 2) . '/config/app.php';
        $message = "Store: {$store}\nCashier: {$shift['cashier_name']}\nCounter: " . ($shift['counter'] ?: 'Unassigned counter')
            . "\nOpened: " . $opened->format('M j, Y g:i A') . ' Philippine time'
            . "\nThis shift was still open when checked at " . $now->format('M j, Y g:i A') . " Philippine time.\n"
            . $app['url'] . '/' . $link;
        $result = \send_email_notification_detailed($address, 'Shift still open — ' . $store, $message, null, $this->transport);
        $this->finish($id, $user, $result);
    }

    private function finish(int $shift, int $user, array $result): void
    {
        $stmt = $this->pdo->prepare("UPDATE shift_email_deliveries SET address=CASE WHEN ?='skipped' THEN NULL ELSE address END,original_deadline=CASE WHEN ?='skipped' THEN NULL ELSE original_deadline END,outcome=?,provider_message_id=?,detail=?,next_attempt_at=? WHERE shift_id=? AND user_id=?");
        $stmt->execute([$result['outcome'], $result['outcome'], $result['outcome'], $result['message_id'], $result['error'],
            $result['outcome'] === 'failed' ? $this->clock->now()->setTimezone(new DateTimeZone('Asia/Manila'))->modify('+5 minutes')->format('Y-m-d H:i:s') : null, $shift, $user]);
    }
}
