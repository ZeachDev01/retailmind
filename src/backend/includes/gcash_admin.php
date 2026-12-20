<?php
// Presentation helpers shared by the GCash Admin Overview page and its fragments.

if (!function_exists('gcash_admin_e')) {
    function gcash_admin_e(mixed $val): string
    {
        return htmlspecialchars((string)$val, ENT_QUOTES, 'UTF-8');
    }
}

if (!function_exists('gcash_admin_money')) {
    function gcash_admin_money(mixed $val): string
    {
        if ($val === null || $val === '') return '—';
        return ((float)$val < 0 ? '−' : '') . '₱' . number_format(abs((float)$val), 2);
    }
}

function gcash_admin_date(string $formatted): string
{
    $parts = explode(' · ', $formatted, 2);
    return gcash_admin_e($parts[0]) . (isset($parts[1]) ? '<small class="gcash-cell-meta">' . gcash_admin_e($parts[1]) . '</small>' : '');
}

function gcash_admin_type(string $type): string
{
    $icon = match ($type) {
        'Cash-In' => 'arrow-down-left',
        'Cash-Out' => 'arrow-up-right',
        default => 'arrow-left-right',
    };
    return '<span class="gcash-type-badge"><i class="bi bi-' . $icon . '" aria-hidden="true"></i>' . gcash_admin_e($type) . '</span>';
}

function gcash_admin_delta(?float $change): string
{
    if ($change === null || $change == 0) return gcash_admin_money($change);
    $class = $change > 0 ? 'gcash-delta-positive' : 'gcash-delta-negative';
    return '<strong class="' . $class . '">' . ($change > 0 ? '+' : '') . gcash_admin_money($change) . '</strong>';
}
