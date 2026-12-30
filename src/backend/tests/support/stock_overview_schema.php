<?php
declare(strict_types=1);

function createStockOverviewSchema(PDO $pdo): void
{
    $pdo->exec("CREATE TABLE categories (
        category_id INTEGER PRIMARY KEY AUTOINCREMENT,
        category_name TEXT NOT NULL
    )");

    $pdo->exec("CREATE TABLE products (
        supplier_pullout_eligible INTEGER NOT NULL DEFAULT 1,
        product_id INTEGER PRIMARY KEY AUTOINCREMENT,
        branch_id INTEGER NOT NULL DEFAULT 1,
        sku TEXT NOT NULL,
        barcode TEXT NOT NULL DEFAULT '',
        case_barcode TEXT NOT NULL DEFAULT '',
        product_name TEXT NOT NULL,
        brand TEXT NOT NULL DEFAULT '',
        category_id INTEGER NOT NULL DEFAULT 1,
        unit_price REAL NOT NULL DEFAULT 10.0,
        cost_price REAL NOT NULL DEFAULT 5.0,
        reorder_level INTEGER NOT NULL DEFAULT 5,
        safety_stock INTEGER NOT NULL DEFAULT 2,
        minimum_order_quantity INTEGER NOT NULL DEFAULT 1,
        units_per_package INTEGER NOT NULL DEFAULT 1,
        quantity_sold INTEGER NOT NULL DEFAULT 0,
        quantity_purchased INTEGER NOT NULL DEFAULT 0,
        supplier TEXT NULL,
        preferred_supplier TEXT NULL,
        expiration_date TEXT NULL,
        status TEXT NOT NULL DEFAULT 'active',
        product_image TEXT,
        warning_lead_time_days INTEGER,
        created_by INTEGER NULL
    )");

    $pdo->exec("CREATE TABLE inventory (
        product_id INTEGER PRIMARY KEY,
        quantity_on_hand INTEGER NOT NULL DEFAULT 0
    )");

    $pdo->exec("CREATE TABLE product_batches (
        batch_id INTEGER PRIMARY KEY AUTOINCREMENT,
        product_id INTEGER NOT NULL,
        receiving_id INTEGER NULL,
        batch_number TEXT NULL,
        quantity INTEGER NOT NULL,
        remaining_quantity INTEGER NOT NULL,
        sealed_quantity INTEGER NOT NULL DEFAULT 0,
        loose_quantity INTEGER NOT NULL DEFAULT 0,
        expiration_date TEXT NULL,
        date_received TEXT NOT NULL,
        supplier TEXT NULL,
        created_at TEXT DEFAULT CURRENT_TIMESTAMP
    )");
}
