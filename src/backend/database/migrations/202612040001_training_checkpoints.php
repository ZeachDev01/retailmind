<?php

use App\Database\Schema;

return [
    'key' => '202612040001_training_checkpoints',
    'description' => 'Track completed model training checkpoints',
    'up' => static function (PDO $pdo): void {
        Schema::addColumnIfMissing($pdo, 'ml_jobs', 'training_checkpoints', 'TINYINT UNSIGNED NULL');
    },
];
