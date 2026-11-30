<?php
// app/Services/CashierShiftService.php

namespace App\Services;

use App\Attention\AttentionSettingsService;
use App\Attention\SystemClock;
use App\Audit\AuditRecordCategory;
use App\Authorization\RoleCapabilityPolicy;
use App\Dashboard\StoreOperationsDashboardWorkspace;
use DomainException;
use InvalidArgumentException;
use PDO;
use PDOException;
use RuntimeException;
use Throwable;

require_once __DIR__ . '/../Audit/AuditRecordCategory.php';
require_once __DIR__ . '/../Authorization/RoleCapabilityPolicy.php';
require_once __DIR__ . '/../Dashboard/StoreOperationsDashboardWorkspace.php';
require_once __DIR__ . '/../Store/StoreWriteGate.php';
require_once __DIR__ . '/FiscalPeriodGuardService.php';

/**
 * Cashier Shifts (ticket #88).
 *
 * A Cashier Shift is an exclusively owned drawer session. Opening one binds the
 * authenticated Cashier — in the active Cashier workspace, never an
 * administrative one — to one Register and a confirmed non-negative opening
 * float. Two rules hold at all times: a Cashier owns at most one open shift and
 * a Register belongs to at most one open shift.
 *
 * Application validation gives the operator a readable reason, and the database
 * carries the same two rules as unique constraints, so two requests that pass
 * validation at the same moment cannot both win. Closed history is never
 * constrained.
 *
 * A shift can also be locked (#90). Locking is a break, not an ending: the
 * shift stays open, the Register stays claimed, and the drawer is not
 * reconciled. The lock is a column on the shift rather than a session flag,
 * because the session can end without the Cashier choosing to and a Register
 * must not reopen itself because a cookie expired. Resuming takes the owning
 * Cashier's own account password — the credential they already have — so no
 * separate PIN is introduced and a different Cashier can neither unlock nor
 * claim the Register.
 */
class CashierShiftService
{
    public const AUDIT_MODULE = 'Cashier Shifts';
    public const AUDIT_ACTION = 'Cashier Shift opened';
    public const AUDIT_ACTION_LOCKED = 'Cashier Shift locked';
    public const AUDIT_ACTION_UNLOCKED = 'Cashier Shift unlocked';
    public const AUDIT_ACTION_UNLOCK_REFUSED = 'Register unlock refused';
    public const AUDIT_ACTION_CLOSED = 'Cashier Shift closed';
    public const DRAWER_REASONS = [
        'cash_in' => ['additional_float' => 'Additional float', 'cash_return' => 'Cash returned', 'other' => 'Other'],
        'cash_out' => ['petty_cash' => 'Petty cash', 'supplier_payment' => 'Supplier payment', 'other' => 'Other'],
        'safe_drop' => ['excess_cash' => 'Excess cash', 'bank_deposit' => 'Bank deposit', 'other' => 'Other'],
    ];

    /**
     * The one message a locked Register produces (#90).
     *
     * It is a constant so the point of sale, checkout, and held sales all refuse
     * with the same words: a Cashier should never be told the Register is merely
     * unavailable when the real answer is that they locked it and can unlock it
     * again with their own password.
     */
    public const LOCKED_MESSAGE = 'This Register is locked. Unlock it with your account password to resume your Cashier Shift.';

    private RoleCapabilityPolicy $policy;
    private \FiscalPeriodGuardService $fiscalPeriodGuard;
    private ShiftReconciliationCalculator $calculator;
    private ?string $cachedDisplayNameCol = null;

    public function __construct(
        private PDO $pdo,
        ?RoleCapabilityPolicy $policy = null,
        ?ShiftReconciliationCalculator $calculator = null
    ) {
        $this->policy = $policy ?? new RoleCapabilityPolicy();
        $this->fiscalPeriodGuard = new \FiscalPeriodGuardService($pdo);
        $this->calculator = $calculator ?? new ShiftReconciliationCalculator($pdo);
    }

    private function userDisplayNameColumn(string $alias = "u"): string
    {
        if ($this->cachedDisplayNameCol === null) {
            try {
                $this->pdo->query("SELECT display_name FROM users LIMIT 0");
                $this->cachedDisplayNameCol = "display_name";
            } catch (\Throwable) {
                $this->cachedDisplayNameCol = "full_name AS display_name";
            }
        }
        return "{$alias}.{$this->cachedDisplayNameCol}";
    }

    private function userNameField(): string
    {
        if ($this->cachedDisplayNameCol === null) {
            $this->userDisplayNameColumn();
        }
        return $this->cachedDisplayNameCol;
    }

    public function openShifts(): array
    {
        return $this->pdo->query(
            "SELECT cs.shift_id, cs.opened_at, cs.locked_at, " . $this->userDisplayNameColumn('u') . ", r.name AS register_name
             FROM cashier_shifts cs
             JOIN users u ON u.user_id = cs.cashier_id
             LEFT JOIN registers r ON r.register_id = cs.register_id
             WHERE cs.status = 'open'
             ORDER BY cs.opened_at, cs.shift_id"
        )->fetchAll(PDO::FETCH_ASSOC);
    }

    public function getOpenShift(int $cashierId): ?array
    {
        $stmt = $this->pdo->prepare(
            "SELECT cs.*, " . $this->userDisplayNameColumn("u") . ", r.name AS register_name
             FROM cashier_shifts cs
             JOIN users u ON u.user_id = cs.cashier_id
             LEFT JOIN registers r ON r.register_id = cs.register_id
             WHERE cs.cashier_id = ? AND cs.status = 'open'
             ORDER BY cs.opened_at DESC LIMIT 1"
        );
        $stmt->execute([$cashierId]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /**
     * The Registers the opening flow may offer: enabled, and not already
     * anchoring somebody else's open shift.
     */
    public function availableRegisters(): array
    {
        $rows = $this->pdo->query(
            "SELECT r.register_id, r.name
             FROM registers r
             WHERE r.status = 'active'
               AND NOT EXISTS (
                   SELECT 1 FROM cashier_shifts cs
                   WHERE cs.register_id = r.register_id AND cs.status = 'open'
               )
             ORDER BY r.name, r.register_id"
        )->fetchAll(PDO::FETCH_ASSOC);

        return array_map(static fn(array $row): array => [
            'register_id' => (int)$row['register_id'],
            'name' => (string)$row['name'],
        ], $rows);
    }

    /** Active Registers and the Cashier currently using each one, for the opening screen. */
    public function registerOpeningOptions(): array
    {
        $rows = $this->pdo->query(
            "SELECT r.register_id, r.name, cs.cashier_id, " . $this->userDisplayNameColumn("u") . "
             FROM registers r
             LEFT JOIN cashier_shifts cs ON cs.register_id = r.register_id AND cs.status = 'open'
             LEFT JOIN users u ON u.user_id = cs.cashier_id
             WHERE r.status = 'active'
             ORDER BY r.name, r.register_id"
        )->fetchAll(PDO::FETCH_ASSOC);

        return array_map(static fn(array $row): array => [
            'register_id' => (int)$row['register_id'],
            'name' => (string)$row['name'],
            'in_use' => $row['cashier_id'] !== null,
            'in_use_by' => $row['cashier_id'] !== null ? (string)($row['display_name'] ?? 'Cashier') : null,
        ], $rows);
    }

    /** The display name a Cashier picks from, or null for an unknown Register. */
    public function registerName(int $registerId): ?string
    {
        $stmt = $this->pdo->prepare('SELECT name FROM registers WHERE register_id = ?');
        $stmt->execute([$registerId]);
        $name = $stmt->fetchColumn();

        return $name === false ? null : (string)$name;
    }

    private function registerHasOpenShift(int $registerId): bool
    {
        $stmt = $this->pdo->prepare(
            "SELECT 1 FROM cashier_shifts WHERE register_id = ? AND status = 'open' LIMIT 1"
        );
        $stmt->execute([$registerId]);

        return $stmt->fetchColumn() !== false;
    }

    /**
     * Opens an exclusively owned Cashier Shift on a Register. Only the Cashier
     * workspace may open a shift, and only for the Cashier who is signed in:
     * a shared shift is exactly what the glossary rules out.
     */
    public function openShift(int $actorId, string $actorRole, int $registerId, float $openingFloat): int
    {
        if (function_exists('is_remote_request') && is_remote_request()) {
            throw new DomainException('Shift operations are not permitted during remote monitoring.', 403);
        }
        $this->requireCashierWorkspace($actorRole);
        if ($openingFloat < 0) {
            throw new InvalidArgumentException('The opening float cannot be negative.');
        }
        if ($this->getOpenShift($actorId) !== null) {
            throw new DomainException('You already have an open Cashier Shift. Close it before opening another.');
        }
        $register = $this->requireAvailableRegister($registerId);

        return $this->transaction(function () use ($actorId, $actorRole, $register, $openingFloat): int {
            try {
                $stmt = $this->pdo->prepare(
                    'INSERT INTO cashier_shifts (cashier_id, register_id, opening_cash) VALUES (?, ?, ?)'
                );
                $stmt->execute([$actorId, $register['register_id'], $openingFloat]);
            } catch (PDOException $exception) {
                // Both requests passed validation and raced here. The database
                // picked the winner, so the loser is told which side to change
                // instead of surfacing a raw database error to the operator.
                throw $this->lostRace($exception) ?? $exception;
            }
            $shiftId = (int)$this->pdo->lastInsertId();
            $this->auditShiftOpened($actorId, $actorRole, $shiftId, $register, $openingFloat);

            return $shiftId;
        });
    }

    /**
     * Refuses anything the Cashier workspace alone may do.
     *
     * $refusal carries the wording for the specific action, because telling a
     * Cashier who is trying to lock a Register that only the Cashier workspace
     * can "open a Cashier Shift" sends them to the wrong page.
     */
    private function requireCashierWorkspace(string $actorRole, ?string $refusal = null): void
    {
        if (!$this->policy->allows($actorRole, RoleCapabilityPolicy::OPERATE_POINT_OF_SALE)) {
            throw new DomainException($refusal ?? 'Only the Cashier workspace can open a Cashier Shift. Switch to your Cashier workspace to open your register.');
        }
    }

    /**
     * Whether the Cashier's open Register is currently locked (#90).
     *
     * A Cashier with no open shift is not locked. The missing-shift gate is the
     * one that has to speak for that case, so this must not report a lock the
     * Cashier can do nothing about.
     */
    public function isRegisterLocked(int $cashierId): bool
    {
        $shift = $this->getOpenShift($cashierId);

        return $shift !== null && !empty($shift['locked_at']);
    }

    /**
     * Locks the point of sale for a break without closing the Cashier Shift.
     *
     * The drawer stays the Cashier's, the Register stays claimed, and nothing is
     * reconciled: a break is not an end of shift. The lock is stored on the shift
     * so it survives the session that set it.
     *
     * @return int The secured Cashier Shift.
     */
    public function lockRegister(int $actorId, string $actorRole): int
    {
        if (function_exists('is_remote_request') && is_remote_request()) {
            throw new DomainException('Physical register lock operations are restricted to local store premises.', 403);
        }
        $this->requireCashierWorkspace(
            $actorRole,
            'Only the Cashier workspace can lock a Register. Switch to your Cashier workspace to secure your register.'
        );
        return $this->transaction(function () use ($actorId): int {
            $shift = $this->lockOpenShift($actorId);
            if (!empty($shift['locked_at'])) {
                throw new DomainException('This Register is already locked.');
            }

            $this->setRegisterLock((int)$shift['shift_id'], true);
            // Re-read so the Protected Audit Record carries the time the lock was
            // actually taken, not the moment before it.
            $shift = $this->getOpenShift($actorId) ?? $shift;
            $this->auditShiftEvent($actorId, self::AUDIT_ACTION_LOCKED, (int)$shift['shift_id'], $shift, [
                'locked_at' => $shift['locked_at'],
            ]);

            return (int)$shift['shift_id'];
        });
    }

    /**
     * Resumes the locked Register with the owning Cashier's normal password.
     *
     * The account password is the credential, exactly as at sign-in, so no
     * separate PIN or second credential is introduced: there is no weaker secret
     * to talk somebody into at the till. Only the Cashier who owns the shift is
     * ever asked, so another Cashier can neither unlock nor claim it.
     *
     * @return int The resumed Cashier Shift.
     */
    public function unlockRegister(int $actorId, string $actorRole, string $password): int
    {
        if (function_exists('is_remote_request') && is_remote_request()) {
            throw new DomainException('Physical register lock operations are restricted to local store premises.', 403);
        }
        $this->requireCashierWorkspace(
            $actorRole,
            'Only the Cashier workspace can unlock a Register. Switch to your Cashier workspace to resume your shift.'
        );
        $shift = $this->requireOpenShift($actorId, 'unlock this Register');
        if (empty($shift['locked_at'])) {
            throw new DomainException('This Register is not locked.');
        }

        if (!$this->verifyCashierPassword($actorId, $password)) {
            $this->auditShiftEvent(
                $actorId,
                self::AUDIT_ACTION_UNLOCK_REFUSED,
                (int)$shift['shift_id'],
                $shift,
                [],
                AuditRecordCategory::SECURITY
            );
            // Deliberately the same refusal for an unknown account, a wrong
            // password, and a blank one, so unlocking reveals nothing about
            // which credential was close.
            throw new DomainException('That password is not correct.');
        }

        return $this->transaction(function () use ($actorId): int {
            $shift = $this->lockOpenShift($actorId);
            if (empty($shift['locked_at'])) {
                throw new DomainException('This Register is not locked.');
            }
            $this->setRegisterLock((int)$shift['shift_id'], false);
            // The record keeps when the Register was locked, which is the only moment
            // an unlock happens, so a reader can see how long the break was.
            $this->auditShiftEvent($actorId, self::AUDIT_ACTION_UNLOCKED, (int)$shift['shift_id'], $shift, [
                'locked_at' => $shift['locked_at'],
            ]);

            return (int)$shift['shift_id'];
        });
    }

    /**
     * Refuses point-of-sale work on a locked Register.
     *
     * This is the page-level guard. Checkout settles the same rule from the
     * row-locked read that decides its attribution, because a shift locked
     * between a check and the sale would otherwise slip a transaction through.
     */
    public function requireUnlockedRegister(int $cashierId): void
    {
        if ($this->isRegisterLocked($cashierId)) {
            throw new DomainException(self::LOCKED_MESSAGE);
        }
    }

    /** Take the ownership lock before reading or changing any operational state. */
    public function lockOpenShift(int $cashierId, bool $requireUnlocked = false): array
    {
        if (!$this->pdo->inTransaction()) {
            throw new RuntimeException('Shift authorization requires an active transaction.');
        }
        $locking = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
        $stmt = $this->pdo->prepare("SELECT * FROM cashier_shifts WHERE cashier_id = ? AND status = 'open'" . $locking);
        $stmt->execute([$cashierId]);
        $shift = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$shift) {
            throw new DomainException('Open your Cashier Shift before continuing.');
        }
        if ($requireUnlocked && !empty($shift['locked_at'])) {
            throw new DomainException(self::LOCKED_MESSAGE);
        }
        return $shift;
    }

    private function requireOpenShift(int $cashierId, string $action): array
    {
        $shift = $this->getOpenShift($cashierId);
        if ($shift === null) {
            throw new DomainException('Open a Cashier Shift before you can ' . $action . '.');
        }

        return $shift;
    }

    /**
     * Stamps or clears the lock on an open Cashier Shift.
     *
     * NOW() is the database's clock rather than a bound value so the lock time
     * is the same clock the rest of the shift is written on, and NULL is the
     * only two states the column has.
     */
    private function setRegisterLock(int $shiftId, bool $locked): void
    {
        $stmt = $this->pdo->prepare(
            "UPDATE cashier_shifts
             SET locked_at = " . ($locked ? 'NOW()' : 'NULL') . "
             WHERE shift_id = ? AND status = 'open'"
        );
        $stmt->execute([$shiftId]);
        if ($stmt->rowCount() === 0) {
            throw new DomainException('That Cashier Shift is no longer open.');
        }
    }

    /**
     * Checks the Cashier's own account password, the same credential and the
     * same active-account rule that sign-in accepts.
     *
     * The Store has no account lockout policy to honour here — `locked_until`
     * and the login-attempt counters are not wired into sign-in either — so the
     * lock's protection is the same thing sign-in's is: the Cashier's own
     * password, and a Protected Audit Record of every attempt against it.
     */
    private function verifyCashierPassword(int $cashierId, string $password): bool
    {
        if ($password === '') {
            return false;
        }

        $stmt = $this->pdo->prepare("SELECT password_hash FROM users WHERE user_id = ? AND status = 'active'");
        $stmt->execute([$cashierId]);
        $hash = $stmt->fetchColumn();

        return is_string($hash) && $hash !== '' && password_verify($password, $hash);
    }

    private function requireAvailableRegister(int $registerId): array
    {
        if ($registerId <= 0) {
            throw new InvalidArgumentException('Choose a Register to open this Cashier Shift on.');
        }
        $stmt = $this->pdo->prepare('SELECT register_id, name, status FROM registers WHERE register_id = ?');
        $stmt->execute([$registerId]);
        $register = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$register) {
            throw new InvalidArgumentException('That Register no longer exists. Choose another Register.');
        }
        if ((string)$register['status'] !== 'active') {
            throw new DomainException('That Register is disabled and cannot start a new Cashier Shift.');
        }
        if ($this->registerHasOpenShift($registerId)) {
            throw new DomainException('That Register already has an open Cashier Shift. Choose another Register.');
        }

        return [
            'register_id' => (int)$register['register_id'],
            'name' => (string)$register['name'],
        ];
    }

    /**
     * Translates a lost exclusivity race into the same readable refusal the
     * pre-checks produce, and returns null for any other database failure so
     * the original error is never hidden.
     */
    private function lostRace(PDOException $exception): ?DomainException
    {
        $message = $exception->getMessage();
        if (str_contains($message, 'uq_cashier_shifts_open_register')
            || str_contains($message, 'cashier_shifts.register_id')) {
            return new DomainException('That Register was just taken by another Cashier Shift. Choose another Register.');
        }
        if (str_contains($message, 'uq_cashier_shifts_open_cashier')
            || str_contains($message, 'cashier_shifts.cashier_id')) {
            return new DomainException('You already have an open Cashier Shift. Close it before opening another.');
        }

        return null;
    }

    private function auditShiftOpened(
        int $actorId,
        string $actorRole,
        int $shiftId,
        array $register,
        float $openingFloat
    ): void {
        $this->auditShiftEvent(
            $actorId,
            self::AUDIT_ACTION,
            $shiftId,
            [
                'register_id' => (int)$register['register_id'],
                'register_name' => (string)$register['name'],
            ],
            [
                'opening_float' => round($openingFloat, 2),
                'actor_role' => $actorRole,
            ]
        );
    }

    /**
     * Writes a Protected Audit Record for one Cashier Shift event.
     *
     * $registerIdentity is whatever already names the Register for this event:
     * a shift row, which getOpenShift() joins with r.name AS register_name, or a
     * bare [register_id, register_name] pair for an opening that has no row yet.
     * Every event records the Register as the operator knows it, so a record can
     * be read on its own months later without re-deriving which till it
     * concerns. $details carries whatever else that event knows and an opening
     * does not, so a record never claims a lock time it did not have.
     */
    private function auditShiftEvent(
        int $actorId,
        string $action,
        int $shiftId,
        array $registerIdentity,
        array $details = [],
        string $category = AuditRecordCategory::STORE_OPERATION
    ): void {
        $payload = array_merge([
            'shift_id' => $shiftId,
            'cashier_id' => $actorId,
            'register_id' => isset($registerIdentity['register_id']) ? (int)$registerIdentity['register_id'] : null,
            'register_name' => $registerIdentity['register_name'] ?? null,
        ], $details);

        $this->pdo->prepare(
            'INSERT INTO activity_log (user_id, action, category, module, record_id, previous_value, new_value, ip_address)
             VALUES (?, ?, ?, ?, ?, NULL, ?, ?)'
        )->execute([
            $actorId,
            $action,
            $category,
            self::AUDIT_MODULE,
            $shiftId,
            json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            'system',
        ]);
    }

    private function transaction(callable $operation)
    {
        $started = !$this->pdo->inTransaction();
        if ($started) {
            \App\Store\StoreWriteGate::begin($this->pdo);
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

    /** Pulse/kick physical cash drawer on counter premises. */
    public function openCashDrawer(int $actorId, string $actorRole): bool
    {
        if (function_exists('is_remote_request') && is_remote_request()) {
            throw new DomainException('Cash drawer operations are restricted to local store premises.', 403);
        }
        $this->requireCashierWorkspace($actorRole, 'Only the Cashier workspace can operate the cash drawer.');
        return true;
    }

    /** Trigger physical thermal receipt printer on counter premises. */
    public function triggerThermalPrint(int $saleId, int $actorId, string $actorRole): bool
    {
        if (function_exists('is_remote_request') && is_remote_request()) {
            throw new DomainException('Thermal receipt printing is restricted to local store premises.', 403);
        }
        $this->requireCashierWorkspace($actorRole, 'Only the Cashier workspace can print receipts.');
        return true;
    }

    /** Record an accountable movement in the signed-in Cashier's open drawer. */
    public function addDrawerMovement(int $actorId, string $actorRole, string $type, float $amount, string $reason, ?string $note = null, string $approverUsername = '', string $approverPassword = ''): int
    {
        if (function_exists('is_remote_request') && is_remote_request()) {
            throw new DomainException('Drawer movements are not permitted during remote monitoring.', 403);
        }
        $this->requireCashierWorkspace($actorRole, 'Only the Cashier workspace can record a drawer movement.');
        if (!isset(self::DRAWER_REASONS[$type][$reason])) {
            throw new InvalidArgumentException('Choose a valid movement type and reason.');
        }
        if (!is_finite($amount) || $amount <= 0 || round($amount, 2) <= 0 || round($amount, 2) !== $amount) {
            throw new InvalidArgumentException('Enter a positive amount in pesos and centavos.');
        }
        $note = trim((string)$note);
        if ($reason === 'other' && $note === '') {
            throw new DomainException('Explain the Other reason before recording this movement.');
        }
        if (strlen($note) > 255) {
            throw new InvalidArgumentException('The note must be 255 characters or fewer.');
        }

        return $this->transaction(function () use ($actorId, $type, $amount, $reason, $note, $approverUsername, $approverPassword): int {
            // Serialize with shift closure so a movement cannot enter a drawer
            // after its closing balance has been calculated.
            $locking = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
            $stmt = $this->pdo->prepare("SELECT shift_id, cashier_id, status, locked_at FROM cashier_shifts WHERE cashier_id = ? AND status = 'open'" . $locking);
            $stmt->execute([$actorId]);
            $shift = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$shift) {
                throw new DomainException('Open your Cashier Shift before recording a drawer movement.');
            }
            if (!empty($shift['locked_at'])) {
                throw new DomainException(self::LOCKED_MESSAGE);
            }
            $this->assertDrawerFiscalPeriod();
            $shiftId = (int)$shift['shift_id'];
            $approval = null;
            if ($type === 'cash_out' && in_array($reason, ['petty_cash', 'supplier_payment'], true)) {
                $approval = $this->authorizeDrawerSpending($approverUsername, $approverPassword);
            }
            if ($type !== 'cash_in') {
                $this->assertCashPayoutAvailable($shiftId, $amount);
            }
            $movementId = $this->insertDrawerMovement($shiftId, $actorId, $type, $amount, $reason, $note === '' ? null : $note);
            $this->pdo->prepare(
                'INSERT INTO activity_log (user_id, action, category, module, record_id, previous_value, new_value, ip_address)
                 VALUES (?, ?, ?, ?, ?, NULL, ?, ?)'
            )->execute([
                $actorId, 'Drawer movement recorded', AuditRecordCategory::STORE_OPERATION,
                'Cashier Shifts', $movementId,
                json_encode(['drawer_movement_id' => $movementId, 'shift_id' => $shiftId, 'cashier_id' => $actorId,
                    'actor_id' => $actorId, 'type' => $type, 'amount' => $amount, 'reason' => $reason,
                    'note' => $note === '' ? null : $note, 'authorization' => $approval], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                'system',
            ]);
            return $movementId;
        });
    }

    public function previewProductDrawerTransfer(int $cashierId, string $drawerType, float $amount): array
    {
        $shift = $this->requireOpenShift($cashierId, 'transfer Product drawer cash');
        if (!empty($shift['locked_at'])) {
            throw new DomainException(self::LOCKED_MESSAGE);
        }
        $this->assertProductDrawerTransferAvailable($shift, $drawerType, $amount);
        return $shift;
    }

    /** Record the drawer side inside the caller's Store write transaction. */
    public function recordProductDrawerTransfer(int $cashierId, string $drawerType, float $amount, string $note): void
    {
        $shift = $this->lockOpenShift($cashierId, true);
        $this->assertProductDrawerTransferAvailable($shift, $drawerType, $amount);
        $this->insertDrawerMovement((int)$shift['shift_id'], $cashierId, $drawerType, $amount, 'other', $note);
    }

    private function assertProductDrawerTransferAvailable(array $shift, string $drawerType, float $amount): void
    {
        $this->assertDrawerFiscalPeriod();
        if ($drawerType === 'cash_out') {
            $this->assertExpectedDrawerCash((int)$shift['shift_id'], $amount);
        }
    }

    private function assertDrawerFiscalPeriod(): void
    {
        $this->fiscalPeriodGuard->assertOpenNow('cash_drawer_movements', 'drawer cash movement');
    }

    private function insertDrawerMovement(int $shiftId, int $cashierId, string $type, float $amount, string $reason, ?string $note): int
    {
        $this->pdo->prepare(
            'INSERT INTO cash_drawer_movements (shift_id, cashier_id, movement_type, amount, reason, note, recorded_by)
             VALUES (?, ?, ?, ?, ?, ?, ?)'
        )->execute([$shiftId, $cashierId, $type, $amount, $reason, $note, $cashierId]);
        return (int)$this->pdo->lastInsertId();
    }

    /** Caller must hold the paying shift lock inside its Store write transaction. */
    public function assertCashPayoutAvailable(int $shiftId, float $amount): void
    {
        if (!$this->pdo->inTransaction()) {
            throw new DomainException('Drawer payouts require a locked Cashier Shift transaction.');
        }
        $this->assertExpectedDrawerCash($shiftId, $amount);
    }

    private function assertExpectedDrawerCash(int $shiftId, float $amount): void
    {
        $expected = (float)$this->calculateShift($shiftId)['calculated_expected_cash'];
        if (round($amount * 100) > round($expected * 100)) {
            throw new DomainException('Insufficient expected drawer cash. Record an actual float addition before paying out. Expected cash is a ledger estimate; check physical funds too.');
        }
    }

    private function authorizeDrawerSpending(string $username, string $password): array
    {
        $approvedBy = SupervisorApprovalService::authorize(
            $this->pdo,
            $username,
            $password,
            'Administrator authorization is required for supplier payments and petty cash.'
        );
        return ['approved_by' => $approvedBy];
    }

    public function calculateShift(int $shiftId): array
    {
        // The Register travels with the summary on purpose: closeShift() returns
        // this array and the page writes it into the closing Protected Audit
        // Record, so the record names the Register the drawer was reconciled on.
        $stmt = $this->pdo->prepare(
            "SELECT cs.*, " . $this->userDisplayNameColumn("u") . ", r.name AS register_name
             FROM cashier_shifts cs
             JOIN users u ON u.user_id = cs.cashier_id
             LEFT JOIN registers r ON r.register_id = cs.register_id
             WHERE cs.shift_id = ?"
        );
        $stmt->execute([$shiftId]);
        $shift = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$shift) {
            throw new RuntimeException("Shift not found.");
        }

        $summary = $this->calculator->calculateForShift($shiftId, (float)$shift["opening_cash"]);
        return array_merge($shift, $summary);
    }

    /**
     * The held sales on one shift that are still owed a decision (#91).
     *
     * The shift is the drawer, so a held sale that belongs to one has to be settled
     * before the drawer is handed back — otherwise it is left on a till that no
     * longer belongs to anybody. 'resumed' counts, because a Cashier who resumed
     * a cart and walked away has not settled anything.
     *
     * One query and one row shape, because the closure invariant and the closing
     * form that explains it have to agree about what is in the way. Exposed so
     * that form can name the held sales rather than the Cashier being told only
     * that there are some.
     */
    public function unresolvedHeldSales(int $shiftId): array
    {
        return (new HeldSaleService($this->pdo, $this, $this->policy))->getUnresolvedForShift($shiftId);
    }

    /** The owning Cashier closes their own unlocked shift. */
    public function closeShift(int $cashierId, float $actualCash, string $notes, ?array $denominations = null, ?int $countedShiftId = null): array
    {
        return $this->reconcileShift($cashierId, $cashierId, $actualCash, $notes, null, $denominations, $countedShiftId);
    }

    /** An Administrator intervenes without taking ownership of the shift. */
    public function closeAbandonedShift(int $actorId, string $actorRole, int $cashierId, float $actualCash, string $notes, string $interventionReason, ?array $denominations = null, ?int $countedShiftId = null, ?string $cancelHeldSalesReason = null): array
    {
        if ($actorRole !== 'admin' || $actorId === $cashierId) {
            throw new DomainException('Only an Administrator can close another Cashier\'s Shift.');
        }
        $interventionReason = trim($interventionReason);
        if ($interventionReason === '') {
            throw new DomainException('Enter an intervention reason before closing another Cashier\'s Shift.');
        }
        return $this->reconcileShift($cashierId, $actorId, $actualCash, $notes, $interventionReason, $denominations, $countedShiftId, $cancelHeldSalesReason);
    }

    private function reconcileShift(int $cashierId, int $closingActorId, float $actualCash, string $notes, ?string $interventionReason, ?array $denominations, ?int $countedShiftId, ?string $cancelHeldSalesReason = null): array
    {
        if (function_exists('is_remote_request') && is_remote_request()) {
            throw new DomainException('Register balancing and shift closure are restricted to local store premises.', 403);
        }
        $this->validateCountedCash($actualCash);
        $breakdown = $denominations === null ? null : CashDenominationCounter::count($denominations);
        if ($breakdown !== null && (int)round($actualCash * 100) !== $breakdown['total_cents']) {
            throw new InvalidArgumentException('Cash counted must match the bill and coin total.');
        }
        return $this->transaction(function () use ($cashierId, $closingActorId, $actualCash, $notes, $interventionReason, $breakdown, $countedShiftId, $cancelHeldSalesReason): array {
            $locking = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
            $lock = $this->pdo->prepare("SELECT shift_id FROM cashier_shifts WHERE cashier_id = ? AND status = 'open'" . $locking);
            $lock->execute([$cashierId]);
            if ($lock->fetchColumn() === false) {
                throw new RuntimeException('No open shift was found.');
            }
            if ($interventionReason === null) {
                $this->requireUnlockedRegister($cashierId);
            }
            $shift = $this->getOpenShift($cashierId);
            if (!$shift) {
                throw new RuntimeException('No open shift was found.');
            }
            if ($countedShiftId !== null && (int)$shift['shift_id'] !== $countedShiftId) {
                throw new DomainException('This count belongs to a different shift. Count the current drawer first.');
            }
            $shiftId = (int)$shift['shift_id'];
            $unresolved = $this->unresolvedHeldSales($shiftId);
            if ($unresolved !== []) {
                if ($interventionReason === null || $cancelHeldSalesReason === null) {
                    $this->requireNoUnresolvedHeldSales($shiftId);
                }
                $trimmedCancelReason = trim((string)$cancelHeldSalesReason);
                if ($trimmedCancelReason === '') {
                    throw new DomainException('Enter a reason before cancelling unpaid held sales for this abandoned shift.');
                }
                $this->cancelAbandonedShiftHeldSales($closingActorId, $shiftId, $trimmedCancelReason);
            }
            $summary = $this->calculateShift($shiftId);
            $reconciliation = $this->reconciliationResult($summary, $actualCash);
            $expected = $reconciliation['expected_cash'];
            $variance = $reconciliation['cash_variance'];
            $threshold = $reconciliation['variance_threshold'];
            $reviewRequired = $reconciliation['variance_review_required'];
            $reason = trim($notes);
            if ($reviewRequired && $reason === '') {
                throw new DomainException('Enter a reason for the cash variance before closing your Cashier Shift.');
            }
            $paymentTotals = [
                'cash' => round((float)$summary['cash_sales'], 2),
                'card' => round((float)$summary['card_sales'], 2),
                'ewallet' => round((float)$summary['ewallet_sales'], 2),
            ];
            $stmt = $this->pdo->prepare(
                "UPDATE cashier_shifts
                 SET status='closed', closed_at=NOW(), expected_cash=?, actual_cash=?, cash_variance=?, closing_notes=?,
                     variance_threshold=?, variance_review_required=?,
                     closed_by=?, intervention_reason=?
                 WHERE shift_id=? AND status='open'"
            );
            $stmt->execute([
                $expected, $actualCash, $variance, $reason === '' ? null : $reason,
                $threshold, $reviewRequired ? 1 : 0,
                $closingActorId, $interventionReason, (int)$shift['shift_id'],
            ]);
            if ($stmt->rowCount() === 0) {
                throw new RuntimeException('The shift was already closed.');
            }
            $paymentTotalStatement = $this->pdo->prepare(
                'INSERT INTO cashier_shift_payment_totals (shift_id, payment_type, amount) VALUES (?, ?, ?)'
            );
            foreach ($paymentTotals as $paymentType => $amount) {
                $paymentTotalStatement->execute([(int)$shift['shift_id'], $paymentType, $amount]);
            }
            $this->auditShiftEvent(
                $closingActorId,
                self::AUDIT_ACTION_CLOSED,
                (int)$shift['shift_id'],
                $shift,
                [
                    'cashier_id' => $cashierId,
                    'closing_actor_id' => $closingActorId,
                    'intervention_reason' => $interventionReason,
                    'opening_cash' => round((float)$summary['opening_cash'], 2),
                    'expected_cash' => $expected,
                    'counted_cash' => $actualCash,
                    'cash_variance' => $variance,
                    'variance_threshold' => $threshold,
                    'variance_review_required' => $reviewRequired,
                    'reason' => $reason === '' ? null : $reason,
                    'payment_totals' => $paymentTotals,
                    'denomination_breakdown' => $breakdown,
                ]
            );
            StoreOperationsDashboardWorkspace::invalidateCache();
            return $this->calculateShift((int)$shift['shift_id']);
        });
    }

    /** Reveals the drawer balance only after a count has been submitted. */
    public function previewReconciliation(int $cashierId, float $countedCash, bool $allowUnresolvedHeldSales = false): array
    {
        $this->validateCountedCash($countedCash);
        $shift = $this->getOpenShift($cashierId);
        if ($shift === null) {
            throw new DomainException('No open Cashier Shift was found.');
        }
        if (!$allowUnresolvedHeldSales) {
            $this->requireNoUnresolvedHeldSales((int)$shift['shift_id']);
        }
        $summary = $this->calculateShift((int)$shift['shift_id']);
        return ['shift_id' => (int)$shift['shift_id']]
            + $this->reconciliationResult($summary, $countedCash);
    }

    public function cancelAbandonedShiftHeldSales(int $actorId, int $shiftId, string $reason): int
    {
        $held = new HeldSaleService($this->pdo, $this);
        return $held->cancelForAbandonedShift($actorId, 'admin', $shiftId, $reason);
    }

    private function reconciliationResult(array $summary, float $countedCash): array
    {
        $expected = (float)$summary['calculated_expected_cash'];
        $variance = ((int)round($countedCash * 100) - (int)round($expected * 100)) / 100;
        $threshold = $this->materialVarianceThreshold();
        return [
            'counted_cash' => $countedCash,
            'expected_cash' => $expected,
            'cash_variance' => $variance,
            'variance_threshold' => $threshold,
            'variance_review_required' => round($variance, 2) != 0.0 && round(abs($variance), 2) >= round($threshold, 2),
        ];
    }

    private function validateCountedCash(float $countedCash): void
    {
        if (!is_finite($countedCash) || $countedCash < 0 || round($countedCash, 2) !== $countedCash) {
            throw new InvalidArgumentException('Enter counted cash in pesos and centavos.');
        }
    }

    private function materialVarianceThreshold(): float
    {
        $settings = new AttentionSettingsService($this->pdo, new SystemClock());
        return (float)$settings->thresholdsFor('admin')['cash_variance_amount'];
    }

    /**
     * Refuses a closure while the shift still has a held sale on it (#91).
     *
     * The refusal is settled here rather than on the closing form, because the
     * form can be posted directly and because an Administrator closing somebody
     * else's abandoned shift is exactly the moment an overlooked cart would
     * otherwise be waved through. A held sale is not an exception to the closure:
     * it is the last piece of that shift's work.
     */
    private function requireNoUnresolvedHeldSales(int $shiftId): void
    {
        // The same read the closing form renders, so what is refused and what is
        // shown can never disagree about what is in the way.
        $unresolved = $this->unresolvedHeldSales($shiftId);
        if ($unresolved === []) {
            return;
        }

        $named = array_map(
            static fn(array $row): string => sprintf(
                '%s (%d item(s), ₱%s)',
                $row['reference_no'],
                (int)$row['item_count'],
                number_format((float)$row['total_amount'], 2)
            ),
            $unresolved
        );
        $count = count($named);

        throw new DomainException(
            sprintf(
                'This shift still has %d held sale%s: %s. Complete or discard %s before closing the shift.',
                $count,
                $count === 1 ? '' : 's',
                implode(', ', $named),
                $count === 1 ? 'it' : 'them'
            )
        );
    }

    public function recentShifts(?int $cashierId = null, int $limit = 30): array
    {
        $limit = max(1, min(100, $limit));
        $uCol = $this->userDisplayNameColumn("u");
        $closerCol = str_contains($this->userDisplayNameColumn("closer"), "AS") ? "closer.full_name" : "closer.display_name";
        $sql = "SELECT cs.*, {$uCol}, {$closerCol} AS closing_actor_name, r.name AS register_name
                FROM cashier_shifts cs
                JOIN users u ON u.user_id=cs.cashier_id
                LEFT JOIN users closer ON closer.user_id=cs.closed_by
                LEFT JOIN registers r ON r.register_id = cs.register_id";
        $params = [];
        if ($cashierId !== null) {
            $sql .= ' WHERE cs.cashier_id = ?';
            $params[] = $cashierId;
        }
        $sql .= " ORDER BY cs.opened_at DESC LIMIT {$limit}";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function drawerMovements(int $shiftId): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT cdm.*, " . $this->userDisplayNameColumn("u") . " FROM cash_drawer_movements cdm
             JOIN users u ON u.user_id=cdm.recorded_by WHERE cdm.shift_id=? ORDER BY cdm.created_at DESC"
        );
        $stmt->execute([$shiftId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function saveReviewDraft(int $shiftId, int $actorId, string $role, string $notes): array
    {
        if ($role !== 'admin') {
            throw new DomainException('Only an Administrator can review Cashier Shift variances.');
        }
        $shift = $this->calculateShift($shiftId);
        if ($shift['status'] !== 'closed') {
            throw new DomainException('Only closed Cashier Shifts can be reviewed.');
        }
        $stmt = $this->pdo->prepare('UPDATE cashier_shifts SET review_draft_notes = ? WHERE shift_id = ?');
        $stmt->execute([$notes, $shiftId]);
        return $this->calculateShift($shiftId);
    }

    public function markReviewed(int $shiftId, int $reviewerId, string $role, string $explanation, ?float $remainingShortage = null): array
    {
        if ($role !== 'admin') {
            throw new DomainException('Only an Administrator can review Cashier Shift variances.');
        }
        $explanation = trim($explanation);
        if ($explanation === '') {
            throw new DomainException('Enter an explanation for the Cashier Shift review.');
        }
        $shift = $this->calculateShift($shiftId);
        if ($shift['status'] !== 'closed') {
            throw new DomainException('Only closed Cashier Shifts can be reviewed.');
        }
        if ($shift['reviewed_at'] !== null) {
            throw new DomainException('This Cashier Shift has already been reviewed.');
        }

        $variance = (float)$shift['cash_variance'];
        if ($remainingShortage === null) {
            $shortage = $variance < 0 ? abs($variance) : 0.00;
        } else {
            $shortage = round($remainingShortage, 2);
            if ($shortage < 0) {
                throw new InvalidArgumentException('Remaining shortage cannot be negative.');
            }
        }

        $uStmt = $this->pdo->prepare("SELECT {$this->userNameField()} FROM users WHERE user_id = ?");
        $uStmt->execute([$reviewerId]);
        $reviewerName = (string)($uStmt->fetchColumn() ?: "User #{$reviewerId}");

        $history = json_decode((string)($shift['review_history'] ?? '[]'), true) ?: [];
        $now = date('Y-m-d H:i:s');
        $history[] = [
            'action' => 'reviewed',
            'reviewed_by' => $reviewerId,
            'reviewer_name' => $reviewerName,
            'reviewed_at' => $now,
            'explanation' => $explanation,
            'remaining_shortage' => $shortage,
            'disclaimer' => 'Implies neither recovery, debt assignment nor wage-deduction permission.',
        ];

        $stmt = $this->pdo->prepare(
            'UPDATE cashier_shifts
             SET reviewed_by = ?, reviewed_at = NOW(), review_notes = ?, review_shortage = ?, review_history = ?
             WHERE shift_id = ?'
        );
        $stmt->execute([$reviewerId, $explanation, $shortage, json_encode($history, JSON_THROW_ON_ERROR), $shiftId]);

        $this->auditShiftEvent(
            $reviewerId,
            'Cashier Shift variance reviewed',
            $shiftId,
            $shift,
            [
                'reviewed_by' => $reviewerId,
                'review_notes' => $explanation,
                'remaining_shortage' => $shortage,
                'disclaimer' => 'Implies neither recovery, debt assignment nor wage-deduction permission.',
            ]
        );
        StoreOperationsDashboardWorkspace::invalidateCache();
        return $this->calculateShift($shiftId);
    }

    public function reopenReview(int $shiftId, int $actorId, string $role, string $reason): array
    {
        if ($role !== 'admin') {
            throw new DomainException('Only an Administrator can reopen Cashier Shift reviews.');
        }
        $reason = trim($reason);
        if ($reason === '') {
            throw new DomainException('A reason is required to reopen a Cashier Shift review.');
        }
        $shift = $this->calculateShift($shiftId);
        if ($shift['status'] !== 'closed') {
            throw new DomainException('Only closed Cashier Shifts can be reopened.');
        }
        if ($shift['reviewed_at'] === null) {
            throw new DomainException('Only reviewed Cashier Shifts can be reopened.');
        }

        $uStmt = $this->pdo->prepare("SELECT {$this->userNameField()} FROM users WHERE user_id = ?");
        $uStmt->execute([$actorId]);
        $actorName = (string)($uStmt->fetchColumn() ?: "User #{$actorId}");

        $history = json_decode((string)($shift['review_history'] ?? '[]'), true) ?: [];
        $now = date('Y-m-d H:i:s');
        $history[] = [
            'action' => 'reopened',
            'reopened_by' => $actorId,
            'reopener_name' => $actorName,
            'reopened_at' => $now,
            'reason' => $reason,
            'previous_reviewed_by' => (int)$shift['reviewed_by'],
            'previous_reviewed_at' => $shift['reviewed_at'],
            'previous_review_notes' => $shift['review_notes'],
            'previous_shortage' => $shift['review_shortage'] !== null ? (float)$shift['review_shortage'] : null,
        ];

        $stmt = $this->pdo->prepare(
            'UPDATE cashier_shifts
             SET reviewed_by = NULL, reviewed_at = NULL, variance_review_required = 1, review_history = ?
             WHERE shift_id = ?'
        );
        $stmt->execute([json_encode($history, JSON_THROW_ON_ERROR), $shiftId]);

        $this->auditShiftEvent(
            $actorId,
            'Cashier Shift review reopened',
            $shiftId,
            $shift,
            [
                'reopened_by' => $actorId,
                'reopen_reason' => $reason,
            ]
        );
        StoreOperationsDashboardWorkspace::invalidateCache();
        return $this->calculateShift($shiftId);
    }
}
