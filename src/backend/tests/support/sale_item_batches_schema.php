<?php
declare(strict_types=1);

function createSaleItemBatchesSchema(PDO $pdo): void
{
    $pdo->exec("CREATE TABLE sale_item_batches (
        sale_item_batch_id INTEGER PRIMARY KEY AUTOINCREMENT,
        sale_item_id INTEGER NOT NULL,
        batch_id INTEGER NULL,
        quantity INTEGER NOT NULL,
        unit_cost REAL NULL,
        cost_price REAL NULL,
        cost_status TEXT NOT NULL DEFAULT 'missing',
        cost_source TEXT NULL,
        cost_provenance TEXT NULL
    )");
}
