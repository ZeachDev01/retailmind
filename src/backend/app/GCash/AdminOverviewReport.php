<?php

declare(strict_types=1);

namespace App\GCash;

use App\Services\PhilippineTime;
use DomainException;
use Throwable;

/**
 * Admin overview read adapter. Composes GCash Live Custody (M1), Activity Scope (M2),
 * and exchange review (M4) into the legacy overview contract (ADR-0025 preserved).
 */
final class AdminOverviewReport
{
    public const TABS = ['overview', 'transactions', 'reconciliation', 'sessions', 'unresolved', 'money'];

    public function __construct(
        private GCashLiveCustodySession $custody,
        private GCashActivityScopeReport $activity,
        private GCashExchangeReview $review,
    ) {
    }

    /** Filter bag for GCash reporting/overview. */
    public function filters(array $query, string $role, int $actorId): array
    {
        return [
            'type' => (string)($query['type'] ?? 'all'),
            'search' => trim((string)($query['search'] ?? '')),
            'actor_role' => $role,
            'actor_id' => $actorId,
            'period' => (string)($query['period'] ?? ((isset($query['start_date']) || isset($query['end_date'])) ? 'custom' : 'today')),
            'start_date' => isset($query['start_date']) ? trim((string)$query['start_date']) : PhilippineTime::today(),
            'end_date' => isset($query['end_date']) ? trim((string)$query['end_date']) : PhilippineTime::today(),
            'cashier_id' => $query['cashier_id'] ?? null,
            'limit' => in_array((int)($query['length'] ?? 15), [10, 15, 25, 50, 100], true) ? (int)($query['length'] ?? 15) : 15,
            'page' => filter_var($query['page'] ?? 1, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 100000]]) ?: 1,
        ];
    }

    /** Assembled admin overview (legacy shape). Caller enforces authorization. */
    public function overview(array $filters): array
    {
        return $this->liveOverview() + $this->activity->filteredOverview($filters);
    }

    private function liveOverview(): array
    {
        $custody = $this->custody->custodyOverviewState();
        $unresolved = $this->review->unresolvedExchanges();
        $differences = $this->review->reconciliationDifferences();

        return $custody + [
            'unresolved_activity' => $unresolved,
            'needs_checking' => $unresolved,
            'unresolved_count' => count($unresolved),
            'needs_checking_count' => count($unresolved),
            'reconciliation_differences' => $differences,
            'differences_count' => self::pendingDifferences($differences),
        ];
    }

    private static function pendingDifferences(array $differences): int
    {
        return count(array_filter($differences, static fn(array $difference): bool => empty($difference['is_reviewed'])));
    }

    private function readSection(string $section, callable $read): ?array
    {
        try {
            return $read();
        } catch (Throwable $exception) {
            error_log('GCash ' . $section . ' unavailable: ' . $exception->getMessage());
            return null;
        }
    }

    public function forRequest(array $query, string $role, int $actorId): AdminOverviewModel
    {
        $activeTab = in_array($query['tab'] ?? '', self::TABS, true) ? (string)$query['tab'] : 'overview';
        $isFilteredActivity = (isset($query['period']) && $query['period'] !== 'today')
            || isset($query['start_date'])
            || isset($query['end_date'])
            || (($query['face'] ?? '') === 'activity');

        $filters = $this->filters($query, $role, $actorId);
        $cashierId = isset($filters['cashier_id']) && $filters['cashier_id'] !== '' && $filters['cashier_id'] !== null
            ? (int)$filters['cashier_id']
            : null;
        $period = (string)$filters['period'];
        $startDate = (string)$filters['start_date'];
        $endDate = (string)$filters['end_date'];
        $activity = null;
        $filterError = null;

        try {
            $activity = $this->activity->filteredOverview($filters);
            $period = (string)($activity['filters']['period'] ?? $period);
            $startDate = (string)($activity['filters']['start_date'] ?? $startDate);
            $endDate = (string)($activity['filters']['end_date'] ?? $endDate);
            $cashierId = isset($activity['filters']['cashier_id']) ? (int)$activity['filters']['cashier_id'] : null;
        } catch (DomainException $exception) {
            $filterError = $exception->getMessage();
        } catch (Throwable $exception) {
            error_log('GCash activity report unavailable: ' . $exception->getMessage());
            $filterError = 'Unable to load the GCash activity report. Try again.';
        }

        $differences = $this->readSection('closing checks', $this->review->reconciliationDifferences(...));
        return new AdminOverviewModel(
            live: $this->readSection('live custody', $this->custody->custodyOverviewState(...)),
            unresolved: $this->readSection('unresolved exchanges', $this->review->unresolvedExchanges(...)),
            closingDifferences: $differences,
            pendingClosingDifferenceCount: $differences === null ? null : self::pendingDifferences($differences),
            activity: $activity,
            cashierOptions: $activity['cashiers'] ?? $this->readSection('cashier options', $this->activity->cashierOptions(...)) ?? [],
            filters: $filters,
            page: (int)($activity['page'] ?? $filters['page']),
            activeTab: $activeTab,
            overviewFace: $isFilteredActivity ? 'activity' : 'balances',
            isFilteredActivity: $isFilteredActivity,
            filterError: $filterError,
            period: $period,
            startDate: $startDate,
            endDate: $endDate,
            cashierId: $cashierId,
        );
    }
}
