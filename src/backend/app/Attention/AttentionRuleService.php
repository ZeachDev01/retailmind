<?php

namespace App\Attention;

use DateTimeImmutable;

final class AttentionRuleService
{
    private const SEVERITY_ORDER = ['critical' => 0, 'warning' => 1, 'info' => 2];

    private const PLATFORM_RULES = [
        ['key' => 'platform.security.failed-logins', 'signal' => 'failed_login_count', 'threshold' => 'failed_login_count', 'severity' => 'critical', 'category' => 'security', 'title' => 'Repeated failed sign-ins', 'destination' => 'components/system_administrator/audit_logs.php'],
        ['key' => 'platform.access.locked-accounts', 'signal' => 'locked_account_count', 'threshold' => 'locked_account_count', 'severity' => 'critical', 'category' => 'access', 'title' => 'Locked accounts require review', 'destination' => 'components/user_manager/user_manager.php'],
        ['key' => 'platform.backup.stale', 'signal' => 'backup_age_days', 'threshold' => 'backup_age_days', 'severity' => 'critical', 'category' => 'backup_recovery', 'title' => 'Latest backup is stale', 'destination' => 'components/system_administrator/backup_restore.php'],
        ['key' => 'platform.recovery.failures', 'signal' => 'recovery_failure_count', 'threshold' => 'recovery_failure_count', 'severity' => 'critical', 'category' => 'backup_recovery', 'title' => 'Recovery operation failed', 'destination' => 'components/system_administrator/backup_restore.php'],
        ['key' => 'platform.backup.scheduled-failure', 'signal' => 'scheduled_backup_failure_count', 'threshold' => 'scheduled_backup_failure_count', 'severity' => 'critical', 'category' => 'backup_recovery', 'title' => 'Scheduled Backup did not complete', 'destination' => 'components/system_administrator/backup_restore.php'],
        ['key' => 'platform.service.unhealthy', 'signal' => 'service_unhealthy_count', 'threshold' => 'service_unhealthy_count', 'severity' => 'critical', 'category' => 'system_health', 'title' => 'Platform service is unhealthy', 'destination' => 'components/system_administrator/system_health.php'],
        ['key' => 'platform.ml.stale-model', 'signal' => 'ml_model_age_days', 'threshold' => 'ml_model_age_days', 'severity' => 'warning', 'category' => 'ml_health', 'title' => 'Demand Forecast model is stale', 'destination' => 'components/system_administrator/ml_settings.php'],
        ['key' => 'platform.service.warning', 'signal' => 'service_warning_count', 'threshold' => 'service_unhealthy_count', 'severity' => 'warning', 'category' => 'system_health', 'title' => 'Platform check needs review', 'destination' => 'components/system_administrator/system_health.php'],
        ['key' => 'platform.database.setup', 'signal' => 'database_setup_incomplete', 'fixed_threshold' => 1.0, 'severity' => 'warning', 'category' => 'system_health', 'title' => 'Database setup incomplete', 'destination' => 'components/system_administrator/system_health.php'],
        ['key' => 'platform.forecasting.failure', 'signal' => 'forecasting_failure_count', 'fixed_threshold' => 1.0, 'severity' => 'critical', 'category' => 'ml_health', 'title' => 'Demand Forecast service failed', 'destination' => 'components/system_administrator/system_health.php'],
        ['key' => 'platform.forecasting.warning', 'signal' => 'forecasting_warning_count', 'fixed_threshold' => 1.0, 'severity' => 'warning', 'category' => 'ml_health', 'title' => 'Demand Forecast check needs review', 'destination' => 'components/system_administrator/system_health.php'],
        ['key' => 'platform.recovery-account.active', 'signal' => 'recovery_account_active_count', 'threshold' => 'recovery_account_active_count', 'severity' => 'critical', 'category' => 'recovery_account', 'title' => 'Recovery Account is unsealed', 'destination' => 'components/system_administrator/audit_logs.php'],
    ];

    private const STORE_RULES = [
        ['key' => 'store.cash.variance', 'signal' => 'cash_variance_amount', 'threshold' => 'cash_variance_amount', 'severity' => 'critical', 'category' => 'cash', 'title' => 'Cash variance exceeds tolerance', 'destination' => 'components/report/report_generation.php', 'absolute' => true],
        ['key' => 'store.inventory.overdue', 'signal' => 'oldest_inventory_risk_hours', 'threshold' => 'inventory_overdue_hours', 'severity' => 'warning', 'category' => 'inventory', 'title' => 'Follow up with Inventory Manager', 'destination' => 'components/administrator/stock_issues.php'],
        ['key' => 'store.inventory.high-value', 'signal' => 'inventory_risk_value', 'threshold' => 'inventory_high_value_amount', 'severity' => 'critical', 'category' => 'inventory', 'title' => 'Follow up with Inventory Manager', 'destination' => 'components/administrator/stock_issues.php'],
        ['key' => 'store.fiscal-period.closing', 'signal' => 'fiscal_period_days_remaining', 'threshold' => 'fiscal_period_days_to_close', 'severity' => 'warning', 'category' => 'fiscal_period', 'title' => 'Fiscal Period is approaching closure', 'destination' => 'components/system_administrator/fiscal_periods.php', 'comparison' => 'at_most'],
        ['key' => 'store.fiscal-period.overdue', 'signal' => 'fiscal_period_overdue_count', 'fixed_threshold' => 1.0, 'severity' => 'critical', 'category' => 'fiscal_period', 'title' => 'Fiscal Period action is overdue', 'destination' => 'components/system_administrator/fiscal_periods.php'],
        ['key' => 'store.forecasting.candidate-review', 'signal' => 'forecasting_candidate_review', 'fixed_threshold' => 1.0, 'severity' => 'warning', 'category' => 'forecasting', 'title' => 'Qualified forecast model awaiting review', 'destination' => 'components/administrator/model_review.php'],
        ['key' => 'store.forecasting.failure', 'signal' => 'forecasting_failure', 'fixed_threshold' => 1.0, 'severity' => 'critical', 'category' => 'forecasting', 'title' => 'Demand forecast generation failed', 'destination' => 'components/report/predictions.php'],
        ['key' => 'store.forecasting.setup-due', 'signal' => 'forecasting_setup_due', 'fixed_threshold' => 1.0, 'severity' => 'warning', 'category' => 'forecasting', 'title' => 'Sales history is ready; no model approved', 'destination' => 'components/administrator/model_review.php'],
    ];

    public function __construct(private AttentionSettingsService $settings, private Clock $clock)
    {
    }

    public function evaluate(string $role, array $signals): array
    {
        $rules = $role === 'super_admin'
            ? self::PLATFORM_RULES
            : ($role === 'admin' ? self::STORE_RULES : []);
        $thresholds = $this->settings->thresholdsFor($role);
        $items = [];

        if ($role === 'admin' && array_key_exists('stock_issues', $signals)) {
            unset($signals['oldest_inventory_risk_hours'], $signals['inventory_risk_value']);
            foreach ($signals['stock_issues'] as $issue) {
                $highValue = (float)$issue['risk_value'] >= $thresholds['inventory_high_value_amount'];
                if (!$highValue && (float)$issue['age_hours'] < $thresholds['inventory_overdue_hours']) continue;
                $items[] = new AttentionItem('store.inventory.issue.' . $issue['adjustment_id'],
                    $highValue ? 'critical' : 'warning', 'inventory',
                    ($highValue ? 'High-value Stock Issue #' : 'Overdue Stock Issue #') . $issue['adjustment_id'],
                    'Follow up with Inventory Manager. Administrator oversight is read-only. Report value: PHP '
                        . $this->number((float)$issue['risk_value']) . '. Hours pending: ' . $this->number((float)$issue['age_hours']) . '.',
                    $this->date($issue['reported_at']), 'components/administrator/stock_issues.php?detail=' . $issue['adjustment_id']);
            }
        }

        foreach ($rules as $rule) {
            if (!array_key_exists($rule['signal'], $signals)) {
                continue;
            }
            $signal = is_array($signals[$rule['signal']])
                ? $signals[$rule['signal']]
                : ['value' => $signals[$rule['signal']]];
            $value = (float)($signal['value'] ?? 0);
            if (!empty($rule['absolute'])) {
                $value = abs($value);
            }
            $threshold = (float)($rule['fixed_threshold'] ?? $thresholds[$rule['threshold']] ?? INF);
            $active = ($rule['comparison'] ?? 'at_least') === 'at_most'
                ? $value >= 0 && $value <= $threshold
                : $value > 0 && $value >= $threshold;
            if (!$active) {
                continue;
            }

            $items[] = new AttentionItem(
                $rule['key'],
                $rule['severity'],
                $rule['category'],
                $rule['title'],
                isset($signal['explanation'])
                    ? (string)$signal['explanation']
                    : $this->explanation($rule['signal'], $value, $threshold),
                $this->date($signal['detected_at'] ?? null),
                $rule['destination'],
                array_key_exists('count', $signal) ? max(0, (int)$signal['count']) : null,
                // Model freshness is advisory; security and failure conditions are required.
                $rule['key'] !== 'platform.ml.stale-model'
            );
        }

        usort($items, static function (AttentionItem $left, AttentionItem $right): int {
            $severity = self::SEVERITY_ORDER[$left->severity] <=> self::SEVERITY_ORDER[$right->severity];
            if ($severity !== 0) {
                return $severity;
            }
            $detected = $left->detectedAt <=> $right->detectedAt;
            return $detected !== 0 ? $detected : strcmp($left->key, $right->key);
        });

        return $items;
    }

    private function date(mixed $value): DateTimeImmutable
    {
        if ($value instanceof DateTimeImmutable) {
            return $value;
        }
        return is_string($value) && $value !== ''
            ? new DateTimeImmutable($value)
            : $this->clock->now();
    }

    private function explanation(string $signal, float $value, float $threshold): string
    {
        $current = $this->number($value);
        $limit = $this->number($threshold);

        return match ($signal) {
            'cash_variance_amount' => 'A closed Cashier Shift has a cash difference of PHP ' . $current . '. Review the shift and its cash records.',
            'fiscal_period_days_remaining' => 'Review open Cashier Shifts, GCash sessions, and pending Inventory Counts before the fiscal period ends.',
            'fiscal_period_overdue_count' => 'Review fiscal periods that are still open past their end date. New transactions need a current fiscal period.',
            'inventory_escalated_count' => 'Follow up with Inventory Manager. ' . $current . ' pending Stock Issues. Administrator oversight is read-only.',
            'oldest_inventory_risk_hours', 'oldest_unresolved_inventory_hours' => 'Follow up with Inventory Manager. Oldest pending Stock Issue has waited ' . $current . ' hours. Review threshold: ' . $limit . ' hours. Administrator oversight is read-only.',
            'inventory_risk_value' => 'Follow up with Inventory Manager. Pending Stock Issue value reaches ' . $current . '. Review threshold: ' . $limit . '. Administrator oversight is read-only.',
            'failed_login_count' => $current . ' unreviewed failed sign-ins in the last 24 hours. Review threshold: ' . $limit . '. Review and clear in Protected Audit Records.',
            'locked_account_count' => $current . ' locked ' . ($value === 1.0 ? 'account requires' : 'accounts require') . ' review. Review threshold: ' . $limit . '.',
            'backup_age_days' => $value >= 9999
                ? 'No successful Database Backup is recorded. Review threshold: ' . $limit . ' ' . ($threshold === 1.0 ? 'day.' : 'days.')
                : 'The latest Database Backup is ' . $current . ' ' . ($value === 1.0 ? 'day' : 'days') . ' old. Review threshold: ' . $limit . ' ' . ($threshold === 1.0 ? 'day.' : 'days.'),
            'recovery_failure_count' => $current . ' Database Restore ' . ($value === 1.0 ? 'failure was' : 'failures were') . ' detected. Review threshold: ' . $limit . '.',
            'scheduled_backup_failure_count' => $current . ' Scheduled Backup ' . ($value === 1.0 ? 'failure was' : 'failures were') . ' detected in the last 24 hours. Review Backup history and the Windows task. Review threshold: ' . $limit . '.',
            'service_unhealthy_count' => $current . ' platform service ' . ($value === 1.0 ? 'check requires' : 'checks require') . ' attention. Review threshold: ' . $limit . '.',
            'service_warning_count' => $current . ' platform ' . ($value === 1.0 ? 'check needs' : 'checks need') . ' review. Open System Health for the next action.',
            'database_setup_incomplete' => 'Complete database setup. Import the schema if needed, then run: php src/backend/scripts/migrate.php',
            'forecasting_failure_count' => 'A Demand Forecast service failed. Open System Health to diagnose the failure.',
            'forecasting_warning_count' => 'A Demand Forecast check needs review. Open System Health for the next action.',
            'ml_model_age_days' => $value >= 9999
                ? 'No recent successful Demand Forecast model run is recorded. Review threshold: ' . $limit . ' ' . ($threshold === 1.0 ? 'day.' : 'days.')
                : 'The Demand Forecast model is ' . $current . ' ' . ($value === 1.0 ? 'day' : 'days') . ' old. Review threshold: ' . $limit . ' ' . ($threshold === 1.0 ? 'day.' : 'days.'),
            'forecasting_candidate_review' => 'A qualified candidate forecast model has passed technical checks and awaits local Administrator review.',
            'forecasting_failure' => 'Demand forecast generation failed. Inspect forecast exceptions or generate a new forecast.',
            'recovery_account_active_count' => $current . ' unsealed Recovery ' . ($value === 1.0 ? 'Account requires' : 'Accounts require') . ' review. Review threshold: ' . $limit . '.',
            default => 'Current value: ' . $current . '. Review threshold: ' . $limit . '.',
        };
    }

    private function number(float $value): string
    {
        return rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.');
    }
}
