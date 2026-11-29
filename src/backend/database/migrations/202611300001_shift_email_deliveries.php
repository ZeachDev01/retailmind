<?php
return [
    'key' => '202611300001_shift_email_deliveries',
    'description' => 'Durable bounded shift reminder dispatch and provider evidence',
    'up' => static function (PDO $pdo): void {
        $pdo->exec("CREATE TABLE IF NOT EXISTS shift_email_deliveries (
            shift_id INT NOT NULL, user_id INT NOT NULL, address VARCHAR(190) NULL,
            outcome VARCHAR(16) NOT NULL, original_deadline DATETIME NULL,
            attempted_at DATETIME NULL, next_attempt_at DATETIME NULL,
            provider_message_id VARCHAR(255) NULL, detail TEXT NULL,
            PRIMARY KEY (shift_id,user_id), UNIQUE KEY shift_email_address (shift_id,address)
        ) ENGINE=InnoDB");
        if (!App\Database\Schema::columnExists($pdo, 'email_delivery_log', 'outcome')) {
            $pdo->exec('ALTER TABLE email_delivery_log ADD outcome VARCHAR(16) NULL, ADD provider_message_id VARCHAR(255) NULL');
        }
    },
];
