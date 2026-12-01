<?php
declare(strict_types=1);

namespace App\Forecasting;

require_once __DIR__ . '/StoreTrainingEligibilityService.php';

final class TrainingReadinessSignal
{
    public static function signal(int $eligibleCount): ?array
    {
        if ($eligibleCount === 0) {
            return null;
        }

        $required = StoreTrainingEligibilityService::MINIMUM_USABLE_DAYS;
        return [
            'key' => 'ready',
            'severity' => 'info',
            'required' => false,
            'count' => $eligibleCount,
            'title' => 'Store training is ready',
            'message' => ($eligibleCount === 1 ? '1 Product now meets' : "{$eligibleCount} Products now meet")
                . " Training Eligibility ({$required} usable history days plus supported windows)."
                . ' Start training on the ML settings page.',
        ];
    }
}
