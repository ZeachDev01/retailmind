<?php

declare(strict_types=1);

namespace App\GCash;

/**
 * Resolved GCash Admin Overview state for one request.
 *
 * The page and fragment endpoint share independent live and activity reads.
 */
final class AdminOverviewModel
{
    public function __construct(
        public readonly ?array $live,
        public readonly ?array $unresolved,
        public readonly ?array $closingDifferences,
        public readonly ?int $pendingClosingDifferenceCount,
        public readonly ?array $activity,
        public readonly array $cashierOptions,
        public readonly array $filters,
        public readonly int $page,
        public readonly string $activeTab,
        public readonly string $overviewFace,
        public readonly bool $isFilteredActivity,
        public readonly ?string $filterError,
        public readonly string $period,
        public readonly string $startDate,
        public readonly string $endDate,
        public readonly ?int $cashierId,
    ) {
    }
}
