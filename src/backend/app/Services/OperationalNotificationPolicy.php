<?php
namespace App\Services;

use PDO;

/** Store policy replaces historical personal choices for optional operations. */
final class OperationalNotificationPolicy
{
    public const DEFAULTS = ['notify_low_stock' => '1', 'notify_adjustment' => '0', 'notify_inapp' => '1', 'notify_email' => '0'];

    public static function settings(PDO $pdo): array
    {
        $settings = self::DEFAULTS;
        foreach ($pdo->query("SELECT setting_key, setting_value FROM store_settings WHERE setting_key IN ('notify_low_stock','notify_adjustment','notify_inapp','notify_email')")->fetchAll(PDO::FETCH_KEY_PAIR) as $key => $value) {
            $settings[$key] = $value;
        }
        return $settings;
    }

    public static function enabled(PDO $pdo, string $key): bool
    {
        if (!array_key_exists($key, self::DEFAULTS)) throw new \InvalidArgumentException('Unknown notification setting.');
        return self::settings($pdo)[$key] === '1';
    }

    public static function validate(array $input): array
    {
        $settings = [];
        foreach (self::DEFAULTS as $key => $default) {
            if (!is_string($input[$key] ?? null) || !in_array($input[$key], ['0', '1'], true)) {
                throw new \InvalidArgumentException('Choose On or Off for each notification setting.');
            }
            $settings[$key] = $input[$key];
        }
        return $settings;
    }
}
