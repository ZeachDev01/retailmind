<?php

return [
    'key' => '202612010001_resolve_legacy_training_readiness',
    'description' => 'Resolve obsolete forecasting history notifications',
    'up' => static function (PDO $pdo): void {
        $keys = "'store.forecasting.readiness', 'store.forecasting.coldstart',
                 'platform-training.readiness', 'platform-training.coldstart'";
        $pdo->exec("UPDATE attention_states SET is_active = 0, resolved_at = CURRENT_TIMESTAMP
            WHERE is_active = 1 AND attention_key IN ({$keys})");
        $pdo->exec("UPDATE notifications
            SET resolved_at = COALESCE(resolved_at, CURRENT_TIMESTAMP), email_pending = 0
            WHERE (resolved_at IS NULL OR email_pending = 1) AND attention_key IN ({$keys})");
    },
];
