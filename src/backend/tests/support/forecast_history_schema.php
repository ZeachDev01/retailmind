<?php
declare(strict_types=1);

function createForecastHistorySchema(PDO $pdo): void
{
    $pdo->exec("
        CREATE TABLE products (
            product_id INTEGER PRIMARY KEY AUTOINCREMENT,
            sku TEXT,
            product_name TEXT,
            category_id INT DEFAULT 1,
            unit_price REAL DEFAULT 100.0,
            cost_price REAL DEFAULT 70.0,
            supplier_lead_time_days INT DEFAULT 7,
            minimum_order_quantity INT DEFAULT 1,
            reorder_level INT DEFAULT 10,
            safety_stock INT DEFAULT 5,
            units_per_package INT DEFAULT 1,
            status TEXT DEFAULT 'active'
        );
        CREATE TABLE inventory (
            product_id INT PRIMARY KEY,
            quantity_on_hand INT DEFAULT 0
        );
        CREATE TABLE forecast_sales_imports (
            product_id INT,
            sale_date TEXT,
            quantity INT,
            PRIMARY KEY (product_id, sale_date)
        );
        CREATE TABLE store_calendar (
            calendar_id INTEGER PRIMARY KEY AUTOINCREMENT,
            calendar_date TEXT,
            status TEXT,
            reason TEXT,
            recorded_by INT,
            recorded_at TEXT DEFAULT CURRENT_TIMESTAMP
        );
        CREATE TABLE store_weekly_schedule (
            schedule_id INTEGER PRIMARY KEY AUTOINCREMENT,
            effective_date TEXT NOT NULL,
            monday_open INTEGER NOT NULL DEFAULT 1,
            tuesday_open INTEGER NOT NULL DEFAULT 1,
            wednesday_open INTEGER NOT NULL DEFAULT 1,
            thursday_open INTEGER NOT NULL DEFAULT 1,
            friday_open INTEGER NOT NULL DEFAULT 1,
            saturday_open INTEGER NOT NULL DEFAULT 0,
            sunday_open INTEGER NOT NULL DEFAULT 0,
            recorded_by INTEGER NOT NULL DEFAULT 1,
            source TEXT NOT NULL DEFAULT 'manual',
            recorded_at TEXT DEFAULT CURRENT_TIMESTAMP
        );
        CREATE TABLE scheduled_demand_drivers (
            driver_id INTEGER PRIMARY KEY AUTOINCREMENT,
            product_id INT NOT NULL,
            driver_type TEXT NOT NULL,
            effective_date TEXT NOT NULL,
            scheduled_at TEXT NOT NULL,
            details_json TEXT NOT NULL
        );
    ");
}
