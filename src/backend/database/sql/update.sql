-- RetailMind single-run UPDATE, procurement cleanup through 2026-10-15.
-- Select the existing RetailMind database in phpMyAdmin, then import this file.
-- Back up first; stop Store activity during import. DDL commits independently.
-- Retained business records and passwords are preserved; retired development procurement tables/links are dropped.
-- Re-running repairs schema even when schema_migrations incorrectly says applied.
-- Requires the existing base RetailMind tables; use schema.sql for a fresh install.
-- Includes SQL dependencies only; PHP/Composer, Python, .env and private storage stay separate.
-- No CREATE ROUTINE permission or DELIMITER support required. Stop on the first SQL error.
SET @rm_old_sql_mode = @@SESSION.sql_mode;
SET SESSION sql_mode = 'STRICT_ALL_TABLES,NO_ENGINE_SUBSTITUTION';
SET NAMES utf8mb4;
SET @rm_old_time_zone = @@SESSION.time_zone;
SET SESSION time_zone = '+08:00';
CREATE TABLE IF NOT EXISTS schema_migrations (migration_key VARCHAR(100) PRIMARY KEY, description VARCHAR(255) NOT NULL, applied_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 202608040001_auth_security: Authentication security tables and mandatory password-change support
CREATE TABLE IF NOT EXISTS login_attempts (
            attempt_id BIGINT AUTO_INCREMENT PRIMARY KEY,
            username VARCHAR(100) NOT NULL,
            ip_address VARCHAR(45) NOT NULL,
            was_successful BOOLEAN NOT NULL DEFAULT FALSE,
            attempted_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_login_attempts_identity (username, ip_address, attempted_at),
            INDEX idx_login_attempts_time (attempted_at)
        );
CREATE TABLE IF NOT EXISTS password_reset_tokens (
            reset_id BIGINT AUTO_INCREMENT PRIMARY KEY,
            user_id INT NOT NULL,
            token_hash VARCHAR(255) NOT NULL UNIQUE,
            expires_at DATETIME NOT NULL,
            used_at DATETIME NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_password_reset_tokens_expiry (expires_at)
        );
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='users' AND column_name='failed_login_attempts'), 'ALTER TABLE `users` ADD COLUMN `failed_login_attempts` INT NOT NULL DEFAULT 0', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='users' AND column_name='locked_until'), 'ALTER TABLE `users` ADD COLUMN `locked_until` DATETIME NULL', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='users' AND column_name='last_login_at'), 'ALTER TABLE `users` ADD COLUMN `last_login_at` DATETIME NULL', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='users' AND column_name='session_version'), 'ALTER TABLE `users` ADD COLUMN `session_version` INT NOT NULL DEFAULT 1', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='users' AND column_name='password_changed_at'), 'ALTER TABLE `users` ADD COLUMN `password_changed_at` DATETIME NULL', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='users' AND column_name='must_change_password'), 'ALTER TABLE `users` ADD COLUMN `must_change_password` BOOLEAN NOT NULL DEFAULT TRUE', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.key_column_usage WHERE constraint_schema=DATABASE() AND table_name='password_reset_tokens' AND column_name='user_id' AND referenced_table_name='users' AND referenced_column_name='user_id'), 'ALTER TABLE `password_reset_tokens` ADD CONSTRAINT `fk_password_reset_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`user_id`) ON DELETE CASCADE', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
UPDATE users SET must_change_password = 1 WHERE username = 'superadmin' AND password_changed_at IS NULL;
INSERT INTO schema_migrations (migration_key,description) VALUES ('202608040001_auth_security','Authentication security tables and mandatory password-change support') ON DUPLICATE KEY UPDATE description=VALUES(description);

-- 202608040002_operational_updates: Operational workflow tables and columns
CREATE TABLE IF NOT EXISTS schema_migrations (
        migration_key VARCHAR(100) PRIMARY KEY,
        description VARCHAR(255) NOT NULL,
        applied_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS cashier_shifts (
        shift_id INT AUTO_INCREMENT PRIMARY KEY,
        cashier_id INT NOT NULL,
        register_id INT NULL,
        opened_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        opening_cash DECIMAL(12,2) NOT NULL DEFAULT 0.00,
        status ENUM('open','closed') NOT NULL DEFAULT 'open',
        closed_at TIMESTAMP NULL,
        expected_cash DECIMAL(12,2) NULL,
        actual_cash DECIMAL(12,2) NULL,
        cash_variance DECIMAL(12,2) NULL,
        variance_threshold DECIMAL(12,2) NULL,
        variance_review_required TINYINT(1) NOT NULL DEFAULT 0,
        payment_totals TEXT NULL,
        closing_notes TEXT NULL,
        closed_by INT NULL,
        intervention_reason TEXT NULL,
        reviewed_by INT NULL,
        reviewed_at TIMESTAMP NULL,
        open_cashier_id INT GENERATED ALWAYS AS (IF(status = 'open', cashier_id, NULL)) STORED,
        open_register_id INT GENERATED ALWAYS AS (IF(status = 'open', register_id, NULL)) STORED,
        UNIQUE KEY uq_cashier_shifts_open_cashier (open_cashier_id),
        UNIQUE KEY uq_cashier_shifts_open_register (open_register_id),
        INDEX idx_cashier_shifts_cashier_status (cashier_id, status),
        INDEX idx_cashier_shifts_register (register_id),
        INDEX idx_cashier_shifts_closed_by (closed_by),
        INDEX idx_cashier_shifts_opened_at (opened_at),
        INDEX idx_cashier_shifts_variance_review (variance_review_required, status, closed_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS cash_drawer_movements (
        drawer_movement_id INT AUTO_INCREMENT PRIMARY KEY,
        shift_id INT NOT NULL,
        movement_type ENUM('pay_in','pay_out','cash_in','cash_out','safe_drop') NOT NULL,
        amount DECIMAL(12,2) NOT NULL,
        reason VARCHAR(255) NOT NULL,
        note VARCHAR(255) NULL,
        cashier_id INT NOT NULL,
        recorded_by INT NOT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_drawer_movements_shift (shift_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS held_sales (
        held_sale_id INT AUTO_INCREMENT PRIMARY KEY,
        cashier_id INT NOT NULL,
        shift_id INT NULL,
        reference_no VARCHAR(50) NOT NULL UNIQUE,
        customer_label VARCHAR(120) NULL,
        cart_json LONGTEXT NOT NULL,
        item_count INT NOT NULL DEFAULT 0,
        total_amount DECIMAL(12,2) NOT NULL DEFAULT 0.00,
        status ENUM('held','resumed','cancelled','expired') NOT NULL DEFAULT 'held',
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        expires_at DATETIME NULL,
        resolved_at DATETIME NULL,
        INDEX idx_held_sales_cashier_status (cashier_id, status),
        INDEX idx_held_sales_expiry (expires_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS held_sale_items (
        held_sale_item_id INT AUTO_INCREMENT PRIMARY KEY,
        held_sale_id INT NOT NULL,
        cart_key VARCHAR(100) NOT NULL,
        line_position INT NOT NULL,
        product_id INT NOT NULL,
        selling_form ENUM('piece','pack') NOT NULL,
        pack_size INT NULL,
        product_name TEXT NOT NULL,
        quantity INT NOT NULL,
        price DECIMAL(12,2) NOT NULL,
        server_price DECIMAL(12,2) NOT NULL,
        stock INT NULL,
        reorder_level INT NOT NULL DEFAULT 0,
        safety_stock INT NOT NULL DEFAULT 0,
        sku VARCHAR(255) NULL,
        barcode VARCHAR(255) NULL,
        product_image VARCHAR(255) NULL,
        UNIQUE KEY uq_held_sale_items_key (held_sale_id, cart_key),
        INDEX idx_held_sale_items_order (held_sale_id, line_position),
        CONSTRAINT fk_held_sale_items_sale FOREIGN KEY (held_sale_id) REFERENCES held_sales (held_sale_id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS promotions (
        promotion_id INT AUTO_INCREMENT PRIMARY KEY,
        promotion_name VARCHAR(150) NOT NULL,
        discount_type ENUM('percentage','fixed') NOT NULL,
        discount_value DECIMAL(12,2) NOT NULL,
        scope ENUM('all','product','category') NOT NULL DEFAULT 'all',
        product_id INT NULL,
        category_id INT NULL,
        minimum_quantity INT NOT NULL DEFAULT 1,
        starts_at DATETIME NOT NULL,
        ends_at DATETIME NOT NULL,
        status ENUM('active','inactive') NOT NULL DEFAULT 'active',
        created_by INT NOT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        INDEX idx_promotions_active_window (status, starts_at, ends_at),
        INDEX idx_promotions_product (product_id),
        INDEX idx_promotions_category (category_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS forecast_decisions (
        forecast_decision_id INT AUTO_INCREMENT PRIMARY KEY,
        prediction_id INT NOT NULL,
        product_id INT NOT NULL,
        original_suggested_qty INT NOT NULL DEFAULT 0,
        final_quantity INT NOT NULL DEFAULT 0,
        decision ENUM('accepted','modified','rejected') NOT NULL,
        override_reason TEXT NULL,
        decided_by INT NOT NULL,
        decided_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_forecast_decisions_prediction (prediction_id),
        INDEX idx_forecast_decisions_product (product_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS cycle_count_schedules (
        schedule_id INT AUTO_INCREMENT PRIMARY KEY,
        product_id INT NOT NULL,
        abc_class ENUM('A','B','C') NOT NULL DEFAULT 'C',
        frequency_days INT NOT NULL DEFAULT 90,
        next_count_date DATE NOT NULL,
        priority_score DECIMAL(10,2) NOT NULL DEFAULT 0.00,
        status ENUM('scheduled','completed','skipped') NOT NULL DEFAULT 'scheduled',
        assigned_to INT NULL,
        created_by INT NOT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        completed_at TIMESTAMP NULL,
        INDEX idx_cycle_product_status (product_id, status),
        INDEX idx_cycle_count_next_date (next_count_date, status)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='sales' AND column_name='shift_id'), 'ALTER TABLE `sales` ADD COLUMN `shift_id` INT NULL AFTER cashier_id', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='sales' AND column_name='gross_amount'), 'ALTER TABLE `sales` ADD COLUMN `gross_amount` DECIMAL(12,2) NULL AFTER total_amount', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='sales' AND column_name='discount_type'), 'ALTER TABLE `sales` ADD COLUMN `discount_type` ENUM(''none'',''percentage'',''fixed'') NOT NULL DEFAULT ''none'' AFTER gross_amount', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='sales' AND column_name='discount_value'), 'ALTER TABLE `sales` ADD COLUMN `discount_value` DECIMAL(12,2) NOT NULL DEFAULT 0.00 AFTER discount_type', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='sales' AND column_name='discount_amount'), 'ALTER TABLE `sales` ADD COLUMN `discount_amount` DECIMAL(12,2) NOT NULL DEFAULT 0.00 AFTER discount_value', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='sales' AND column_name='discount_reason'), 'ALTER TABLE `sales` ADD COLUMN `discount_reason` VARCHAR(255) NULL AFTER discount_amount', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='sales' AND column_name='discount_authorized_by'), 'ALTER TABLE `sales` ADD COLUMN `discount_authorized_by` INT NULL AFTER discount_reason', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='sales' AND column_name='promotion_id'), 'ALTER TABLE `sales` ADD COLUMN `promotion_id` INT NULL AFTER discount_authorized_by', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='sales' AND column_name='promotion_name'), 'ALTER TABLE `sales` ADD COLUMN `promotion_name` VARCHAR(150) NULL AFTER promotion_id', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='products' AND column_name='base_unit'), 'ALTER TABLE `products` ADD COLUMN `base_unit` VARCHAR(40) NOT NULL DEFAULT ''piece'' AFTER units_per_package', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='products' AND column_name='receiving_unit'), 'ALTER TABLE `products` ADD COLUMN `receiving_unit` VARCHAR(40) NOT NULL DEFAULT ''package'' AFTER base_unit', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='products' AND column_name='case_barcode'), 'ALTER TABLE `products` ADD COLUMN `case_barcode` VARCHAR(80) NULL AFTER barcode', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='products' AND column_name='parent_product_id'), 'ALTER TABLE `products` ADD COLUMN `parent_product_id` INT NULL AFTER case_barcode', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='products' AND column_name='variant_label'), 'ALTER TABLE `products` ADD COLUMN `variant_label` VARCHAR(100) NULL AFTER parent_product_id', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='stock_receiving' AND column_name='received_packages'), 'ALTER TABLE `stock_receiving` ADD COLUMN `received_packages` INT NOT NULL DEFAULT 0 AFTER received_qty', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='stock_receiving' AND column_name='units_per_package_used'), 'ALTER TABLE `stock_receiving` ADD COLUMN `units_per_package_used` INT NOT NULL DEFAULT 1 AFTER received_packages', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.key_column_usage WHERE constraint_schema=DATABASE() AND table_name='cashier_shifts' AND column_name='cashier_id' AND referenced_table_name='users' AND referenced_column_name='user_id'), 'ALTER TABLE `cashier_shifts` ADD CONSTRAINT `fk_cashier_shifts_cashier` FOREIGN KEY (`cashier_id`) REFERENCES `users` (`user_id`) ON DELETE RESTRICT', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.key_column_usage WHERE constraint_schema=DATABASE() AND table_name='cashier_shifts' AND column_name='reviewed_by' AND referenced_table_name='users' AND referenced_column_name='user_id'), 'ALTER TABLE `cashier_shifts` ADD CONSTRAINT `fk_cashier_shifts_reviewer` FOREIGN KEY (`reviewed_by`) REFERENCES `users` (`user_id`) ON DELETE SET NULL', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.key_column_usage WHERE constraint_schema=DATABASE() AND table_name='cash_drawer_movements' AND column_name='shift_id' AND referenced_table_name='cashier_shifts' AND referenced_column_name='shift_id'), 'ALTER TABLE `cash_drawer_movements` ADD CONSTRAINT `fk_drawer_shift` FOREIGN KEY (`shift_id`) REFERENCES `cashier_shifts` (`shift_id`) ON DELETE CASCADE', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.key_column_usage WHERE constraint_schema=DATABASE() AND table_name='cash_drawer_movements' AND column_name='recorded_by' AND referenced_table_name='users' AND referenced_column_name='user_id'), 'ALTER TABLE `cash_drawer_movements` ADD CONSTRAINT `fk_drawer_recorded_by` FOREIGN KEY (`recorded_by`) REFERENCES `users` (`user_id`) ON DELETE RESTRICT', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.key_column_usage WHERE constraint_schema=DATABASE() AND table_name='held_sales' AND column_name='cashier_id' AND referenced_table_name='users' AND referenced_column_name='user_id'), 'ALTER TABLE `held_sales` ADD CONSTRAINT `fk_held_sales_cashier` FOREIGN KEY (`cashier_id`) REFERENCES `users` (`user_id`) ON DELETE RESTRICT', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.key_column_usage WHERE constraint_schema=DATABASE() AND table_name='held_sales' AND column_name='shift_id' AND referenced_table_name='cashier_shifts' AND referenced_column_name='shift_id'), 'ALTER TABLE `held_sales` ADD CONSTRAINT `fk_held_sales_shift` FOREIGN KEY (`shift_id`) REFERENCES `cashier_shifts` (`shift_id`) ON DELETE SET NULL', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.key_column_usage WHERE constraint_schema=DATABASE() AND table_name='promotions' AND column_name='product_id' AND referenced_table_name='products' AND referenced_column_name='product_id'), 'ALTER TABLE `promotions` ADD CONSTRAINT `fk_promotions_product` FOREIGN KEY (`product_id`) REFERENCES `products` (`product_id`) ON DELETE CASCADE', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.key_column_usage WHERE constraint_schema=DATABASE() AND table_name='promotions' AND column_name='category_id' AND referenced_table_name='categories' AND referenced_column_name='category_id'), 'ALTER TABLE `promotions` ADD CONSTRAINT `fk_promotions_category` FOREIGN KEY (`category_id`) REFERENCES `categories` (`category_id`) ON DELETE CASCADE', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.key_column_usage WHERE constraint_schema=DATABASE() AND table_name='promotions' AND column_name='created_by' AND referenced_table_name='users' AND referenced_column_name='user_id'), 'ALTER TABLE `promotions` ADD CONSTRAINT `fk_promotions_created_by` FOREIGN KEY (`created_by`) REFERENCES `users` (`user_id`) ON DELETE RESTRICT', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.key_column_usage WHERE constraint_schema=DATABASE() AND table_name='forecast_decisions' AND column_name='prediction_id' AND referenced_table_name='stock_predictions' AND referenced_column_name='prediction_id'), 'ALTER TABLE `forecast_decisions` ADD CONSTRAINT `fk_forecast_decisions_prediction` FOREIGN KEY (`prediction_id`) REFERENCES `stock_predictions` (`prediction_id`) ON DELETE CASCADE', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.key_column_usage WHERE constraint_schema=DATABASE() AND table_name='forecast_decisions' AND column_name='product_id' AND referenced_table_name='products' AND referenced_column_name='product_id'), 'ALTER TABLE `forecast_decisions` ADD CONSTRAINT `fk_forecast_decisions_product` FOREIGN KEY (`product_id`) REFERENCES `products` (`product_id`) ON DELETE RESTRICT', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.key_column_usage WHERE constraint_schema=DATABASE() AND table_name='forecast_decisions' AND column_name='decided_by' AND referenced_table_name='users' AND referenced_column_name='user_id'), 'ALTER TABLE `forecast_decisions` ADD CONSTRAINT `fk_forecast_decisions_user` FOREIGN KEY (`decided_by`) REFERENCES `users` (`user_id`) ON DELETE RESTRICT', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.key_column_usage WHERE constraint_schema=DATABASE() AND table_name='cycle_count_schedules' AND column_name='product_id' AND referenced_table_name='products' AND referenced_column_name='product_id'), 'ALTER TABLE `cycle_count_schedules` ADD CONSTRAINT `fk_cycle_product` FOREIGN KEY (`product_id`) REFERENCES `products` (`product_id`) ON DELETE CASCADE', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.key_column_usage WHERE constraint_schema=DATABASE() AND table_name='cycle_count_schedules' AND column_name='assigned_to' AND referenced_table_name='users' AND referenced_column_name='user_id'), 'ALTER TABLE `cycle_count_schedules` ADD CONSTRAINT `fk_cycle_assigned` FOREIGN KEY (`assigned_to`) REFERENCES `users` (`user_id`) ON DELETE SET NULL', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.key_column_usage WHERE constraint_schema=DATABASE() AND table_name='cycle_count_schedules' AND column_name='created_by' AND referenced_table_name='users' AND referenced_column_name='user_id'), 'ALTER TABLE `cycle_count_schedules` ADD CONSTRAINT `fk_cycle_created_by` FOREIGN KEY (`created_by`) REFERENCES `users` (`user_id`) ON DELETE RESTRICT', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
INSERT INTO schema_migrations (migration_key,description) VALUES ('202608040003_integrity_constraints','Foreign-key protections for upgraded operational databases') ON DUPLICATE KEY UPDATE description=VALUES(description);

-- 202609130001_branch_management: Keep legacy scope columns for single-store compatibility.
CREATE TABLE IF NOT EXISTS privileges (
            privilege_id INT AUTO_INCREMENT PRIMARY KEY,
            privilege_key VARCHAR(80) NOT NULL UNIQUE,
            privilege_name VARCHAR(120) NOT NULL UNIQUE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS role_privileges (
            role_id INT NOT NULL,
            privilege_id INT NOT NULL,
            PRIMARY KEY (role_id, privilege_id),
            FOREIGN KEY (role_id) REFERENCES roles(role_id) ON DELETE CASCADE,
            FOREIGN KEY (privilege_id) REFERENCES privileges(privilege_id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS user_privileges (
            user_id INT NOT NULL,
            privilege_id INT NOT NULL,
            allowed BOOLEAN NOT NULL DEFAULT TRUE,
            PRIMARY KEY (user_id, privilege_id),
            FOREIGN KEY (user_id) REFERENCES users(user_id) ON DELETE CASCADE,
            FOREIGN KEY (privilege_id) REFERENCES privileges(privilege_id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
INSERT IGNORE INTO roles (role_name) VALUES ('seller');
INSERT IGNORE INTO privileges (privilege_key, privilege_name) VALUES
            ('manage_users', 'Manage user accounts'),
            ('manage_roles', 'Assign user roles'),
            ('manage_privileges', 'Manage user privileges'),
            ('manage_branches', 'Create and manage branches'),
            ('manage_inventory', 'Manage branch inventory'),
            ('view_inventory', 'View branch inventory');
INSERT IGNORE INTO role_privileges (role_id, privilege_id)
            SELECT r.role_id, p.privilege_id FROM roles r CROSS JOIN privileges p
            WHERE r.role_name IN ('super_admin', 'admin');
INSERT IGNORE INTO role_privileges (role_id, privilege_id)
            SELECT r.role_id, p.privilege_id FROM roles r CROSS JOIN privileges p
            WHERE r.role_name = 'inventory_manager' AND p.privilege_key IN ('manage_inventory', 'view_inventory');
INSERT IGNORE INTO role_privileges (role_id, privilege_id)
            SELECT r.role_id, p.privilege_id FROM roles r CROSS JOIN privileges p
            WHERE r.role_name IN ('seller', 'cashier') AND p.privilege_key = 'view_inventory';
INSERT INTO schema_migrations (migration_key,description) VALUES ('202609130001_branch_management','Branches, branch-scoped users and privilege assignments') ON DUPLICATE KEY UPDATE description=VALUES(description);

-- 202609130002_role_access_update: Make administrator inventory access read-only
DELETE rp FROM role_privileges rp
             JOIN roles r ON r.role_id = rp.role_id
             JOIN privileges p ON p.privilege_id = rp.privilege_id
             WHERE r.role_name IN ('admin', 'super_admin') AND p.privilege_key = 'manage_inventory';
INSERT INTO schema_migrations (migration_key,description) VALUES ('202609130002_role_access_update','Make administrator inventory access read-only') ON DUPLICATE KEY UPDATE description=VALUES(description);

-- 202609130003_superadmin_inventory_read_only: Make super administrator inventory access read-only
DELETE rp FROM role_privileges rp
             JOIN roles r ON r.role_id = rp.role_id
             JOIN privileges p ON p.privilege_id = rp.privilege_id
             WHERE r.role_name = 'super_admin' AND p.privilege_key = 'manage_inventory';
INSERT INTO schema_migrations (migration_key,description) VALUES ('202609130003_superadmin_inventory_read_only','Make super administrator inventory access read-only') ON DUPLICATE KEY UPDATE description=VALUES(description);

-- 202609130004_remove_seller_role: Replace the duplicate seller role with cashier
UPDATE users u JOIN roles old ON old.role_id=u.role_id JOIN roles cashier ON cashier.role_name='cashier' SET u.role_id=cashier.role_id WHERE old.role_name='seller';
SET @rm_sql = IF(EXISTS (SELECT 1 FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='user_roles'), 'INSERT IGNORE INTO user_roles (user_id,role_id,is_primary) SELECT ur.user_id,c.role_id,ur.is_primary FROM user_roles ur JOIN roles s ON s.role_id=ur.role_id AND s.role_name=''seller'' JOIN roles c ON c.role_name=''cashier''', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(EXISTS (SELECT 1 FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='user_roles'), 'DELETE ur FROM user_roles ur JOIN roles s ON s.role_id=ur.role_id WHERE s.role_name=''seller''', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
DELETE rp FROM role_privileges rp JOIN roles r ON r.role_id=rp.role_id WHERE r.role_name='seller';
DELETE r FROM roles r WHERE r.role_name='seller' AND EXISTS (SELECT 1 FROM (SELECT role_name FROM roles) available WHERE available.role_name='cashier');
INSERT INTO schema_migrations (migration_key,description) VALUES ('202609130004_remove_seller_role','Replace the duplicate seller role with cashier') ON DUPLICATE KEY UPDATE description=VALUES(description);

-- 202609140001_branch_scoped_product_identifiers is superseded by single-store product keys.
INSERT INTO schema_migrations (migration_key,description) VALUES ('202609140001_branch_scoped_product_identifiers','Allow product identifiers to be reused across branches') ON DUPLICATE KEY UPDATE description=VALUES(description);

-- 202609170001_profile_images: Optional generated profile image filename for user accounts
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='users' AND column_name='profile_image'), 'ALTER TABLE `users` ADD COLUMN `profile_image` VARCHAR(80) NULL AFTER email', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
INSERT INTO schema_migrations (migration_key,description) VALUES ('202609170001_profile_images','Optional generated profile image filename for user accounts') ON DUPLICATE KEY UPDATE description=VALUES(description);

-- 202609180001_singleton_store_scope is superseded by the fixed single-store scope.
INSERT INTO schema_migrations (migration_key,description) VALUES ('202609180001_singleton_store_scope','Resolve the singleton Store compatibility identity') ON DUPLICATE KEY UPDATE description=VALUES(description);

-- 202609180002_audit_record_categories: Categorize Protected Audit Records for authority-scoped visibility
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='activity_log' AND column_name='category'), 'ALTER TABLE `activity_log` ADD COLUMN `category` ENUM(''store_operation'',''security'',''recovery'',''platform_setting'',''recovery_account'') NULL AFTER `action`', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
UPDATE activity_log a SET category=CASE
          WHEN LOWER(TRIM(COALESCE(module,''))) IN ('users','user access') THEN CASE WHEN COALESCE((SELECT r.role_name FROM roles r WHERE r.role_id=JSON_UNQUOTE(JSON_EXTRACT(IF(JSON_VALID(a.new_value),a.new_value,'{}'),'$.role_id')) LIMIT 1),JSON_UNQUOTE(JSON_EXTRACT(IF(JSON_VALID(a.new_value),a.new_value,'{}'),'$.role')),JSON_UNQUOTE(JSON_EXTRACT(IF(JSON_VALID(a.new_value),a.new_value,'{}'),'$.target_role')),'')='super_admin' OR JSON_CONTAINS(COALESCE(JSON_EXTRACT(IF(JSON_VALID(a.new_value),a.new_value,'{}'),'$.roles'),'[]'),'"super_admin"') OR COALESCE((SELECT r.role_name FROM roles r WHERE r.role_id=JSON_UNQUOTE(JSON_EXTRACT(IF(JSON_VALID(a.previous_value),a.previous_value,'{}'),'$.role_id')) LIMIT 1),JSON_UNQUOTE(JSON_EXTRACT(IF(JSON_VALID(a.previous_value),a.previous_value,'{}'),'$.role')),JSON_UNQUOTE(JSON_EXTRACT(IF(JSON_VALID(a.previous_value),a.previous_value,'{}'),'$.target_role')),'')='super_admin' OR JSON_CONTAINS(COALESCE(JSON_EXTRACT(IF(JSON_VALID(a.previous_value),a.previous_value,'{}'),'$.roles'),'[]'),'"super_admin"') THEN 'security' WHEN COALESCE((SELECT r.role_name FROM roles r WHERE r.role_id=JSON_UNQUOTE(JSON_EXTRACT(IF(JSON_VALID(a.new_value),a.new_value,'{}'),'$.role_id')) LIMIT 1),JSON_UNQUOTE(JSON_EXTRACT(IF(JSON_VALID(a.new_value),a.new_value,'{}'),'$.role')),JSON_UNQUOTE(JSON_EXTRACT(IF(JSON_VALID(a.new_value),a.new_value,'{}'),'$.target_role')),'') IN ('admin','cashier','inventory_manager') OR JSON_CONTAINS(COALESCE(JSON_EXTRACT(IF(JSON_VALID(a.new_value),a.new_value,'{}'),'$.roles'),'[]'),'"admin"') OR JSON_CONTAINS(COALESCE(JSON_EXTRACT(IF(JSON_VALID(a.new_value),a.new_value,'{}'),'$.roles'),'[]'),'"cashier"') OR JSON_CONTAINS(COALESCE(JSON_EXTRACT(IF(JSON_VALID(a.new_value),a.new_value,'{}'),'$.roles'),'[]'),'"inventory_manager"') OR COALESCE((SELECT r.role_name FROM roles r WHERE r.role_id=JSON_UNQUOTE(JSON_EXTRACT(IF(JSON_VALID(a.previous_value),a.previous_value,'{}'),'$.role_id')) LIMIT 1),JSON_UNQUOTE(JSON_EXTRACT(IF(JSON_VALID(a.previous_value),a.previous_value,'{}'),'$.role')),JSON_UNQUOTE(JSON_EXTRACT(IF(JSON_VALID(a.previous_value),a.previous_value,'{}'),'$.target_role')),'') IN ('admin','cashier','inventory_manager') OR JSON_CONTAINS(COALESCE(JSON_EXTRACT(IF(JSON_VALID(a.previous_value),a.previous_value,'{}'),'$.roles'),'[]'),'"admin"') OR JSON_CONTAINS(COALESCE(JSON_EXTRACT(IF(JSON_VALID(a.previous_value),a.previous_value,'{}'),'$.roles'),'[]'),'"cashier"') OR JSON_CONTAINS(COALESCE(JSON_EXTRACT(IF(JSON_VALID(a.previous_value),a.previous_value,'{}'),'$.roles'),'[]'),'"inventory_manager"') THEN 'store_operation' ELSE 'security' END
          WHEN LOWER(CONCAT(COALESCE(module,''),' ',action)) LIKE '%recovery account%' THEN 'recovery_account'
          WHEN LOWER(CONCAT(COALESCE(module,''),' ',action)) LIKE '%backup & restore%' OR LOWER(CONCAT(COALESCE(module,''),' ',action)) REGEXP '(^|[^[:alnum:]_])(database )?(backup|restore)([^[:alnum:]_]|$)' THEN 'recovery'
          WHEN LOWER(CONCAT(COALESCE(module,''),' ',action)) LIKE '%platform setting%' OR LOWER(CONCAT(COALESCE(module,''),' ',action)) LIKE '%ml setting%' OR LOWER(CONCAT(COALESCE(module,''),' ',action)) LIKE '%demand forecasting%' THEN 'platform_setting'
          WHEN LOWER(CONCAT(COALESCE(module,''),' ',action)) LIKE '%authentication%' OR LOWER(CONCAT(COALESCE(module,''),' ',action)) REGEXP '(^|[^[:alnum:]_])(login|logout|password changed|password change)([^[:alnum:]_]|$)' THEN 'security'
          ELSE 'store_operation' END WHERE category IS NULL;
ALTER TABLE activity_log MODIFY category ENUM('store_operation','security','recovery','platform_setting','recovery_account') NOT NULL;
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name='activity_log' AND index_name='idx_activity_log_category_created'), 'ALTER TABLE `activity_log` ADD INDEX `idx_activity_log_category_created` (`category`, `created_at`)', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
INSERT INTO schema_migrations (migration_key,description) VALUES ('202609180002_audit_record_categories','Categorize Protected Audit Records for authority-scoped visibility') ON DUPLICATE KEY UPDATE description=VALUES(description);

-- 202609180003_emergency_access: Durable reason-bound Emergency Access sessions and audit correlation
CREATE TABLE IF NOT EXISTS platform_settings (
            setting_key VARCHAR(100) PRIMARY KEY,
            setting_value TEXT NOT NULL,
            updated_by INT NULL,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            CONSTRAINT fk_platform_settings_updated_by
                FOREIGN KEY (updated_by) REFERENCES users(user_id) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
INSERT IGNORE INTO platform_settings (setting_key, setting_value) VALUES ('emergency_access_duration_minutes', '15');
CREATE TABLE IF NOT EXISTS emergency_access_sessions (
            session_id BIGINT AUTO_INCREMENT PRIMARY KEY,
            actor_user_id INT NOT NULL,
            reason VARCHAR(500) NOT NULL,
            activated_at DATETIME NOT NULL,
            expires_at DATETIME NOT NULL,
            duration_minutes SMALLINT UNSIGNED NOT NULL,
            status ENUM('active','expired','revoked') NOT NULL DEFAULT 'active',
            revoked_at DATETIME NULL,
            revoked_by INT NULL,
            INDEX idx_emergency_actor_status (actor_user_id, status, expires_at),
            CONSTRAINT fk_emergency_actor FOREIGN KEY (actor_user_id) REFERENCES users(user_id) ON DELETE RESTRICT,
            CONSTRAINT fk_emergency_revoker FOREIGN KEY (revoked_by) REFERENCES users(user_id) ON DELETE RESTRICT
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='activity_log' AND column_name='metadata'), 'ALTER TABLE `activity_log` ADD COLUMN `metadata` JSON NULL AFTER `new_value`', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
INSERT INTO schema_migrations (migration_key,description) VALUES ('202609180003_emergency_access','Durable reason-bound Emergency Access sessions and audit correlation') ON DUPLICATE KEY UPDATE description=VALUES(description);

-- 202609180004_recovery_account: Sealed Recovery Account identity and offline lifecycle state
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='users' AND column_name='is_recovery_account'), 'ALTER TABLE `users` ADD COLUMN `is_recovery_account` BOOLEAN NOT NULL DEFAULT FALSE AFTER `must_change_password`', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
CREATE TABLE IF NOT EXISTS recovery_accounts (
            account_key VARCHAR(20) PRIMARY KEY,
            user_id INT NOT NULL UNIQUE,
            activation_secret_hash VARCHAR(255) NOT NULL,
            activated_at DATETIME NULL,
            sealed_at DATETIME NULL,
            credentials_rotated_at DATETIME NULL,
            last_used_at DATETIME NULL,
            CONSTRAINT fk_recovery_account_user
                FOREIGN KEY (user_id) REFERENCES users(user_id) ON DELETE RESTRICT
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
INSERT INTO schema_migrations (migration_key,description) VALUES ('202609180004_recovery_account','Sealed Recovery Account identity and offline lifecycle state') ON DUPLICATE KEY UPDATE description=VALUES(description);

-- 202609180005_attention_foundation: Shared live attention settings, active state, and notification keys
CREATE TABLE IF NOT EXISTS attention_settings (
            setting_scope ENUM('platform','store') NOT NULL,
            setting_key VARCHAR(100) NOT NULL,
            setting_value VARCHAR(100) NOT NULL,
            updated_by INT NULL,
            updated_at DATETIME NOT NULL,
            PRIMARY KEY (setting_scope, setting_key),
            CONSTRAINT fk_attention_setting_actor
                FOREIGN KEY (updated_by) REFERENCES users(user_id) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS attention_states (
            user_id INT NOT NULL,
            attention_key VARCHAR(120) NOT NULL,
            fingerprint CHAR(64) NOT NULL,
            is_active BOOLEAN NOT NULL DEFAULT TRUE,
            first_detected_at DATETIME NOT NULL,
            last_detected_at DATETIME NOT NULL,
            resolved_at DATETIME NULL,
            PRIMARY KEY (user_id, attention_key),
            INDEX idx_attention_states_active (user_id, is_active, last_detected_at),
            CONSTRAINT fk_attention_state_user
                FOREIGN KEY (user_id) REFERENCES users(user_id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='notifications' AND column_name='attention_key'), 'ALTER TABLE `notifications` ADD COLUMN `attention_key` VARCHAR(120) NULL AFTER `reference_type`', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='notifications' AND column_name='attention_severity'), 'ALTER TABLE `notifications` ADD COLUMN `attention_severity` VARCHAR(20) NULL AFTER `attention_key`', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='notifications' AND column_name='attention_count'), 'ALTER TABLE `notifications` ADD COLUMN `attention_count` INT NULL AFTER `attention_severity`', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='notifications' AND column_name='attention_destination'), 'ALTER TABLE `notifications` ADD COLUMN `attention_destination` VARCHAR(255) NULL AFTER `attention_count`', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name='notifications' AND index_name='idx_notifications_attention'), 'ALTER TABLE `notifications` ADD INDEX `idx_notifications_attention` (`user_id`, `attention_key`, `created_at`)', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
INSERT INTO schema_migrations (migration_key,description) VALUES ('202609180005_attention_foundation','Shared live attention settings, active state, and notification keys') ON DUPLICATE KEY UPDATE description=VALUES(description);

-- 202609230001_cashier_stock_issues: Link cashier stock-issue reports to shifts and stock movements (ticket #29)
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='inventory_adjustments' AND column_name='shift_id'), 'ALTER TABLE `inventory_adjustments` ADD COLUMN `shift_id` INT NULL AFTER `reported_by`', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='inventory_adjustments' AND column_name='review_notes'), 'ALTER TABLE `inventory_adjustments` ADD COLUMN `review_notes` TEXT NULL AFTER `reason`', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='stock_movements' AND column_name='adjustment_id'), 'ALTER TABLE `stock_movements` ADD COLUMN `adjustment_id` INT NULL AFTER `moved_by`', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name='inventory_adjustments' AND index_name='idx_inventory_adjustments_shift'), 'ALTER TABLE `inventory_adjustments` ADD INDEX `idx_inventory_adjustments_shift` (`shift_id`)', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name='inventory_adjustments' AND index_name='idx_inventory_adjustments_status'), 'ALTER TABLE `inventory_adjustments` ADD INDEX `idx_inventory_adjustments_status` (`status`)', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name='stock_movements' AND index_name='idx_stock_movements_adjustment'), 'ALTER TABLE `stock_movements` ADD INDEX `idx_stock_movements_adjustment` (`adjustment_id`)', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.key_column_usage WHERE constraint_schema=DATABASE() AND table_name='inventory_adjustments' AND column_name='shift_id' AND referenced_table_name='cashier_shifts' AND referenced_column_name='shift_id'), 'ALTER TABLE `inventory_adjustments` ADD CONSTRAINT `fk_inventory_adjustments_shift` FOREIGN KEY (`shift_id`) REFERENCES `cashier_shifts` (`shift_id`) ON DELETE SET NULL', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.key_column_usage WHERE constraint_schema=DATABASE() AND table_name='stock_movements' AND column_name='adjustment_id' AND referenced_table_name='inventory_adjustments' AND referenced_column_name='adjustment_id'), 'ALTER TABLE `stock_movements` ADD CONSTRAINT `fk_stock_movements_adjustment` FOREIGN KEY (`adjustment_id`) REFERENCES `inventory_adjustments` (`adjustment_id`) ON DELETE SET NULL', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
INSERT INTO schema_migrations (migration_key,description) VALUES ('202609230001_cashier_stock_issues','Link cashier stock-issue reports to shifts and stock movements (ticket #29)') ON DUPLICATE KEY UPDATE description=VALUES(description);

-- 202609230002_stock_issue_corrections: Stock-issue correction lifecycle: returned/cancelled states and append-only revision trail (ticket #30)
SET @rm_sql = IF(EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='inventory_adjustments' AND column_name='status' AND (column_type NOT LIKE '%''returned''%' OR column_type NOT LIKE '%''cancelled''%')), 'ALTER TABLE `inventory_adjustments`
                  MODIFY COLUMN `status` ENUM(''pending'',''approved'',''rejected'',''returned'',''cancelled'') NOT NULL DEFAULT ''pending''', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
CREATE TABLE IF NOT EXISTS `inventory_adjustment_revisions` (
                `revision_id` INT NOT NULL AUTO_INCREMENT,
                `adjustment_id` INT NOT NULL,
                `actor_id` INT NULL,
                `action` VARCHAR(50) NOT NULL,
                `old_status` VARCHAR(20) NULL,
                `new_status` VARCHAR(20) NULL,
                `old_values` TEXT NULL,
                `new_values` TEXT NULL,
                `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (`revision_id`),
                KEY `idx_adjustment_revisions_adjustment` (`adjustment_id`),
                CONSTRAINT `fk_adjustment_revisions_adjustment` FOREIGN KEY (`adjustment_id`)
                    REFERENCES `inventory_adjustments` (`adjustment_id`) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name='inventory_adjustment_revisions' AND index_name='idx_adjustment_revisions_adjustment'), 'ALTER TABLE `inventory_adjustment_revisions` ADD INDEX `idx_adjustment_revisions_adjustment` (`adjustment_id`)', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
INSERT INTO schema_migrations (migration_key,description) VALUES ('202609230002_stock_issue_corrections','Stock-issue correction lifecycle: returned/cancelled states and append-only revision trail (ticket #30)') ON DUPLICATE KEY UPDATE description=VALUES(description);

-- 202609240001_stock_issue_oversight_correction_link: Link correction inventory counts to approved stock-issue reports for oversight history (ticket #31)
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='inventory_counts' AND column_name='related_adjustment_id'), 'ALTER TABLE `inventory_counts` ADD COLUMN `related_adjustment_id` INT NULL AFTER `status`', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name='inventory_counts' AND index_name='idx_inventory_counts_related_adjustment'), 'ALTER TABLE `inventory_counts` ADD INDEX `idx_inventory_counts_related_adjustment` (`related_adjustment_id`)', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.key_column_usage WHERE constraint_schema=DATABASE() AND table_name='inventory_counts' AND column_name='related_adjustment_id' AND referenced_table_name='inventory_adjustments' AND referenced_column_name='adjustment_id'), 'ALTER TABLE `inventory_counts` ADD CONSTRAINT `fk_inventory_counts_related_adjustment` FOREIGN KEY (`related_adjustment_id`) REFERENCES `inventory_adjustments` (`adjustment_id`) ON DELETE SET NULL', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
INSERT INTO schema_migrations (migration_key,description) VALUES ('202609240001_stock_issue_oversight_correction_link','Link correction inventory counts to approved stock-issue reports for oversight history (ticket #31)') ON DUPLICATE KEY UPDATE description=VALUES(description);

-- 202609240002_dormancy_policy_settings: Seed Dormancy Policy disable-days and warn-days Platform Settings (ticket #60)
CREATE TABLE IF NOT EXISTS platform_settings (
            setting_key VARCHAR(100) PRIMARY KEY,
            setting_value TEXT NOT NULL,
            updated_by INT NULL,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            CONSTRAINT fk_platform_settings_updated_by
                FOREIGN KEY (updated_by) REFERENCES users(user_id) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
INSERT IGNORE INTO platform_settings (setting_key, setting_value) VALUES ('dormancy_disable_days', '45');
INSERT IGNORE INTO platform_settings (setting_key, setting_value) VALUES ('dormancy_warn_days', '30');
INSERT INTO schema_migrations (migration_key,description) VALUES ('202609240002_dormancy_policy_settings','Seed Dormancy Policy disable-days and warn-days Platform Settings (ticket #60)') ON DUPLICATE KEY UPDATE description=VALUES(description);

-- 202609240003_user_disabled_at: Record when a user account transitions to Disabled (ticket #61)
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='users' AND column_name='disabled_at'), 'ALTER TABLE `users` ADD COLUMN `disabled_at` DATETIME NULL AFTER `is_recovery_account`', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
INSERT INTO schema_migrations (migration_key,description) VALUES ('202609240003_user_disabled_at','Record when a user account transitions to Disabled (ticket #61)') ON DUPLICATE KEY UPDATE description=VALUES(description);

-- 202609250001_user_multi_roles: Allow users to hold multiple role templates
CREATE TABLE IF NOT EXISTS user_roles (
                    user_id INT NOT NULL,
                    role_id INT NOT NULL,
                    is_primary TINYINT(1) NOT NULL DEFAULT 0,
                    assigned_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    PRIMARY KEY (user_id, role_id),
                    KEY idx_user_roles_role (role_id),
                    CONSTRAINT fk_user_roles_user FOREIGN KEY (user_id) REFERENCES users(user_id) ON DELETE CASCADE,
                    CONSTRAINT fk_user_roles_role FOREIGN KEY (role_id) REFERENCES roles(role_id) ON DELETE CASCADE
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
INSERT IGNORE INTO user_roles (user_id, role_id, is_primary)
             SELECT user_id, role_id, 1 FROM users WHERE role_id IS NOT NULL;
INSERT INTO schema_migrations (migration_key,description) VALUES ('202609250001_user_multi_roles','Allow users to hold multiple role templates') ON DUPLICATE KEY UPDATE description=VALUES(description);

-- 202609260001_shared_database_backups: Shared encrypted Database Backup coordination for Administrator and Super Administrator
CREATE TABLE IF NOT EXISTS store_write_gate (
                    gate_key VARCHAR(64) NOT NULL PRIMARY KEY,
                    paused_at DATETIME NULL,
                    paused_by INT NULL
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
INSERT IGNORE INTO store_write_gate (gate_key) VALUES ('store_writes');
CREATE TABLE IF NOT EXISTS backup_operations (
                    operation_key VARCHAR(64) NOT NULL PRIMARY KEY,
                    active_slot TINYINT NULL DEFAULT 1,
                    state ENUM('capturing','completed','failed','abandoned') NOT NULL DEFAULT 'capturing',
                    requested_by INT NULL,
                    requested_by_role VARCHAR(32) NULL,
                    artifact_token VARCHAR(64) NULL,
                    artifact_path VARCHAR(255) NULL,
                    filename VARCHAR(255) NULL,
                    file_size BIGINT NULL,
                    envelope_version VARCHAR(16) NULL,
                    cipher VARCHAR(64) NULL,
                    snapshot_at DATETIME NULL,
                    started_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    heartbeat_at DATETIME NULL,
                    finished_at DATETIME NULL,
                    detail TEXT NULL,
                    UNIQUE KEY uq_backup_operations_active (active_slot),
                    KEY idx_backup_operations_started (started_at)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS backup_history (
                    backup_id BIGINT AUTO_INCREMENT PRIMARY KEY,
                    filename VARCHAR(255) NOT NULL,
                    backup_type ENUM('manual','scheduled','restore') NOT NULL DEFAULT 'manual',
                    file_size BIGINT NULL,
                    status ENUM('completed','failed') NOT NULL DEFAULT 'completed',
                    performed_by INT NULL,
                    notes TEXT NULL,
                    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                    FOREIGN KEY (performed_by) REFERENCES users(user_id) ON DELETE SET NULL
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='backup_history' AND column_name='snapshot_at'), 'ALTER TABLE `backup_history` ADD COLUMN `snapshot_at` DATETIME NULL', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='backup_history' AND column_name='envelope_version'), 'ALTER TABLE `backup_history` ADD COLUMN `envelope_version` VARCHAR(16) NULL', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='backup_history' AND column_name='cipher'), 'ALTER TABLE `backup_history` ADD COLUMN `cipher` VARCHAR(64) NULL', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='backup_history' AND column_name='requested_by_role'), 'ALTER TABLE `backup_history` ADD COLUMN `requested_by_role` VARCHAR(32) NULL', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='backup_history' AND column_name='key_fingerprint'), 'ALTER TABLE `backup_history` ADD COLUMN `key_fingerprint` CHAR(64) NULL', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='backup_history' AND column_name='artifact_path'), 'ALTER TABLE `backup_history` ADD COLUMN `artifact_path` VARCHAR(512) NULL', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='backup_history' AND column_name='trigger_source'), 'ALTER TABLE `backup_history` ADD COLUMN `trigger_source` VARCHAR(16) NULL', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='backup_history' AND column_name='verified_at'), 'ALTER TABLE `backup_history` ADD COLUMN `verified_at` DATETIME NULL', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='backup_history' AND column_name='removed_at'), 'ALTER TABLE `backup_history` ADD COLUMN `removed_at` DATETIME NULL', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name='backup_history' AND index_name='idx_backup_history_type_created'), 'ALTER TABLE `backup_history` ADD INDEX `idx_backup_history_type_created` (`backup_type`, `created_at`)', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
ALTER TABLE `backup_history` MODIFY COLUMN `status` ENUM('completed','failed','skipped') NOT NULL DEFAULT 'completed';
CREATE TABLE IF NOT EXISTS user_backup_key_acknowledgements (
                    user_id INT NOT NULL,
                    key_fingerprint CHAR(64) NOT NULL,
                    acknowledged_at DATETIME NOT NULL,
                    PRIMARY KEY (user_id, key_fingerprint),
                    KEY idx_backup_key_ack_fingerprint (key_fingerprint),
                    CONSTRAINT fk_backup_key_ack_user FOREIGN KEY (user_id) REFERENCES users(user_id) ON DELETE CASCADE
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS restore_preserved_activity LIKE activity_log;
INSERT INTO schema_migrations (migration_key,description) VALUES ('202609260001_shared_database_backups','Shared encrypted Database Backup coordination for Administrator and Super Administrator') ON DUPLICATE KEY UPDATE description=VALUES(description);

-- 202609290001_store_registers: Named physical Registers maintained by Administrators
CREATE TABLE IF NOT EXISTS registers (
                register_id INT NOT NULL AUTO_INCREMENT,
                name VARCHAR(100) NOT NULL,
                status ENUM('active','disabled') NOT NULL DEFAULT 'active',
                paper_width_mm ENUM('80','58') NOT NULL DEFAULT '80',
                disabled_at DATETIME NULL,
                created_by INT NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (register_id),
                UNIQUE KEY register_name (name),
                KEY idx_registers_status (status),
                KEY fk_registers_created_by (created_by),
                CONSTRAINT fk_registers_created_by
                    FOREIGN KEY (created_by) REFERENCES users(user_id) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
INSERT INTO schema_migrations (migration_key,description) VALUES ('202609290001_store_registers','Named physical Registers maintained by Administrators') ON DUPLICATE KEY UPDATE description=VALUES(description);

-- 202609290002_cashier_shift_registers: Bind each open Cashier Shift to an exclusively owned Register (ticket #88)
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='cashier_shifts' AND column_name='register_id'), 'ALTER TABLE `cashier_shifts` ADD COLUMN `register_id` INT NULL AFTER `cashier_id`', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name='cashier_shifts' AND index_name='idx_cashier_shifts_register'), 'ALTER TABLE `cashier_shifts` ADD INDEX `idx_cashier_shifts_register` (`register_id`)', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='cashier_shifts' AND column_name='open_cashier_id'), 'ALTER TABLE `cashier_shifts` ADD COLUMN `open_cashier_id` INT GENERATED ALWAYS AS (IF(status = ''open'', cashier_id, NULL)) STORED', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='cashier_shifts' AND column_name='open_register_id'), 'ALTER TABLE `cashier_shifts` ADD COLUMN `open_register_id` INT GENERATED ALWAYS AS (IF(status = ''open'', register_id, NULL)) STORED', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name='cashier_shifts' AND index_name='uq_cashier_shifts_open_cashier'), 'ALTER TABLE `cashier_shifts` ADD UNIQUE KEY `uq_cashier_shifts_open_cashier` (`open_cashier_id`)', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name='cashier_shifts' AND index_name='uq_cashier_shifts_open_register'), 'ALTER TABLE `cashier_shifts` ADD UNIQUE KEY `uq_cashier_shifts_open_register` (`open_register_id`)', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.key_column_usage WHERE constraint_schema=DATABASE() AND table_name='cashier_shifts' AND column_name='register_id' AND referenced_table_name='registers' AND referenced_column_name='register_id'), 'ALTER TABLE `cashier_shifts` ADD CONSTRAINT `fk_cashier_shifts_register` FOREIGN KEY (`register_id`) REFERENCES `registers` (`register_id`) ON DELETE RESTRICT', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
INSERT INTO schema_migrations (migration_key,description) VALUES ('202609290002_cashier_shift_registers','Bind each open Cashier Shift to an exclusively owned Register (ticket #88)') ON DUPLICATE KEY UPDATE description=VALUES(description);

-- 202609290003_sale_shift_attribution: Attribute each new sale to the Cashier and Cashier Shift that authorized it (ticket #89)
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='sales' AND column_name='shift_id'), 'ALTER TABLE `sales` ADD COLUMN `shift_id` INT NULL AFTER `cashier_id`', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name='sales' AND index_name='idx_sales_shift'), 'ALTER TABLE `sales` ADD INDEX `idx_sales_shift` (`shift_id`)', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.key_column_usage WHERE constraint_schema=DATABASE() AND table_name='sales' AND column_name='shift_id' AND referenced_table_name='cashier_shifts' AND referenced_column_name='shift_id'), 'ALTER TABLE `sales` ADD CONSTRAINT `fk_sales_shift` FOREIGN KEY (`shift_id`) REFERENCES `cashier_shifts` (`shift_id`) ON DELETE RESTRICT', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
INSERT INTO schema_migrations (migration_key,description) VALUES ('202609290003_sale_shift_attribution','Attribute each new sale to the Cashier and Cashier Shift that authorized it (ticket #89)') ON DUPLICATE KEY UPDATE description=VALUES(description);

-- 202609290004_cashier_shift_register_lock: Let a Cashier lock an open Cashier Shift and resume it with their own password (ticket #90)
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='cashier_shifts' AND column_name='locked_at'), 'ALTER TABLE `cashier_shifts` ADD COLUMN `locked_at` TIMESTAMP NULL DEFAULT NULL AFTER `reviewed_at`', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
INSERT INTO schema_migrations (migration_key,description) VALUES ('202609290004_cashier_shift_register_lock','Let a Cashier lock an open Cashier Shift and resume it with their own password (ticket #90)') ON DUPLICATE KEY UPDATE description=VALUES(description);

-- 202609290005_held_sale_shift_ownership: Keep held sales inside the Cashier Shift that authorized them (ticket #91)
ALTER TABLE `held_sales` MODIFY COLUMN `status` enum('held','resumed','cancelled','discarded','completed','expired') NOT NULL DEFAULT 'held';
UPDATE `held_sales` SET `status` = 'discarded' WHERE `status` = 'cancelled';
ALTER TABLE `held_sales` MODIFY COLUMN `status` enum('held','resumed','discarded','completed','expired') NOT NULL DEFAULT 'held';
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='held_sales' AND column_name='discard_reason'), 'ALTER TABLE `held_sales` ADD COLUMN `discard_reason` VARCHAR(50) NULL AFTER `resolved_at`', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='held_sales' AND column_name='discard_note'), 'ALTER TABLE `held_sales` ADD COLUMN `discard_note` VARCHAR(255) NULL AFTER `discard_reason`', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='held_sales' AND column_name='discarded_by'), 'ALTER TABLE `held_sales` ADD COLUMN `discarded_by` INT NULL AFTER `discard_note`', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='held_sales' AND column_name='sale_id'), 'ALTER TABLE `held_sales` ADD COLUMN `sale_id` INT NULL AFTER `resolved_at`', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.key_column_usage WHERE constraint_schema=DATABASE() AND table_name='held_sales' AND column_name='sale_id' AND referenced_table_name='sales' AND referenced_column_name='sale_id'), 'ALTER TABLE `held_sales` ADD CONSTRAINT `fk_held_sales_sale` FOREIGN KEY (`sale_id`) REFERENCES `sales` (`sale_id`) ON DELETE SET NULL', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.key_column_usage WHERE constraint_schema=DATABASE() AND table_name='held_sales' AND column_name='discarded_by' AND referenced_table_name='users' AND referenced_column_name='user_id'), 'ALTER TABLE `held_sales` ADD CONSTRAINT `fk_held_sales_discarded_by` FOREIGN KEY (`discarded_by`) REFERENCES `users` (`user_id`) ON DELETE SET NULL', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
SET @rm_fk = (SELECT rc.CONSTRAINT_NAME FROM information_schema.referential_constraints rc JOIN information_schema.key_column_usage k ON k.constraint_schema=rc.constraint_schema AND k.table_name=rc.table_name AND k.constraint_name=rc.constraint_name WHERE rc.constraint_schema=DATABASE() AND rc.table_name='held_sales' AND k.column_name='shift_id' AND rc.delete_rule='SET NULL' LIMIT 1);
SET @rm_sql = IF(@rm_fk IS NULL, 'DO 0', CONCAT('ALTER TABLE `held_sales` DROP FOREIGN KEY `', REPLACE(@rm_fk, '`', '``'), '`'));
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.key_column_usage WHERE constraint_schema=DATABASE() AND table_name='held_sales' AND column_name='shift_id' AND referenced_table_name='cashier_shifts' AND referenced_column_name='shift_id'), 'ALTER TABLE `held_sales` ADD CONSTRAINT `fk_held_sales_shift` FOREIGN KEY (`shift_id`) REFERENCES `cashier_shifts` (`shift_id`) ON DELETE RESTRICT', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name='held_sales' AND index_name='idx_held_sales_shift_status'), 'ALTER TABLE `held_sales` ADD INDEX `idx_held_sales_shift_status` (`shift_id`, `status`)', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(EXISTS (SELECT 1 FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name='held_sales' AND index_name='shift_id'), 'ALTER TABLE held_sales DROP INDEX `shift_id`', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
INSERT INTO schema_migrations (migration_key,description) VALUES ('202609290005_held_sale_shift_ownership','Keep held sales inside the Cashier Shift that authorized them (ticket #91)') ON DUPLICATE KEY UPDATE description=VALUES(description);

-- 202609290006_append_only_cash_refunds: Record append-only Cash Refunds against completed sales (ticket #92)
CREATE TABLE IF NOT EXISTS cash_refunds (
                refund_id INT NOT NULL AUTO_INCREMENT,
                sale_id INT NOT NULL,
                shift_id INT NOT NULL,
                cashier_id INT NOT NULL,
                refund_amount DECIMAL(12,2) NOT NULL DEFAULT 0.00,
                payment_method ENUM('cash','card','ewallet') NOT NULL DEFAULT 'cash',
                reason VARCHAR(50) NOT NULL,
                note VARCHAR(255) NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (refund_id),
                KEY idx_cash_refunds_sale (sale_id),
                KEY idx_cash_refunds_shift (shift_id),
                KEY idx_cash_refunds_cashier (cashier_id),
                CONSTRAINT fk_cash_refunds_sale
                    FOREIGN KEY (sale_id) REFERENCES sales(sale_id) ON DELETE RESTRICT,
                CONSTRAINT fk_cash_refunds_shift
                    FOREIGN KEY (shift_id) REFERENCES cashier_shifts(shift_id) ON DELETE RESTRICT,
                CONSTRAINT fk_cash_refunds_cashier
                    FOREIGN KEY (cashier_id) REFERENCES users(user_id) ON DELETE RESTRICT
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS cash_refund_items (
                refund_item_id INT NOT NULL AUTO_INCREMENT,
                refund_id INT NOT NULL,
                sale_item_id INT NOT NULL,
                product_id INT NOT NULL,
                quantity INT NOT NULL,
                unit_price DECIMAL(10,2) NOT NULL,
                subtotal DECIMAL(10,2) NOT NULL DEFAULT 0.00,
                disposition ENUM('restockable','damaged') NOT NULL DEFAULT 'restockable',
                PRIMARY KEY (refund_item_id),
                UNIQUE KEY uq_cash_refund_items_refund_line (refund_id, sale_item_id),
                KEY idx_cash_refund_items_sale_item (sale_item_id),
                KEY idx_cash_refund_items_product (product_id),
                CONSTRAINT fk_cash_refund_items_refund
                    FOREIGN KEY (refund_id) REFERENCES cash_refunds(refund_id) ON DELETE RESTRICT,
                CONSTRAINT fk_cash_refund_items_sale_item
                    FOREIGN KEY (sale_item_id) REFERENCES sale_items(sale_item_id) ON DELETE RESTRICT,
                CONSTRAINT fk_cash_refund_items_product
                    FOREIGN KEY (product_id) REFERENCES products(product_id) ON DELETE RESTRICT
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name='cash_refunds' AND index_name='idx_cash_refunds_sale'), 'ALTER TABLE `cash_refunds` ADD INDEX `idx_cash_refunds_sale` (`sale_id`)', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name='cash_refunds' AND index_name='idx_cash_refunds_shift'), 'ALTER TABLE `cash_refunds` ADD INDEX `idx_cash_refunds_shift` (`shift_id`)', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name='cash_refunds' AND index_name='idx_cash_refunds_cashier'), 'ALTER TABLE `cash_refunds` ADD INDEX `idx_cash_refunds_cashier` (`cashier_id`)', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name='cash_refund_items' AND index_name='idx_cash_refund_items_sale_item'), 'ALTER TABLE `cash_refund_items` ADD INDEX `idx_cash_refund_items_sale_item` (`sale_item_id`)', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name='cash_refund_items' AND index_name='idx_cash_refund_items_product'), 'ALTER TABLE `cash_refund_items` ADD INDEX `idx_cash_refund_items_product` (`product_id`)', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name='cash_refund_items' AND index_name='uq_cash_refund_items_refund_line'), 'ALTER TABLE `cash_refund_items` ADD UNIQUE KEY `uq_cash_refund_items_refund_line` (`refund_id`, `sale_item_id`)', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.key_column_usage WHERE constraint_schema=DATABASE() AND table_name='cash_refunds' AND column_name='sale_id' AND referenced_table_name='sales' AND referenced_column_name='sale_id'), 'ALTER TABLE `cash_refunds` ADD CONSTRAINT `fk_cash_refunds_sale` FOREIGN KEY (`sale_id`) REFERENCES `sales` (`sale_id`) ON DELETE RESTRICT', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.key_column_usage WHERE constraint_schema=DATABASE() AND table_name='cash_refunds' AND column_name='shift_id' AND referenced_table_name='cashier_shifts' AND referenced_column_name='shift_id'), 'ALTER TABLE `cash_refunds` ADD CONSTRAINT `fk_cash_refunds_shift` FOREIGN KEY (`shift_id`) REFERENCES `cashier_shifts` (`shift_id`) ON DELETE RESTRICT', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.key_column_usage WHERE constraint_schema=DATABASE() AND table_name='cash_refunds' AND column_name='cashier_id' AND referenced_table_name='users' AND referenced_column_name='user_id'), 'ALTER TABLE `cash_refunds` ADD CONSTRAINT `fk_cash_refunds_cashier` FOREIGN KEY (`cashier_id`) REFERENCES `users` (`user_id`) ON DELETE RESTRICT', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.key_column_usage WHERE constraint_schema=DATABASE() AND table_name='cash_refund_items' AND column_name='refund_id' AND referenced_table_name='cash_refunds' AND referenced_column_name='refund_id'), 'ALTER TABLE `cash_refund_items` ADD CONSTRAINT `fk_cash_refund_items_refund` FOREIGN KEY (`refund_id`) REFERENCES `cash_refunds` (`refund_id`) ON DELETE RESTRICT', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.key_column_usage WHERE constraint_schema=DATABASE() AND table_name='cash_refund_items' AND column_name='sale_item_id' AND referenced_table_name='sale_items' AND referenced_column_name='sale_item_id'), 'ALTER TABLE `cash_refund_items` ADD CONSTRAINT `fk_cash_refund_items_sale_item` FOREIGN KEY (`sale_item_id`) REFERENCES `sale_items` (`sale_item_id`) ON DELETE RESTRICT', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.key_column_usage WHERE constraint_schema=DATABASE() AND table_name='cash_refund_items' AND column_name='product_id' AND referenced_table_name='products' AND referenced_column_name='product_id'), 'ALTER TABLE `cash_refund_items` ADD CONSTRAINT `fk_cash_refund_items_product` FOREIGN KEY (`product_id`) REFERENCES `products` (`product_id`) ON DELETE RESTRICT', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
INSERT INTO schema_migrations (migration_key,description) VALUES ('202609290006_append_only_cash_refunds','Record append-only Cash Refunds against completed sales (ticket #92)') ON DUPLICATE KEY UPDATE description=VALUES(description);

-- 202609300001_accountable_drawer_movements: Record accountable Cashier drawer movements (ticket #94)
ALTER TABLE cash_drawer_movements MODIFY COLUMN movement_type
            ENUM('pay_in','pay_out','cash_in','cash_out','safe_drop') NOT NULL;
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='cash_drawer_movements' AND column_name='note'), 'ALTER TABLE `cash_drawer_movements` ADD COLUMN `note` VARCHAR(255) NULL AFTER `reason`', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='cash_drawer_movements' AND column_name='cashier_id'), 'ALTER TABLE `cash_drawer_movements` ADD COLUMN `cashier_id` INT NULL AFTER `note`', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
UPDATE cash_drawer_movements cdm
            JOIN cashier_shifts cs ON cs.shift_id = cdm.shift_id
            SET cdm.cashier_id = cs.cashier_id WHERE cdm.cashier_id IS NULL;
ALTER TABLE cash_drawer_movements MODIFY COLUMN cashier_id INT NOT NULL;
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name='cash_drawer_movements' AND index_name='idx_drawer_movements_cashier'), 'ALTER TABLE `cash_drawer_movements` ADD INDEX `idx_drawer_movements_cashier` (`cashier_id`)', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.key_column_usage WHERE constraint_schema=DATABASE() AND table_name='cash_drawer_movements' AND column_name='cashier_id' AND referenced_table_name='users' AND referenced_column_name='user_id'), 'ALTER TABLE `cash_drawer_movements` ADD CONSTRAINT `fk_drawer_cashier` FOREIGN KEY (`cashier_id`) REFERENCES `users` (`user_id`) ON DELETE RESTRICT', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
INSERT INTO schema_migrations (migration_key,description) VALUES ('202609300001_accountable_drawer_movements','Record accountable Cashier drawer movements (ticket #94)') ON DUPLICATE KEY UPDATE description=VALUES(description);

-- 202609300001_sale_receipt_details: Preserve customer-facing Sale Receipt details at checkout
CREATE TABLE IF NOT EXISTS sale_receipt_details (
            sale_id INT NOT NULL PRIMARY KEY,
            details_json LONGTEXT NOT NULL,
            CONSTRAINT fk_sale_receipt_details_sale FOREIGN KEY (sale_id)
                REFERENCES sales (sale_id) ON DELETE RESTRICT
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
INSERT INTO schema_migrations (migration_key,description) VALUES ('202609300001_sale_receipt_details','Preserve customer-facing Sale Receipt details at checkout') ON DUPLICATE KEY UPDATE description=VALUES(description);

-- 202609300002_cashier_shift_reconciliation: Preserve Cashier Shift reconciliation and review status (ticket #95)
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='cashier_shifts' AND column_name='variance_threshold'), 'ALTER TABLE `cashier_shifts` ADD COLUMN `variance_threshold` DECIMAL(12,2) NULL AFTER `cash_variance`', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='cashier_shifts' AND column_name='variance_review_required'), 'ALTER TABLE `cashier_shifts` ADD COLUMN `variance_review_required` TINYINT(1) NOT NULL DEFAULT 0 AFTER `variance_threshold`', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='cashier_shifts' AND column_name='payment_totals'), 'ALTER TABLE `cashier_shifts` ADD COLUMN `payment_totals` TEXT NULL AFTER `variance_review_required`', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name='cashier_shifts' AND index_name='idx_cashier_shifts_variance_review'), 'ALTER TABLE `cashier_shifts` ADD INDEX `idx_cashier_shifts_variance_review` (`variance_review_required`, `status`, `closed_at`)', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
INSERT INTO schema_migrations (migration_key,description) VALUES ('202609300002_cashier_shift_reconciliation','Preserve Cashier Shift reconciliation and review status (ticket #95)') ON DUPLICATE KEY UPDATE description=VALUES(description);

-- 202609300003_administrator_shift_intervention: Preserve the closing actor and intervention reason for Cashier Shifts (ticket #96)
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='cashier_shifts' AND column_name='closed_by'), 'ALTER TABLE `cashier_shifts` ADD COLUMN `closed_by` INT NULL AFTER `closing_notes`', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='cashier_shifts' AND column_name='intervention_reason'), 'ALTER TABLE `cashier_shifts` ADD COLUMN `intervention_reason` TEXT NULL AFTER `closed_by`', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name='cashier_shifts' AND index_name='idx_cashier_shifts_closed_by'), 'ALTER TABLE `cashier_shifts` ADD INDEX `idx_cashier_shifts_closed_by` (`closed_by`)', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.key_column_usage WHERE constraint_schema=DATABASE() AND table_name='cashier_shifts' AND column_name='closed_by' AND referenced_table_name='users' AND referenced_column_name='user_id'), 'ALTER TABLE `cashier_shifts` ADD CONSTRAINT `fk_cashier_shifts_closed_by` FOREIGN KEY (`closed_by`) REFERENCES `users` (`user_id`) ON DELETE RESTRICT', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
INSERT INTO schema_migrations (migration_key,description) VALUES ('202609300003_administrator_shift_intervention','Preserve the closing actor and intervention reason for Cashier Shifts (ticket #96)') ON DUPLICATE KEY UPDATE description=VALUES(description);

-- 202609300003_refund_receipt_details: Preserve customer-facing Refund Receipt details atomically
CREATE TABLE IF NOT EXISTS refund_receipt_details (
            refund_id INT NOT NULL PRIMARY KEY,
            details_json LONGTEXT NOT NULL,
            CONSTRAINT fk_refund_receipt_details_refund FOREIGN KEY (refund_id)
                REFERENCES cash_refunds (refund_id) ON DELETE RESTRICT
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
INSERT INTO schema_migrations (migration_key,description) VALUES ('202609300003_refund_receipt_details','Preserve customer-facing Refund Receipt details atomically') ON DUPLICATE KEY UPDATE description=VALUES(description);

-- 202609300004_legacy_register_columns: Upgrade existing Register columns to the current Cashier schema
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='registers' AND column_name='name'), 'ALTER TABLE registers ADD COLUMN name VARCHAR(100) NULL', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='registers' AND column_name='register_name'), 'UPDATE registers SET name=register_name WHERE name IS NULL', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
ALTER TABLE registers MODIFY COLUMN name VARCHAR(100) NOT NULL;
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='registers' AND column_name='status'), 'ALTER TABLE registers ADD COLUMN status ENUM(''active'',''disabled'') NULL', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='registers' AND column_name='is_enabled'), 'UPDATE registers SET status=IF(is_enabled=1,''active'',''disabled'') WHERE status IS NULL', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
ALTER TABLE registers MODIFY COLUMN status ENUM('active','disabled') NOT NULL DEFAULT 'active';
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='registers' AND column_name='disabled_at'), 'ALTER TABLE `registers` ADD COLUMN `disabled_at` DATETIME NULL', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='registers' AND column_name='register_code'), 'ALTER TABLE registers MODIFY COLUMN register_code VARCHAR(30) NULL', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='registers' AND column_name='register_name'), 'ALTER TABLE registers MODIFY COLUMN register_name VARCHAR(100) NULL', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name='registers' AND index_name='register_name') AND NOT EXISTS (SELECT 1 FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name='registers' AND index_name='register_name_current'), 'ALTER TABLE registers ADD UNIQUE KEY register_name_current (`name`)', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name='registers' AND index_name='idx_registers_status'), 'ALTER TABLE `registers` ADD INDEX `idx_registers_status` (`status`)', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
INSERT INTO schema_migrations (migration_key,description) VALUES ('202609300004_legacy_register_columns','Upgrade existing Register columns to the current Cashier schema') ON DUPLICATE KEY UPDATE description=VALUES(description);

-- 202609300005_register_paper_width: Configure thermal receipt paper width per Register
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='registers' AND column_name='paper_width_mm'), 'ALTER TABLE `registers` ADD COLUMN `paper_width_mm` ENUM(''80'',''58'') NOT NULL DEFAULT ''80''', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
INSERT INTO schema_migrations (migration_key,description) VALUES ('202609300005_register_paper_width','Configure thermal receipt paper width per Register') ON DUPLICATE KEY UPDATE description=VALUES(description);

-- 202610010001_checkout_attempts: Persist Cashier checkout identities with committed sale outcomes
CREATE TABLE IF NOT EXISTS checkout_attempts (
            cashier_id INT NOT NULL,
            attempt_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            request_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            sale_id INT NOT NULL,
            result_json LONGTEXT NOT NULL,
            PRIMARY KEY (cashier_id, attempt_id),
            UNIQUE KEY uq_checkout_attempt_sale (sale_id),
            CONSTRAINT fk_checkout_attempt_cashier FOREIGN KEY (cashier_id) REFERENCES users (user_id) ON DELETE RESTRICT,
            CONSTRAINT fk_checkout_attempt_sale FOREIGN KEY (sale_id) REFERENCES sales (sale_id) ON DELETE RESTRICT
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
INSERT INTO schema_migrations (migration_key,description) VALUES ('202610010001_checkout_attempts','Persist Cashier checkout identities with committed sale outcomes') ON DUPLICATE KEY UPDATE description=VALUES(description);

-- 202610010003_safe_refund_exceptions: Preserve external settlement and specific Cash Refund exception attribution (#113)
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='cash_refunds' AND column_name='original_cashier_id'), 'ALTER TABLE `cash_refunds` ADD COLUMN `original_cashier_id` INT NULL', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='cash_refunds' AND column_name='approved_by'), 'ALTER TABLE `cash_refunds` ADD COLUMN `approved_by` INT NULL', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='cash_refunds' AND column_name='exception_reason'), 'ALTER TABLE `cash_refunds` ADD COLUMN `exception_reason` VARCHAR(255) NULL', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='cash_refunds' AND column_name='payment_reference'), 'ALTER TABLE `cash_refunds` ADD COLUMN `payment_reference` VARCHAR(100) NULL', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.key_column_usage WHERE constraint_schema=DATABASE() AND table_name='cash_refunds' AND column_name='original_cashier_id' AND referenced_table_name='users' AND referenced_column_name='user_id'), 'ALTER TABLE `cash_refunds` ADD CONSTRAINT `fk_cash_refunds_original_cashier_id` FOREIGN KEY (`original_cashier_id`) REFERENCES `users` (`user_id`) ON DELETE RESTRICT', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.key_column_usage WHERE constraint_schema=DATABASE() AND table_name='cash_refunds' AND column_name='approved_by' AND referenced_table_name='users' AND referenced_column_name='user_id'), 'ALTER TABLE `cash_refunds` ADD CONSTRAINT `fk_cash_refunds_approved_by` FOREIGN KEY (`approved_by`) REFERENCES `users` (`user_id`) ON DELETE RESTRICT', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
CREATE TABLE IF NOT EXISTS cash_refund_exception_access (
                access_id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
                token_hash CHAR(64) NOT NULL,
                sale_id INT NOT NULL, cashier_id INT NOT NULL, shift_id INT NOT NULL,
                approved_by INT NOT NULL, exception_reason VARCHAR(255) NOT NULL,
                expires_at BIGINT NOT NULL, used_refund_id INT NULL,
                UNIQUE KEY uq_refund_exception_token (token_hash),
                FOREIGN KEY (sale_id) REFERENCES sales(sale_id) ON DELETE RESTRICT,
                FOREIGN KEY (cashier_id) REFERENCES users(user_id) ON DELETE RESTRICT,
                FOREIGN KEY (shift_id) REFERENCES cashier_shifts(shift_id) ON DELETE RESTRICT,
                FOREIGN KEY (approved_by) REFERENCES users(user_id) ON DELETE RESTRICT,
                FOREIGN KEY (used_refund_id) REFERENCES cash_refunds(refund_id) ON DELETE RESTRICT
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
INSERT INTO schema_migrations (migration_key,description) VALUES ('202610010003_safe_refund_exceptions','Preserve external settlement and specific Cash Refund exception attribution (#113)') ON DUPLICATE KEY UPDATE description=VALUES(description);

-- 202610040001_user_theme: Personal display theme for every Staff account
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='users' AND column_name='theme_preference'), 'ALTER TABLE `users` ADD COLUMN `theme_preference` ENUM(''light'',''dark'',''system'') NOT NULL DEFAULT ''system''', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
INSERT INTO schema_migrations (migration_key,description) VALUES ('202610040001_user_theme','Personal display theme for every Staff account') ON DUPLICATE KEY UPDATE description=VALUES(description);

-- Runtime SQL dependencies: includes/pairing.php, includes/functions.php, demandForcasting/train_model.py.
CREATE TABLE IF NOT EXISTS `barcode_pairings` (
  `pairing_id` int(11) NOT NULL AUTO_INCREMENT,
  `code` varchar(12) NOT NULL,
  `created_by` int(11) NOT NULL,
  `status` enum('pending','connected','expired') NOT NULL DEFAULT 'pending',
  `device_label` varchar(120) DEFAULT NULL,
  `expires_at` datetime NOT NULL,
  `connected_at` datetime DEFAULT NULL,
  `last_seen_at` datetime DEFAULT NULL,
  `access_token_hash` varchar(255) DEFAULT NULL,
  `joined_ip` varchar(45) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`pairing_id`),
  UNIQUE KEY `code` (`code`),
  KEY `idx_barcode_pairings_expires_at` (`expires_at`),
  KEY `created_by` (`created_by`),
  CONSTRAINT `barcode_pairings_ibfk_1` FOREIGN KEY (`created_by`) REFERENCES `users` (`user_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS `barcode_scans` (
  `scan_id` int(11) NOT NULL AUTO_INCREMENT,
  `pairing_id` int(11) NOT NULL,
  `barcode` varchar(255) NOT NULL,
  `payload` text DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`scan_id`),
  KEY `idx_barcode_scans_pairing_scan` (`pairing_id`,`scan_id`),
  CONSTRAINT `barcode_scans_ibfk_1` FOREIGN KEY (`pairing_id`) REFERENCES `barcode_pairings` (`pairing_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS `email_delivery_log` (
  `email_log_id` bigint(20) NOT NULL AUTO_INCREMENT,
  `recipient` varchar(190) NOT NULL,
  `subject` varchar(255) NOT NULL,
  `status` enum('sent','failed','queued') NOT NULL,
  `provider` varchar(50) DEFAULT NULL,
  `error_message` text DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`email_log_id`),
  KEY `idx_email_delivery_log_created_at` (`created_at`),
  KEY `idx_email_delivery_log_status` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS `store_settings` (
  `setting_key` varchar(100) NOT NULL,
  `setting_value` text NOT NULL,
  `updated_by` int(11) DEFAULT NULL,
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`setting_key`),
  KEY `updated_by` (`updated_by`),
  CONSTRAINT `store_settings_ibfk_1` FOREIGN KEY (`updated_by`) REFERENCES `users` (`user_id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS `ml_settings` (
  `setting_key` varchar(100) NOT NULL,
  `setting_value` text NOT NULL,
  `updated_by` int(11) DEFAULT NULL,
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`setting_key`),
  KEY `updated_by` (`updated_by`),
  CONSTRAINT `ml_settings_ibfk_1` FOREIGN KEY (`updated_by`) REFERENCES `users` (`user_id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS `model_training_runs` (
  `training_run_id` int(11) NOT NULL AUTO_INCREMENT,
  `model_name` varchar(100) NOT NULL,
  `model_version` varchar(30) NOT NULL,
  `trigger_type` enum('manual','scheduled','automatic','cli') NOT NULL DEFAULT 'cli',
  `status` enum('running','completed','failed','skipped') NOT NULL DEFAULT 'running',
  `started_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `completed_at` timestamp NULL DEFAULT NULL,
  `duration_seconds` decimal(10,2) DEFAULT NULL,
  `sales_records_used` int(11) DEFAULT 0,
  `eligible_products` int(11) DEFAULT 0,
  `metrics_json` longtext DEFAULT NULL,
  `error_message` text DEFAULT NULL,
  PRIMARY KEY (`training_run_id`),
  KEY `idx_model_training_runs_started_at` (`started_at`),
  KEY `idx_model_training_runs_status` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS `forecast_evaluations` (
  `evaluation_id` int(11) NOT NULL AUTO_INCREMENT,
  `training_run_id` int(11) DEFAULT NULL,
  `product_id` int(11) NOT NULL,
  `mae` decimal(14,4) DEFAULT NULL,
  `rmse` decimal(14,4) DEFAULT NULL,
  `wape` decimal(10,4) DEFAULT NULL,
  `smape` decimal(10,4) DEFAULT NULL,
  `generated_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`evaluation_id`),
  KEY `idx_forecast_evaluations_product` (`product_id`,`generated_at`),
  KEY `training_run_id` (`training_run_id`),
  CONSTRAINT `forecast_evaluations_ibfk_1` FOREIGN KEY (`training_run_id`) REFERENCES `model_training_runs` (`training_run_id`) ON DELETE SET NULL,
  CONSTRAINT `forecast_evaluations_ibfk_2` FOREIGN KEY (`product_id`) REFERENCES `products` (`product_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='barcode_pairings' AND column_name='access_token_hash'), 'ALTER TABLE `barcode_pairings` ADD COLUMN `access_token_hash` VARCHAR(255) NULL', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='barcode_pairings' AND column_name='joined_ip'), 'ALTER TABLE `barcode_pairings` ADD COLUMN `joined_ip` VARCHAR(45) NULL', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='stock_predictions' AND column_name='lower_bound_7_days'), 'ALTER TABLE `stock_predictions` ADD COLUMN `lower_bound_7_days` INT NULL', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='stock_predictions' AND column_name='upper_bound_7_days'), 'ALTER TABLE `stock_predictions` ADD COLUMN `upper_bound_7_days` INT NULL', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='stock_predictions' AND column_name='lower_bound_30_days'), 'ALTER TABLE `stock_predictions` ADD COLUMN `lower_bound_30_days` INT NULL', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='stock_predictions' AND column_name='upper_bound_30_days'), 'ALTER TABLE `stock_predictions` ADD COLUMN `upper_bound_30_days` INT NULL', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='stock_predictions' AND column_name='lead_time_lower_bound'), 'ALTER TABLE `stock_predictions` ADD COLUMN `lead_time_lower_bound` INT NULL', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='stock_predictions' AND column_name='lead_time_upper_bound'), 'ALTER TABLE `stock_predictions` ADD COLUMN `lead_time_upper_bound` INT NULL', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='stock_predictions' AND column_name='forecast_explanation'), 'ALTER TABLE `stock_predictions` ADD COLUMN `forecast_explanation` TEXT NULL', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
-- Forecast defaults; retain any configured values.
INSERT IGNORE INTO ml_settings (setting_key,setting_value) VALUES ('minimum_history_days','30');
INSERT IGNORE INTO ml_settings (setting_key,setting_value) VALUES ('preferred_history_days','90');
INSERT IGNORE INTO ml_settings (setting_key,setting_value) VALUES ('minimum_nonzero_sales_days','5');
INSERT IGNORE INTO ml_settings (setting_key,setting_value) VALUES ('history_window_days','365');
INSERT IGNORE INTO ml_settings (setting_key,setting_value) VALUES ('forecast_period_days','30');
INSERT IGNORE INTO ml_settings (setting_key,setting_value) VALUES ('n_estimators','300');
INSERT IGNORE INTO ml_settings (setting_key,setting_value) VALUES ('max_depth','18');
INSERT IGNORE INTO ml_settings (setting_key,setting_value) VALUES ('min_samples_split','4');
INSERT IGNORE INTO ml_settings (setting_key,setting_value) VALUES ('min_samples_leaf','2');
INSERT IGNORE INTO ml_settings (setting_key,setting_value) VALUES ('retrain_frequency_days','7');
INSERT IGNORE INTO ml_settings (setting_key,setting_value) VALUES ('retrain_new_sales_records','100');
INSERT IGNORE INTO ml_settings (setting_key,setting_value) VALUES ('accuracy_threshold_wape','35.0');
INSERT IGNORE INTO ml_settings (setting_key,setting_value) VALUES ('prediction_interval_lower','10');
INSERT IGNORE INTO ml_settings (setting_key,setting_value) VALUES ('prediction_interval_upper','90');
INSERT IGNORE INTO ml_settings (setting_key,setting_value) VALUES ('holiday_dates','');


-- Direct receiving and procurement retirement (#188). Stop Store activity before importing.
CREATE TABLE IF NOT EXISTS ml_jobs (
    job_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    trigger_type VARCHAR(50) NOT NULL COMMENT 'e.g. forecast_generation, model_retraining',
    status VARCHAR(20) NOT NULL DEFAULT 'queued' COMMENT 'queued, running, succeeded, failed',
    requester_id INT NULL COMMENT 'User ID who requested it, NULL if scheduled',
    queued_at DATETIME NOT NULL,
    started_at DATETIME NULL,
    completed_at DATETIME NULL,
    lease_expires_at DATETIME NULL,
    attempts INT NOT NULL DEFAULT 0,
    operator_message VARCHAR(255) NULL COMMENT 'Safe user-facing message',
    diagnostic_reference TEXT NULL COMMENT 'Technical failure details',
    INDEX (status, queued_at),
    FOREIGN KEY (requester_id) REFERENCES users(user_id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
ALTER TABLE forecast_decisions MODIFY prediction_id INT NULL;
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='forecast_decisions' AND column_name='forecast_job_id'), 'ALTER TABLE forecast_decisions ADD COLUMN forecast_job_id BIGINT UNSIGNED NULL', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.key_column_usage WHERE constraint_schema=DATABASE() AND table_name='forecast_decisions' AND column_name='forecast_job_id' AND referenced_table_name='ml_jobs'), 'ALTER TABLE forecast_decisions ADD CONSTRAINT fk_forecast_decisions_forecast_job FOREIGN KEY (forecast_job_id) REFERENCES ml_jobs(job_id) ON DELETE RESTRICT', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
INSERT INTO schema_migrations (migration_key,description) VALUES ('202610120001_forecast_decision_source','Retain demand forecast job/product sources alongside legacy prediction history') ON DUPLICATE KEY UPDATE description=VALUES(description);
CREATE TABLE IF NOT EXISTS stock_receiving_groups (
            group_id INT AUTO_INCREMENT PRIMARY KEY,
            received_by INT NOT NULL,
            received_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            supplier VARCHAR(150) NULL,
            invoice_number VARCHAR(100) NULL,
            notes TEXT NULL,
            INDEX idx_stock_receiving_groups_received_by (received_by),
            INDEX idx_stock_receiving_groups_received_at (received_at),
            CONSTRAINT fk_stock_receiving_groups_user FOREIGN KEY (received_by) REFERENCES users (user_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='stock_receiving' AND column_name='group_id'), 'ALTER TABLE stock_receiving ADD COLUMN group_id INT NULL AFTER receiving_id', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name='stock_receiving' AND index_name='idx_stock_receiving_group_id'), 'ALTER TABLE stock_receiving ADD INDEX idx_stock_receiving_group_id (group_id)', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.key_column_usage WHERE constraint_schema=DATABASE() AND table_name='stock_receiving' AND column_name='group_id' AND referenced_table_name='stock_receiving_groups'), 'ALTER TABLE stock_receiving ADD CONSTRAINT fk_stock_receiving_group FOREIGN KEY (group_id) REFERENCES stock_receiving_groups(group_id) ON DELETE SET NULL', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.key_column_usage WHERE constraint_schema=DATABASE() AND table_name='stock_receiving_groups' AND column_name='received_by' AND referenced_table_name='users'), 'ALTER TABLE stock_receiving_groups ADD CONSTRAINT fk_stock_receiving_groups_user FOREIGN KEY (received_by) REFERENCES users(user_id) ON DELETE RESTRICT', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
INSERT INTO stock_receiving_groups (group_id, received_by, received_at, supplier, invoice_number, notes)
            SELECT sr.receiving_id, sr.received_by, sr.received_at, sr.supplier, sr.invoice_number, sr.notes
            FROM stock_receiving sr
            LEFT JOIN stock_receiving_groups srg ON srg.group_id = sr.receiving_id
            WHERE sr.group_id IS NULL AND srg.group_id IS NULL;
UPDATE stock_receiving SET group_id = receiving_id WHERE group_id IS NULL;
INSERT INTO schema_migrations (migration_key,description) VALUES ('202610150001_receiving_groups','Dedicated grouped receiving history and stable shopping trip grouping') ON DUPLICATE KEY UPDATE description=VALUES(description);
DELETE FROM notifications
            WHERE type = 'replenishment'
               OR reference_type IN ('replenishment_request', 'purchase_order')
               OR attention_key = 'store.approvals.overdue'
               OR attention_destination LIKE '%/replenishment_requests.php%'
               OR attention_destination LIKE '%/purchase_orders.php%';
DELETE FROM attention_states WHERE attention_key = 'store.approvals.overdue';
DELETE FROM attention_settings
            WHERE (setting_scope = 'store' AND setting_key = 'overdue_approval_hours')
               OR (setting_scope = 'platform' AND setting_key = 'store_overdue_approval_hours_max');
INSERT INTO schema_migrations (migration_key,description) VALUES ('202610150002_retire_procurement_attention','Remove retired purchasing notifications and approval thresholds (#186)') ON DUPLICATE KEY UPDATE description=VALUES(description);
SELECT GROUP_CONCAT(DISTINCT CONCAT('DROP FOREIGN KEY `', REPLACE(CONSTRAINT_NAME, '`', '``'), '`') SEPARATOR ', ') INTO @rm_drop_keys FROM information_schema.KEY_COLUMN_USAGE WHERE CONSTRAINT_SCHEMA=DATABASE() AND TABLE_NAME='stock_receiving' AND COLUMN_NAME='replenishment_request_id' AND REFERENCED_TABLE_NAME IS NOT NULL;
SET @rm_sql = IF(@rm_drop_keys IS NULL, 'DO 0', CONCAT('ALTER TABLE `stock_receiving` ', @rm_drop_keys));
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='stock_receiving' AND column_name='replenishment_request_id'), 'ALTER TABLE `stock_receiving` DROP COLUMN `replenishment_request_id`', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
SELECT GROUP_CONCAT(DISTINCT CONCAT('DROP FOREIGN KEY `', REPLACE(CONSTRAINT_NAME, '`', '``'), '`') SEPARATOR ', ') INTO @rm_drop_keys FROM information_schema.KEY_COLUMN_USAGE WHERE CONSTRAINT_SCHEMA=DATABASE() AND TABLE_NAME='stock_receiving' AND COLUMN_NAME='purchase_order_id' AND REFERENCED_TABLE_NAME IS NOT NULL;
SET @rm_sql = IF(@rm_drop_keys IS NULL, 'DO 0', CONCAT('ALTER TABLE `stock_receiving` ', @rm_drop_keys));
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='stock_receiving' AND column_name='purchase_order_id'), 'ALTER TABLE `stock_receiving` DROP COLUMN `purchase_order_id`', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
SELECT GROUP_CONCAT(DISTINCT CONCAT('DROP FOREIGN KEY `', REPLACE(CONSTRAINT_NAME, '`', '``'), '`') SEPARATOR ', ') INTO @rm_drop_keys FROM information_schema.KEY_COLUMN_USAGE WHERE CONSTRAINT_SCHEMA=DATABASE() AND TABLE_NAME='stock_receiving' AND COLUMN_NAME='purchase_order_item_id' AND REFERENCED_TABLE_NAME IS NOT NULL;
SET @rm_sql = IF(@rm_drop_keys IS NULL, 'DO 0', CONCAT('ALTER TABLE `stock_receiving` ', @rm_drop_keys));
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='stock_receiving' AND column_name='purchase_order_item_id'), 'ALTER TABLE `stock_receiving` DROP COLUMN `purchase_order_item_id`', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
SELECT GROUP_CONCAT(DISTINCT CONCAT('DROP FOREIGN KEY `', REPLACE(CONSTRAINT_NAME, '`', '``'), '`') SEPARATOR ', ') INTO @rm_drop_keys FROM information_schema.KEY_COLUMN_USAGE WHERE CONSTRAINT_SCHEMA=DATABASE() AND TABLE_NAME='stock_receiving' AND COLUMN_NAME='po_number' AND REFERENCED_TABLE_NAME IS NOT NULL;
SET @rm_sql = IF(@rm_drop_keys IS NULL, 'DO 0', CONCAT('ALTER TABLE `stock_receiving` ', @rm_drop_keys));
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='stock_receiving' AND column_name='po_number'), 'ALTER TABLE `stock_receiving` DROP COLUMN `po_number`', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
SELECT GROUP_CONCAT(DISTINCT CONCAT('DROP FOREIGN KEY `', REPLACE(CONSTRAINT_NAME, '`', '``'), '`') SEPARATOR ', ') INTO @rm_drop_keys FROM information_schema.KEY_COLUMN_USAGE WHERE CONSTRAINT_SCHEMA=DATABASE() AND TABLE_NAME='forecast_decisions' AND COLUMN_NAME='replenishment_request_id' AND REFERENCED_TABLE_NAME IS NOT NULL;
SET @rm_sql = IF(@rm_drop_keys IS NULL, 'DO 0', CONCAT('ALTER TABLE `forecast_decisions` ', @rm_drop_keys));
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='forecast_decisions' AND column_name='replenishment_request_id'), 'ALTER TABLE `forecast_decisions` DROP COLUMN `replenishment_request_id`', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='notification_preferences' AND column_name='notify_replenishment'), 'ALTER TABLE notification_preferences DROP COLUMN notify_replenishment', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
DROP TABLE IF EXISTS `purchase_order_items`;
DROP TABLE IF EXISTS `purchase_orders`;
DROP TABLE IF EXISTS `replenishment_requests`;
DROP TABLE IF EXISTS `supplier_products`;
DROP TABLE IF EXISTS `suppliers`;
INSERT INTO schema_migrations (migration_key,description) VALUES ('202610150003_retire_procurement_storage','Retire development procurement storage; preserve receiving and operational records') ON DUPLICATE KEY UPDATE description=VALUES(description);

CREATE TABLE IF NOT EXISTS `inventory_count_batches` (
  `count_batch_id` int(11) NOT NULL AUTO_INCREMENT,
  `count_id` int(11) NOT NULL,
  `batch_id` int(11) DEFAULT NULL,
  `system_quantity` int(11) NOT NULL DEFAULT 0,
  `physical_quantity` int(11) NOT NULL DEFAULT 0,
  `difference_qty` int(11) NOT NULL DEFAULT 0,
  `expiration_date` date DEFAULT NULL,
  `batch_number` varchar(100) DEFAULT NULL,
  `notes` varchar(255) DEFAULT NULL,
  PRIMARY KEY (`count_batch_id`),
  KEY `idx_inventory_count_batches_count_id` (`count_id`),
  KEY `idx_inventory_count_batches_batch_id` (`batch_id`),
  CONSTRAINT `fk_inventory_count_batches_count` FOREIGN KEY (`count_id`) REFERENCES `inventory_counts` (`count_id`) ON DELETE CASCADE,
  CONSTRAINT `fk_inventory_count_batches_batch` FOREIGN KEY (`batch_id`) REFERENCES `product_batches` (`batch_id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
INSERT INTO schema_migrations (migration_key,description) VALUES ('202610180001_inventory_count_batches','Track batch-level counted quantities, shortages, extras, and undated reconciliation items') ON DUPLICATE KEY UPDATE description=VALUES(description);

CREATE TABLE IF NOT EXISTS `stock_issue_batches` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `adjustment_id` int(11) NOT NULL,
  `batch_id` int(11) NOT NULL,
  `quantity` int(11) NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_stock_issue_batches_adjustment` (`adjustment_id`),
  KEY `idx_stock_issue_batches_batch` (`batch_id`),
  CONSTRAINT `fk_stock_issue_batches_adjustment` FOREIGN KEY (`adjustment_id`) REFERENCES `inventory_adjustments` (`adjustment_id`) ON DELETE CASCADE,
  CONSTRAINT `fk_stock_issue_batches_batch` FOREIGN KEY (`batch_id`) REFERENCES `product_batches` (`batch_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
INSERT INTO schema_migrations (migration_key,description) VALUES ('202610180002_stock_issue_batches','Track affected batches deducted during stock issue approval') ON DUPLICATE KEY UPDATE description=VALUES(description);

SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='products' AND column_name='warning_lead_time_days'), 'ALTER TABLE `products` ADD COLUMN `warning_lead_time_days` INT NULL AFTER `expiration_date`', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
INSERT INTO schema_migrations (migration_key,description) VALUES ('202610180003_product_warning_lead_time','Optional warning_lead_time_days on products (ticket #223)') ON DUPLICATE KEY UPDATE description=VALUES(description);

CREATE TABLE IF NOT EXISTS `supplier_pullouts` (
  `pullout_id` int(11) NOT NULL AUTO_INCREMENT,
  `product_id` int(11) NOT NULL,
  `batch_id` int(11) NOT NULL,
  `quantity` int(11) NOT NULL,
  `reason` varchar(255) NOT NULL,
  `supplier` varchar(150) DEFAULT NULL,
  `pulled_by` int(11) NOT NULL,
  `pulled_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `notes` text DEFAULT NULL,
  PRIMARY KEY (`pullout_id`),
  KEY `idx_supplier_pullouts_product` (`product_id`),
  KEY `idx_supplier_pullouts_batch` (`batch_id`),
  KEY `idx_supplier_pullouts_pulled_by` (`pulled_by`),
  KEY `idx_supplier_pullouts_pulled_at` (`pulled_at`),
  CONSTRAINT `fk_supplier_pullouts_product` FOREIGN KEY (`product_id`) REFERENCES `products` (`product_id`),
  CONSTRAINT `fk_supplier_pullouts_batch` FOREIGN KEY (`batch_id`) REFERENCES `product_batches` (`batch_id`),
  CONSTRAINT `fk_supplier_pullouts_user` FOREIGN KEY (`pulled_by`) REFERENCES `users` (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET @rm_sql = IF(EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='stock_movements' AND column_name='reason' AND column_type NOT LIKE '%''supplier_pullout''%'),
  'ALTER TABLE `stock_movements` MODIFY COLUMN `reason` ENUM(''purchase'',''sale'',''adjustment'',''return'',''supplier_pullout'') NOT NULL', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;

SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='stock_movements' AND column_name='pullout_id'), 'ALTER TABLE `stock_movements` ADD COLUMN `pullout_id` INT NULL AFTER `adjustment_id`', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;

SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name='stock_movements' AND index_name='idx_stock_movements_pullout'), 'ALTER TABLE `stock_movements` ADD INDEX `idx_stock_movements_pullout` (`pullout_id`)', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;

SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.key_column_usage WHERE constraint_schema=DATABASE() AND table_name='stock_movements' AND column_name='pullout_id' AND referenced_table_name='supplier_pullouts' AND referenced_column_name='pullout_id'), 'ALTER TABLE `stock_movements` ADD CONSTRAINT `fk_stock_movements_pullout` FOREIGN KEY (`pullout_id`) REFERENCES `supplier_pullouts` (`pullout_id`) ON DELETE SET NULL', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;

SET @rm_sql = IF(EXISTS (SELECT 1 FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='stock_receiving') AND NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='stock_receiving' AND column_name='pullout_id'), 'ALTER TABLE `stock_receiving` ADD COLUMN `pullout_id` INT NULL AFTER `group_id`', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;

SET @rm_sql = IF(EXISTS (SELECT 1 FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='stock_receiving') AND NOT EXISTS (SELECT 1 FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name='stock_receiving' AND index_name='idx_stock_receiving_pullout_id'), 'ALTER TABLE `stock_receiving` ADD INDEX `idx_stock_receiving_pullout_id` (`pullout_id`)', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;

SET @rm_sql = IF(EXISTS (SELECT 1 FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='stock_receiving') AND NOT EXISTS (SELECT 1 FROM information_schema.key_column_usage WHERE constraint_schema=DATABASE() AND table_name='stock_receiving' AND column_name='pullout_id' AND referenced_table_name='supplier_pullouts' AND referenced_column_name='pullout_id'), 'ALTER TABLE `stock_receiving` ADD CONSTRAINT `fk_stock_receiving_pullout` FOREIGN KEY (`pullout_id`) REFERENCES `supplier_pullouts` (`pullout_id`) ON DELETE SET NULL', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;

INSERT INTO schema_migrations (migration_key,description) VALUES ('202610180004_supplier_pullouts','Record batch-specific Supplier Pullouts under Inventory Control (ticket #224)') ON DUPLICATE KEY UPDATE description=VALUES(description);

-- 202610180005_sold_stock_cost_snapshots: Gross Profit: preserve sold-stock costs during checkout (ticket #228)
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='product_batches' AND column_name='cost_price'), 'ALTER TABLE `product_batches` ADD COLUMN `cost_price` DECIMAL(10,2) NULL AFTER `expiration_date`', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;

SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='sale_item_batches' AND column_name='unit_cost'), 'ALTER TABLE `sale_item_batches` ADD COLUMN `unit_cost` DECIMAL(10,2) NULL AFTER `quantity`', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;

SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='sale_item_batches' AND column_name='cost_price'), 'ALTER TABLE `sale_item_batches` ADD COLUMN `cost_price` DECIMAL(10,2) NULL AFTER `unit_cost`', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;

SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='sale_item_batches' AND column_name='cost_status'), 'ALTER TABLE `sale_item_batches` ADD COLUMN `cost_status` ENUM(''recorded'',''estimated'',''missing'') NOT NULL DEFAULT ''missing'' AFTER `cost_price`', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;

SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='sale_item_batches' AND column_name='cost_source'), 'ALTER TABLE `sale_item_batches` ADD COLUMN `cost_source` VARCHAR(50) NULL AFTER `cost_status`', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;

SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='sale_item_batches' AND column_name='cost_provenance'), 'ALTER TABLE `sale_item_batches` ADD COLUMN `cost_provenance` VARCHAR(50) NULL AFTER `cost_source`', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;

INSERT INTO schema_migrations (migration_key,description) VALUES ('202610180005_sold_stock_cost_snapshots','Gross Profit: preserve sold-stock costs during checkout (ticket #228)') ON DUPLICATE KEY UPDATE description=VALUES(description);

-- 202610180006_historical_sale_cost_recovery: Gross Profit: establish stable historical costs for older sales (ticket #230)
SET @rm_sql = IF(EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='sale_item_batches' AND column_name='batch_id' AND is_nullable='NO'), 'ALTER TABLE `sale_item_batches` MODIFY COLUMN `batch_id` INT(11) NULL', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;

INSERT INTO schema_migrations (migration_key,description) VALUES ('202610180006_historical_sale_cost_recovery','Gross Profit: establish stable historical costs for older sales (ticket #230)') ON DUPLICATE KEY UPDATE description=VALUES(description);

SET SESSION time_zone = @rm_old_time_zone;
SET SESSION sql_mode = @rm_old_sql_mode;
SELECT 'RetailMind SQL update completed through 202610180006_historical_sale_cost_recovery' AS result;



-- 202610190001_attention_notification_type: Allow the daily shared attention writer.
ALTER TABLE notifications MODIFY COLUMN type
    ENUM('low_stock','replenishment','adjustment','system','fiscal_period','expiring_stock','expired_stock','attention') NOT NULL;
INSERT INTO schema_migrations (migration_key,description) VALUES ('202610190001_attention_notification_type','Allow shared attention notifications in the daily operational check') ON DUPLICATE KEY UPDATE description=VALUES(description);

-- 202610240001_gcash_receipt_details: Preserve completed GCash Service Receipts
SET @rm_sql = IF(
    NOT EXISTS (
        SELECT 1
        FROM information_schema.columns
        WHERE table_schema = DATABASE()
          AND table_name = 'gcash_transactions'
          AND column_name = 'receipt_details_json'
    ),
    'ALTER TABLE `gcash_transactions` ADD COLUMN `receipt_details_json` LONGTEXT NULL AFTER `reviewed_at`',
    'DO 0'
);
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
INSERT INTO schema_migrations (migration_key,description)
VALUES ('202610240001_gcash_receipt_details','Preserve completed GCash Service Receipts')
ON DUPLICATE KEY UPDATE description=VALUES(description);

-- 202610250001_retire_unused_storage: Remove obsolete storage after historical backfills.
DROP TABLE IF EXISTS `user_privileges`;
DROP TABLE IF EXISTS `role_privileges`;
DROP TABLE IF EXISTS `privileges`;
DROP TABLE IF EXISTS `restore_preserved_activity`;
DROP TABLE IF EXISTS `emergency_access_sessions`;

SET @rm_sql = IF(EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='csv_import_logs' AND column_name='error_details'), 'ALTER TABLE `csv_import_logs` DROP COLUMN `error_details`', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;

SET @rm_sql = IF(EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='forecast_evaluations' AND column_name='evaluation_records'), 'ALTER TABLE `forecast_evaluations` DROP COLUMN `evaluation_records`', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;

SET @rm_sql = IF(EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='forecast_evaluations' AND column_name='actual_total'), 'ALTER TABLE `forecast_evaluations` DROP COLUMN `actual_total`', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;

SET @rm_sql = IF(EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='forecast_evaluations' AND column_name='predicted_total'), 'ALTER TABLE `forecast_evaluations` DROP COLUMN `predicted_total`', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;

SET @rm_sql = IF(EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='model_training_runs' AND column_name='host_name'), 'ALTER TABLE `model_training_runs` DROP COLUMN `host_name`', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;

SET @rm_sql = IF(EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='sale_reversals' AND column_name='exchange_details'), 'ALTER TABLE `sale_reversals` DROP COLUMN `exchange_details`', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;

DELETE FROM platform_settings WHERE setting_key = 'emergency_access_duration_minutes';
INSERT INTO schema_migrations (migration_key,description)
VALUES ('202610250001_retire_unused_storage','Remove retired tables, unused columns, and Emergency Access setting')
ON DUPLICATE KEY UPDATE description=VALUES(description);

-- 202610250002_identity_provenance: Historical Actors cannot have ordinary roles.
ALTER TABLE users MODIFY role_id INT NULL;
CREATE TABLE IF NOT EXISTS `store_record_origins` (
    origin_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    table_name VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    source_key VARCHAR(255) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    local_key VARCHAR(255) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    original_details LONGTEXT NULL,
    PRIMARY KEY (origin_id, table_name, source_key),
    KEY idx_store_record_local (table_name, local_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
INSERT INTO schema_migrations (migration_key,description)
VALUES ('202610250002_identity_provenance','Retain roleless Historical Actors and installation-aware record provenance')
ON DUPLICATE KEY UPDATE description=VALUES(description);

-- Common Product categories are added only to Stores without categories.
INSERT INTO categories (category_name)
SELECT starter.category_name
FROM (
    SELECT 'Food' AS category_name UNION ALL SELECT 'Snacks' UNION ALL SELECT 'Drinks'
    UNION ALL SELECT 'Bread' UNION ALL SELECT 'Personal' UNION ALL SELECT 'Household'
    UNION ALL SELECT 'School'
) AS starter
WHERE NOT EXISTS (SELECT 1 FROM categories);
INSERT INTO schema_migrations (migration_key,description)
VALUES ('202610270001_starter_product_categories','Add common Product categories when the Store has none')
ON DUPLICATE KEY UPDATE description=VALUES(description);

SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='cashier_shifts' AND column_name='review_draft_notes'), 'ALTER TABLE `cashier_shifts` ADD COLUMN `review_draft_notes` TEXT NULL AFTER `reviewed_at`', 'DO 0');
PREPARE rm_stmt FROM @rm_sql; EXECUTE rm_stmt; DEALLOCATE PREPARE rm_stmt;

SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='cashier_shifts' AND column_name='review_notes'), 'ALTER TABLE `cashier_shifts` ADD COLUMN `review_notes` TEXT NULL AFTER `review_draft_notes`', 'DO 0');
PREPARE rm_stmt FROM @rm_sql; EXECUTE rm_stmt; DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='cashier_shifts' AND column_name='review_shortage'), 'ALTER TABLE `cashier_shifts` ADD COLUMN `review_shortage` DECIMAL(12,2) NULL AFTER `review_notes`', 'DO 0');
PREPARE rm_stmt FROM @rm_sql; EXECUTE rm_stmt; DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='cashier_shifts' AND column_name='review_history'), 'ALTER TABLE `cashier_shifts` ADD COLUMN `review_history` TEXT NULL AFTER `review_shortage`', 'DO 0');
PREPARE rm_stmt FROM @rm_sql; EXECUTE rm_stmt; DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='gcash_transactions' AND column_name='cash_checked_by'), 'ALTER TABLE `gcash_transactions` ADD COLUMN `cash_checked_by` INT NULL AFTER `verified_by`', 'DO 0');
PREPARE rm_stmt FROM @rm_sql; EXECUTE rm_stmt; DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='gcash_transactions' AND column_name='cash_finding'), 'ALTER TABLE `gcash_transactions` ADD COLUMN `cash_finding` VARCHAR(255) NULL AFTER `cash_checked_by`', 'DO 0');
PREPARE rm_stmt FROM @rm_sql; EXECUTE rm_stmt; DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='gcash_transactions' AND column_name='wallet_checked_by'), 'ALTER TABLE `gcash_transactions` ADD COLUMN `wallet_checked_by` INT NULL AFTER `cash_finding`', 'DO 0');
PREPARE rm_stmt FROM @rm_sql; EXECUTE rm_stmt; DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='gcash_transactions' AND column_name='wallet_finding'), 'ALTER TABLE `gcash_transactions` ADD COLUMN `wallet_finding` VARCHAR(255) NULL AFTER `wallet_checked_by`', 'DO 0');
PREPARE rm_stmt FROM @rm_sql; EXECUTE rm_stmt; DEALLOCATE PREPARE rm_stmt;
INSERT INTO schema_migrations (migration_key,description)
VALUES ('202610280002_gcash_verify_clear_evidence','Add cash and wallet check evidence to gcash_transactions (ticket #331)')
ON DUPLICATE KEY UPDATE description=VALUES(description);
PREPARE rm_stmt FROM @rm_sql; EXECUTE rm_stmt; DEALLOCATE PREPARE rm_stmt;

-- GCash movement evidence (#326)
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='gcash_adjustments' AND column_name='correction_mode'), 'ALTER TABLE `gcash_adjustments` ADD COLUMN `correction_mode` VARCHAR(30) NOT NULL DEFAULT ''money_movement''', 'DO 0');
PREPARE rm_stmt FROM @rm_sql; EXECUTE rm_stmt; DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='gcash_adjustments' AND column_name='fee_delta'), 'ALTER TABLE `gcash_adjustments` ADD COLUMN `fee_delta` DECIMAL(12,2) NOT NULL DEFAULT 0.00', 'DO 0');
PREPARE rm_stmt FROM @rm_sql; EXECUTE rm_stmt; DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='gcash_adjustments' AND column_name='evidence'), 'ALTER TABLE `gcash_adjustments` ADD COLUMN `evidence` TEXT NULL', 'DO 0');
PREPARE rm_stmt FROM @rm_sql; EXECUTE rm_stmt; DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='gcash_funding_movements' AND column_name='received_by'), 'ALTER TABLE `gcash_funding_movements` ADD COLUMN `received_by` INT NULL', 'DO 0');
PREPARE rm_stmt FROM @rm_sql; EXECUTE rm_stmt; DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='gcash_funding_movements' AND column_name='receipt_confirmed'), 'ALTER TABLE `gcash_funding_movements` ADD COLUMN `receipt_confirmed` TINYINT(1) NOT NULL DEFAULT 0', 'DO 0');
PREPARE rm_stmt FROM @rm_sql; EXECUTE rm_stmt; DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='gcash_funding_movements' AND column_name='linked_session_id'), 'ALTER TABLE `gcash_funding_movements` ADD COLUMN `linked_session_id` INT NULL', 'DO 0');
PREPARE rm_stmt FROM @rm_sql; EXECUTE rm_stmt; DEALLOCATE PREPARE rm_stmt;
ALTER TABLE gcash_funding_movements MODIFY movement_type ENUM('replenishment','withdrawal','product_drawer_transfer','owner_capital','shortage_recovery') NOT NULL;
INSERT INTO schema_migrations (migration_key,description) VALUES ('202610280005_gcash_movement_evidence','Persist GCash correction modes, actual return evidence, and funding receipt attribution') ON DUPLICATE KEY UPDATE description=VALUES(description);

SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='gcash_adjustments' AND column_name='recorded_by'), 'ALTER TABLE `gcash_adjustments` ADD COLUMN `recorded_by` INT NULL', 'DO 0');
PREPARE rm_stmt FROM @rm_sql; EXECUTE rm_stmt; DEALLOCATE PREPARE rm_stmt;

CREATE TABLE IF NOT EXISTS `refund_correction_reviews` (
  `review_id` int(11) NOT NULL AUTO_INCREMENT,
  `refund_id` int(11) NOT NULL,
  `correction_type` varchar(50) NOT NULL,
  `status` varchar(50) NOT NULL,
  `cash_status` varchar(50) NOT NULL,
  `stock_status` varchar(50) NOT NULL,
  `explanation` text NOT NULL,
  `proposed_correction` text DEFAULT NULL,
  `reviewed_by` int(11) NOT NULL,
  `reviewed_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `responsible_cashier_id` int(11) DEFAULT NULL,
  `responsible_inventory_manager_id` int(11) DEFAULT NULL,
  `cash_drawer_movement_id` int(11) DEFAULT NULL,
  `inventory_adjustment_id` int(11) DEFAULT NULL,
  `completed_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`review_id`),
  KEY `idx_rcr_refund` (`refund_id`),
  KEY `idx_rcr_status` (`status`),
  KEY `idx_rcr_cashier` (`responsible_cashier_id`),
  KEY `idx_rcr_inventory` (`responsible_inventory_manager_id`),
  CONSTRAINT `fk_rcr_refund` FOREIGN KEY (`refund_id`) REFERENCES `cash_refunds` (`refund_id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_rcr_reviewer` FOREIGN KEY (`reviewed_by`) REFERENCES `users` (`user_id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_rcr_cashier` FOREIGN KEY (`responsible_cashier_id`) REFERENCES `users` (`user_id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_rcr_inventory` FOREIGN KEY (`responsible_inventory_manager_id`) REFERENCES `users` (`user_id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO schema_migrations (migration_key,description) VALUES ('202610270002_cashier_shift_variance_reviews','Add accountable review draft, notes, shortage, and history to cashier_shifts (ticket #329)') ON DUPLICATE KEY UPDATE description=VALUES(description);

DELETE FROM notifications
            WHERE attention_key IN ('store.sales.reversals', 'store.sales.unusual-discounts')
               OR attention_destination LIKE '%/sales.php?tab=reversals%';

DELETE FROM attention_states
            WHERE attention_key IN ('store.sales.reversals', 'store.sales.unusual-discounts');

DELETE FROM attention_settings
            WHERE (setting_scope = 'store' AND setting_key IN ('reversal_count', 'unusual_discount_percent', 'inventory_escalation_count', 'inventory_unresolved_hours'))
               OR (setting_scope = 'platform' AND setting_key IN ('store_reversal_count_max', 'store_unusual_discount_percent_max', 'store_inventory_unresolved_hours_max'));

INSERT INTO schema_migrations (migration_key,description) VALUES ('202610280001_retire_unusual_discount_and_reversal_attention','Retire unusual discount and legacy reversal attention, notifications, and settings (#330)') ON DUPLICATE KEY UPDATE description=VALUES(description);

INSERT INTO schema_migrations (migration_key,description) VALUES ('202610280002_refund_correction_reviews','Add refund correction review workflow tables and columns (ticket #343)') ON DUPLICATE KEY UPDATE description=VALUES(description);

SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='gcash_service_sessions' AND column_name='reviewed_by'), 'ALTER TABLE `gcash_service_sessions` ADD COLUMN `reviewed_by` INT NULL AFTER `waived_at`', 'DO 0');
PREPARE rm_stmt FROM @rm_sql; EXECUTE rm_stmt; DEALLOCATE PREPARE rm_stmt;

SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='gcash_service_sessions' AND column_name='reviewed_at'), 'ALTER TABLE `gcash_service_sessions` ADD COLUMN `reviewed_at` TIMESTAMP NULL AFTER `reviewed_by`', 'DO 0');
PREPARE rm_stmt FROM @rm_sql; EXECUTE rm_stmt; DEALLOCATE PREPARE rm_stmt;

SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='gcash_service_sessions' AND column_name='review_notes'), 'ALTER TABLE `gcash_service_sessions` ADD COLUMN `review_notes` TEXT NULL AFTER `reviewed_at`', 'DO 0');
PREPARE rm_stmt FROM @rm_sql; EXECUTE rm_stmt; DEALLOCATE PREPARE rm_stmt;

SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='gcash_service_sessions' AND column_name='review_draft_notes'), 'ALTER TABLE `gcash_service_sessions` ADD COLUMN `review_draft_notes` TEXT NULL AFTER `review_notes`', 'DO 0');
PREPARE rm_stmt FROM @rm_sql; EXECUTE rm_stmt; DEALLOCATE PREPARE rm_stmt;

SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='gcash_service_sessions' AND column_name='review_shortage'), 'ALTER TABLE `gcash_service_sessions` ADD COLUMN `review_shortage` DECIMAL(12,2) NULL AFTER `review_draft_notes`', 'DO 0');
PREPARE rm_stmt FROM @rm_sql; EXECUTE rm_stmt; DEALLOCATE PREPARE rm_stmt;

SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='gcash_service_sessions' AND column_name='review_history'), 'ALTER TABLE `gcash_service_sessions` ADD COLUMN `review_history` TEXT NULL AFTER `review_shortage`', 'DO 0');
PREPARE rm_stmt FROM @rm_sql; EXECUTE rm_stmt; DEALLOCATE PREPARE rm_stmt;

SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='gcash_service_sessions' AND column_name='cash_check_explanation'), 'ALTER TABLE `gcash_service_sessions` ADD COLUMN `cash_check_explanation` TEXT NULL AFTER `review_history`', 'DO 0');
PREPARE rm_stmt FROM @rm_sql; EXECUTE rm_stmt; DEALLOCATE PREPARE rm_stmt;

SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='gcash_service_sessions' AND column_name='wallet_check_explanation'), 'ALTER TABLE `gcash_service_sessions` ADD COLUMN `wallet_check_explanation` TEXT NULL AFTER `cash_check_explanation`', 'DO 0');
PREPARE rm_stmt FROM @rm_sql; EXECUTE rm_stmt; DEALLOCATE PREPARE rm_stmt;

INSERT INTO schema_migrations (migration_key,description) VALUES ('202610280003_gcash_closing_difference_review','Add closing difference review fields to gcash_service_sessions (ticket #332)') ON DUPLICATE KEY UPDATE description=VALUES(description);

SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='gcash_transactions' AND column_name='responsible_user_id'), 'ALTER TABLE `gcash_transactions` ADD COLUMN `responsible_user_id` INT NULL AFTER `cashier_id`', 'DO 0');
PREPARE rm_stmt FROM @rm_sql; EXECUTE rm_stmt; DEALLOCATE PREPARE rm_stmt;

SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='gcash_transactions' AND column_name='responsible_role'), 'ALTER TABLE `gcash_transactions` ADD COLUMN `responsible_role` VARCHAR(20) NULL AFTER `responsible_user_id`', 'DO 0');
PREPARE rm_stmt FROM @rm_sql; EXECUTE rm_stmt; DEALLOCATE PREPARE rm_stmt;

SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='gcash_transactions' AND column_name='responsibility_notes'), 'ALTER TABLE `gcash_transactions` ADD COLUMN `responsibility_notes` TEXT NULL AFTER `responsible_role`', 'DO 0');
PREPARE rm_stmt FROM @rm_sql; EXECUTE rm_stmt; DEALLOCATE PREPARE rm_stmt;

SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='gcash_transactions' AND column_name='responsibility_assigned_at'), 'ALTER TABLE `gcash_transactions` ADD COLUMN `responsibility_assigned_at` DATETIME NULL AFTER `responsibility_notes`', 'DO 0');
PREPARE rm_stmt FROM @rm_sql; EXECUTE rm_stmt; DEALLOCATE PREPARE rm_stmt;

SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='gcash_service_sessions' AND column_name='responsible_user_id'), 'ALTER TABLE `gcash_service_sessions` ADD COLUMN `responsible_user_id` INT NULL AFTER `waived_at`', 'DO 0');
PREPARE rm_stmt FROM @rm_sql; EXECUTE rm_stmt; DEALLOCATE PREPARE rm_stmt;

SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='gcash_service_sessions' AND column_name='responsible_role'), 'ALTER TABLE `gcash_service_sessions` ADD COLUMN `responsible_role` VARCHAR(20) NULL AFTER `responsible_user_id`', 'DO 0');
PREPARE rm_stmt FROM @rm_sql; EXECUTE rm_stmt; DEALLOCATE PREPARE rm_stmt;

SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='gcash_service_sessions' AND column_name='responsibility_notes'), 'ALTER TABLE `gcash_service_sessions` ADD COLUMN `responsibility_notes` TEXT NULL AFTER `responsible_role`', 'DO 0');
PREPARE rm_stmt FROM @rm_sql; EXECUTE rm_stmt; DEALLOCATE PREPARE rm_stmt;

SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='gcash_service_sessions' AND column_name='responsibility_assigned_at'), 'ALTER TABLE `gcash_service_sessions` ADD COLUMN `responsibility_assigned_at` DATETIME NULL AFTER `responsibility_notes`', 'DO 0');
PREPARE rm_stmt FROM @rm_sql; EXECUTE rm_stmt; DEALLOCATE PREPARE rm_stmt;

SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name='gcash_transactions' AND index_name='idx_gcash_tx_responsible'), 'ALTER TABLE `gcash_transactions` ADD INDEX `idx_gcash_tx_responsible` (responsible_user_id)', 'DO 0');
PREPARE rm_stmt FROM @rm_sql; EXECUTE rm_stmt; DEALLOCATE PREPARE rm_stmt;

SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name='gcash_service_sessions' AND index_name='idx_gcash_session_responsible'), 'ALTER TABLE `gcash_service_sessions` ADD INDEX `idx_gcash_session_responsible` (responsible_user_id)', 'DO 0');
PREPARE rm_stmt FROM @rm_sql; EXECUTE rm_stmt; DEALLOCATE PREPARE rm_stmt;

INSERT INTO schema_migrations (migration_key,description) VALUES ('202610280004_gcash_follow_up_responsibility','Persist accepted GCash follow-up responsibility for unresolved exchanges and closing differences (#333)') ON DUPLICATE KEY UPDATE description=VALUES(description);

CREATE TABLE IF NOT EXISTS `workspace_guidance` (
  `user_id` INT NOT NULL,
  `workspace` VARCHAR(30) NOT NULL,
  `status` ENUM('skipped','deferred','completed') NOT NULL,
  PRIMARY KEY (`user_id`, `workspace`),
  CONSTRAINT `fk_workspace_guidance_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`user_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

INSERT INTO schema_migrations (migration_key,description) VALUES ('202611010001_workspace_guidance','Remember optional guidance per staff account and Workspace') ON DUPLICATE KEY UPDATE description=VALUES(description);


CREATE TABLE IF NOT EXISTS `store_setup_confirmations` (
  `task_key` VARCHAR(50) NOT NULL,
  `confirmed_by_user_id` INT NOT NULL,
  `confirmed_workspace` VARCHAR(30) NOT NULL,
  `confirmed_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`task_key`),
  CONSTRAINT `fk_store_setup_confirmations_user` FOREIGN KEY (`confirmed_by_user_id`) REFERENCES `users` (`user_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

INSERT INTO schema_migrations (migration_key,description) VALUES ('202611010002_store_setup_confirmations','Persist shared Store setup confirmations across Workspaces') ON DUPLICATE KEY UPDATE description=VALUES(description);
-- 202611010001_retire_branches and 202611010002_remove_branch_id.
SET @rm_guard = IF(
    EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='users' AND COLUMN_NAME='branch_id')
    AND EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='products' AND COLUMN_NAME='branch_id'),
    'SELECT COUNT(DISTINCT store_id) INTO @rm_store_count FROM (SELECT branch_id AS store_id FROM users WHERE branch_id IS NOT NULL UNION SELECT branch_id FROM products WHERE branch_id IS NOT NULL) AS store_ids',
    'SET @rm_store_count=0'
);
PREPARE rm_stmt FROM @rm_guard; EXECUTE rm_stmt; DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(@rm_store_count > 1, 'SELECT * FROM `__retailmind_error_multiple_stores_require_consolidation`', 'DO 0');
PREPARE rm_stmt FROM @rm_sql; EXECUTE rm_stmt; DEALLOCATE PREPARE rm_stmt;

SET @rm_guard = IF(
    EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='store_calendar' AND COLUMN_NAME='branch_id')
    AND EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='users' AND COLUMN_NAME='branch_id')
    AND EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='products' AND COLUMN_NAME='branch_id'),
    'SELECT COUNT(DISTINCT store_id) INTO @rm_store_count FROM (SELECT branch_id AS store_id FROM users WHERE branch_id IS NOT NULL UNION SELECT branch_id FROM products WHERE branch_id IS NOT NULL UNION SELECT branch_id FROM store_calendar WHERE branch_id IS NOT NULL) AS store_ids',
    'SET @rm_store_count=0'
);
PREPARE rm_stmt FROM @rm_guard; EXECUTE rm_stmt; DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(@rm_store_count > 1, 'SELECT * FROM `__retailmind_error_multiple_stores_require_consolidation`', 'DO 0');
PREPARE rm_stmt FROM @rm_sql; EXECUTE rm_stmt; DEALLOCATE PREPARE rm_stmt;

SELECT GROUP_CONCAT(CONCAT('DROP FOREIGN KEY `', REPLACE(CONSTRAINT_NAME, '`', '``'), '`') SEPARATOR ', ')
INTO @rm_drops FROM information_schema.KEY_COLUMN_USAGE
WHERE CONSTRAINT_SCHEMA=DATABASE() AND TABLE_NAME='users' AND REFERENCED_TABLE_NAME='branches';
SET @rm_sql = IF(@rm_drops IS NULL, 'DO 0', CONCAT('ALTER TABLE `users` ', @rm_drops));
PREPARE rm_stmt FROM @rm_sql; EXECUTE rm_stmt; DEALLOCATE PREPARE rm_stmt;

SELECT GROUP_CONCAT(CONCAT('DROP FOREIGN KEY `', REPLACE(CONSTRAINT_NAME, '`', '``'), '`') SEPARATOR ', ')
INTO @rm_drops FROM information_schema.KEY_COLUMN_USAGE
WHERE CONSTRAINT_SCHEMA=DATABASE() AND TABLE_NAME='products' AND REFERENCED_TABLE_NAME='branches';
SET @rm_sql = IF(@rm_drops IS NULL, 'DO 0', CONCAT('ALTER TABLE `products` ', @rm_drops));
PREPARE rm_stmt FROM @rm_sql; EXECUTE rm_stmt; DEALLOCATE PREPARE rm_stmt;

DROP TABLE IF EXISTS `branches`;
INSERT INTO schema_migrations (migration_key,description) VALUES ('202611010001_retire_branches','Retire branch storage and normalize compatibility scope for the single Store') ON DUPLICATE KEY UPDATE description=VALUES(description);

SET @rm_sql = IF(
    EXISTS (SELECT sku FROM products GROUP BY sku HAVING COUNT(*) > 1)
    OR EXISTS (SELECT barcode FROM products GROUP BY barcode HAVING COUNT(*) > 1)
    OR EXISTS (SELECT case_barcode FROM products WHERE case_barcode IS NOT NULL GROUP BY case_barcode HAVING COUNT(*) > 1)
    OR EXISTS (SELECT pack_barcode FROM products WHERE pack_barcode IS NOT NULL GROUP BY pack_barcode HAVING COUNT(*) > 1),
    'SELECT * FROM `__retailmind_error_duplicate_product_identifiers`',
    'DO 0'
);
PREPARE rm_stmt FROM @rm_sql; EXECUTE rm_stmt; DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(EXISTS (SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='products' AND INDEX_NAME='sku' AND NON_UNIQUE=1), 'ALTER TABLE products DROP INDEX sku', 'DO 0');
PREPARE rm_stmt FROM @rm_sql; EXECUTE rm_stmt; DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(EXISTS (SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='products' AND INDEX_NAME='barcode' AND NON_UNIQUE=1), 'ALTER TABLE products DROP INDEX barcode', 'DO 0');
PREPARE rm_stmt FROM @rm_sql; EXECUTE rm_stmt; DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(EXISTS (SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='products' AND INDEX_NAME='case_barcode' AND NON_UNIQUE=1), 'ALTER TABLE products DROP INDEX case_barcode', 'DO 0');
PREPARE rm_stmt FROM @rm_sql; EXECUTE rm_stmt; DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(EXISTS (SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='products' AND INDEX_NAME='pack_barcode' AND NON_UNIQUE=1), 'ALTER TABLE products DROP INDEX pack_barcode', 'DO 0');
PREPARE rm_stmt FROM @rm_sql; EXECUTE rm_stmt; DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(EXISTS (SELECT 1 FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name='products' AND index_name='uq_products_branch_sku'), 'ALTER TABLE products DROP INDEX uq_products_branch_sku', 'DO 0');
PREPARE rm_stmt FROM @rm_sql; EXECUTE rm_stmt; DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(EXISTS (SELECT 1 FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name='products' AND index_name='uq_products_branch_barcode'), 'ALTER TABLE products DROP INDEX uq_products_branch_barcode', 'DO 0');
PREPARE rm_stmt FROM @rm_sql; EXECUTE rm_stmt; DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(EXISTS (SELECT 1 FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name='products' AND index_name='uq_products_branch_case_barcode'), 'ALTER TABLE products DROP INDEX uq_products_branch_case_barcode', 'DO 0');
PREPARE rm_stmt FROM @rm_sql; EXECUTE rm_stmt; DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(EXISTS (SELECT 1 FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name='products' AND index_name='uq_products_branch_pack_barcode'), 'ALTER TABLE products DROP INDEX uq_products_branch_pack_barcode', 'DO 0');
PREPARE rm_stmt FROM @rm_sql; EXECUTE rm_stmt; DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(EXISTS (SELECT 1 FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name='products' AND index_name='idx_products_branch_id'), 'ALTER TABLE products DROP INDEX idx_products_branch_id', 'DO 0');
PREPARE rm_stmt FROM @rm_sql; EXECUTE rm_stmt; DEALLOCATE PREPARE rm_stmt;

SET @rm_sql = IF(EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='products' AND COLUMN_NAME='branch_id'), 'ALTER TABLE products DROP COLUMN branch_id', 'DO 0');
PREPARE rm_stmt FROM @rm_sql; EXECUTE rm_stmt; DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='users' AND COLUMN_NAME='branch_id'), 'ALTER TABLE users DROP COLUMN branch_id', 'DO 0');
PREPARE rm_stmt FROM @rm_sql; EXECUTE rm_stmt; DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='store_calendar' AND COLUMN_NAME='branch_id'), 'ALTER TABLE store_calendar DROP COLUMN branch_id', 'DO 0');
PREPARE rm_stmt FROM @rm_sql; EXECUTE rm_stmt; DEALLOCATE PREPARE rm_stmt;

SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name='products' AND index_name='sku'), 'ALTER TABLE products ADD UNIQUE KEY sku (sku)', 'DO 0');
PREPARE rm_stmt FROM @rm_sql; EXECUTE rm_stmt; DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name='products' AND index_name='barcode'), 'ALTER TABLE products ADD UNIQUE KEY barcode (barcode)', 'DO 0');
PREPARE rm_stmt FROM @rm_sql; EXECUTE rm_stmt; DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name='products' AND index_name='case_barcode'), 'ALTER TABLE products ADD UNIQUE KEY case_barcode (case_barcode)', 'DO 0');
PREPARE rm_stmt FROM @rm_sql; EXECUTE rm_stmt; DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name='products' AND index_name='pack_barcode'), 'ALTER TABLE products ADD UNIQUE KEY pack_barcode (pack_barcode)', 'DO 0');
PREPARE rm_stmt FROM @rm_sql; EXECUTE rm_stmt; DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(EXISTS (SELECT 1 FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name='users' AND index_name='idx_users_branch_id'), 'ALTER TABLE users DROP INDEX idx_users_branch_id', 'DO 0');
PREPARE rm_stmt FROM @rm_sql; EXECUTE rm_stmt; DEALLOCATE PREPARE rm_stmt;
INSERT INTO schema_migrations (migration_key,description) VALUES ('202611010002_remove_branch_id','Remove obsolete branch identifiers from the single-store schema') ON DUPLICATE KEY UPDATE description=VALUES(description);

-- 202611010005_users_atomic_names: keep legacy text as display_name; leave name parts for manual review.
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='users' AND column_name='first_name'), 'ALTER TABLE users ADD COLUMN first_name VARCHAR(50) NULL AFTER user_id', 'DO 0');
PREPARE rm_stmt FROM @rm_sql; EXECUTE rm_stmt; DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='users' AND column_name='last_name'), 'ALTER TABLE users ADD COLUMN last_name VARCHAR(50) NULL AFTER first_name', 'DO 0');
PREPARE rm_stmt FROM @rm_sql; EXECUTE rm_stmt; DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='users' AND column_name='display_name'), 'ALTER TABLE users ADD COLUMN display_name VARCHAR(100) NULL AFTER last_name', 'DO 0');
PREPARE rm_stmt FROM @rm_sql; EXECUTE rm_stmt; DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='users' AND column_name='full_name'), 'UPDATE users SET display_name=full_name WHERE display_name IS NULL', 'DO 0');
PREPARE rm_stmt FROM @rm_sql; EXECUTE rm_stmt; DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='users' AND column_name='display_name' AND is_nullable='YES'), 'ALTER TABLE users MODIFY display_name VARCHAR(100) NOT NULL', 'DO 0');
PREPARE rm_stmt FROM @rm_sql; EXECUTE rm_stmt; DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='users' AND column_name='full_name'), 'ALTER TABLE users DROP COLUMN full_name', 'DO 0');
PREPARE rm_stmt FROM @rm_sql; EXECUTE rm_stmt; DEALLOCATE PREPARE rm_stmt;
INSERT INTO schema_migrations (migration_key,description) VALUES ('202611010005_users_atomic_names','Split user names into first and last name fields') ON DUPLICATE KEY UPDATE description=VALUES(description);

-- 202611010006_normalize_shift_payment_totals: preserve saved tender totals as one amount per shift and type.
CREATE TABLE IF NOT EXISTS cashier_shift_payment_totals (
    shift_id INT NOT NULL,
    payment_type ENUM('cash','card','ewallet') NOT NULL,
    amount DECIMAL(12,2) NOT NULL,
    PRIMARY KEY (shift_id, payment_type),
    CONSTRAINT fk_shift_payment_totals_shift FOREIGN KEY (shift_id) REFERENCES cashier_shifts (shift_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
SET @rm_has_payment_totals = EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='cashier_shifts' AND column_name='payment_totals');
SET @rm_invalid_payment_totals = 0;
SET @rm_sql = IF(@rm_has_payment_totals, 'SELECT COUNT(*) INTO @rm_invalid_payment_totals FROM cashier_shifts WHERE payment_totals IS NOT NULL AND CASE WHEN JSON_VALID(payment_totals)=0 THEN 1 ELSE JSON_TYPE(payment_totals) <> ''OBJECT'' OR JSON_LENGTH(payment_totals) <> 3 OR JSON_CONTAINS_PATH(payment_totals, ''one'', ''$.cash'')=0 OR JSON_CONTAINS_PATH(payment_totals, ''one'', ''$.card'')=0 OR JSON_CONTAINS_PATH(payment_totals, ''one'', ''$.ewallet'')=0 OR JSON_TYPE(JSON_EXTRACT(payment_totals, ''$.cash'')) NOT IN (''INTEGER'',''DOUBLE'',''DECIMAL'') OR JSON_TYPE(JSON_EXTRACT(payment_totals, ''$.card'')) NOT IN (''INTEGER'',''DOUBLE'',''DECIMAL'') OR JSON_TYPE(JSON_EXTRACT(payment_totals, ''$.ewallet'')) NOT IN (''INTEGER'',''DOUBLE'',''DECIMAL'') END', 'SET @rm_invalid_payment_totals = 0');
PREPARE rm_stmt FROM @rm_sql; EXECUTE rm_stmt; DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(@rm_invalid_payment_totals > 0, 'SELECT * FROM `__retailmind_error_invalid_cashier_shift_payment_totals`', 'DO 0');
PREPARE rm_stmt FROM @rm_sql; EXECUTE rm_stmt; DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='cashier_shifts' AND column_name='payment_totals'), 'INSERT INTO cashier_shift_payment_totals (shift_id,payment_type,amount) SELECT shift_id, ''cash'', CAST(JSON_UNQUOTE(JSON_EXTRACT(payment_totals, ''$.cash'')) AS DECIMAL(12,2)) FROM cashier_shifts WHERE payment_totals IS NOT NULL AND JSON_EXTRACT(payment_totals, ''$.cash'') IS NOT NULL ON DUPLICATE KEY UPDATE amount=VALUES(amount)', 'DO 0');
PREPARE rm_stmt FROM @rm_sql; EXECUTE rm_stmt; DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='cashier_shifts' AND column_name='payment_totals'), 'INSERT INTO cashier_shift_payment_totals (shift_id,payment_type,amount) SELECT shift_id, ''card'', CAST(JSON_UNQUOTE(JSON_EXTRACT(payment_totals, ''$.card'')) AS DECIMAL(12,2)) FROM cashier_shifts WHERE payment_totals IS NOT NULL AND JSON_EXTRACT(payment_totals, ''$.card'') IS NOT NULL ON DUPLICATE KEY UPDATE amount=VALUES(amount)', 'DO 0');
PREPARE rm_stmt FROM @rm_sql; EXECUTE rm_stmt; DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='cashier_shifts' AND column_name='payment_totals'), 'INSERT INTO cashier_shift_payment_totals (shift_id,payment_type,amount) SELECT shift_id, ''ewallet'', CAST(JSON_UNQUOTE(JSON_EXTRACT(payment_totals, ''$.ewallet'')) AS DECIMAL(12,2)) FROM cashier_shifts WHERE payment_totals IS NOT NULL AND JSON_EXTRACT(payment_totals, ''$.ewallet'') IS NOT NULL ON DUPLICATE KEY UPDATE amount=VALUES(amount)', 'DO 0');
PREPARE rm_stmt FROM @rm_sql; EXECUTE rm_stmt; DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='cashier_shifts' AND column_name='payment_totals'), 'ALTER TABLE cashier_shifts DROP COLUMN payment_totals', 'DO 0');
PREPARE rm_stmt FROM @rm_sql; EXECUTE rm_stmt; DEALLOCATE PREPARE rm_stmt;
INSERT INTO schema_migrations (migration_key,description) VALUES ('202611010006_normalize_shift_payment_totals','Store Cashier Shift payment totals as atomic payment-type rows') ON DUPLICATE KEY UPDATE description=VALUES(description);

CREATE TABLE IF NOT EXISTS `store_weekly_schedule` (
  `schedule_id` INT AUTO_INCREMENT PRIMARY KEY,
  `effective_date` DATE NOT NULL,
  `monday_open` TINYINT(1) NOT NULL DEFAULT 1,
  `tuesday_open` TINYINT(1) NOT NULL DEFAULT 1,
  `wednesday_open` TINYINT(1) NOT NULL DEFAULT 1,
  `thursday_open` TINYINT(1) NOT NULL DEFAULT 1,
  `friday_open` TINYINT(1) NOT NULL DEFAULT 1,
  `saturday_open` TINYINT(1) NOT NULL DEFAULT 0,
  `sunday_open` TINYINT(1) NOT NULL DEFAULT 0,
  `recorded_by` INT DEFAULT NULL,
  `source` VARCHAR(50) NOT NULL DEFAULT 'manual',
  `recorded_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT `fk_store_weekly_schedule_user` FOREIGN KEY (`recorded_by`) REFERENCES `users` (`user_id`) ON DELETE SET NULL,
  INDEX `idx_store_weekly_schedule_history` (`effective_date`, `recorded_at` DESC)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='store_calendar' AND column_name='source'), 'ALTER TABLE `store_calendar` ADD COLUMN `source` VARCHAR(50) NOT NULL DEFAULT ''manual'' AFTER `recorded_by`', 'DO 0');
PREPARE rm_stmt FROM @rm_sql; EXECUTE rm_stmt; DEALLOCATE PREPARE rm_stmt;

INSERT INTO schema_migrations (migration_key,description) VALUES ('202611020001_store_weekly_schedule','Configurable weekly store schedule revisions with effective dates') ON DUPLICATE KEY UPDATE description=VALUES(description);

ALTER TABLE `workspace_guidance` MODIFY COLUMN `status` ENUM('skipped','deferred','completed') NULL DEFAULT NULL;
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='workspace_guidance' AND column_name='active_topic'), 'ALTER TABLE `workspace_guidance` ADD COLUMN `active_topic` VARCHAR(60) NULL DEFAULT NULL AFTER `status`', 'DO 0');
PREPARE rm_stmt FROM @rm_sql; EXECUTE rm_stmt; DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='workspace_guidance' AND column_name='active_step'), 'ALTER TABLE `workspace_guidance` ADD COLUMN `active_step` INT NOT NULL DEFAULT 0 AFTER `active_topic`', 'DO 0');
PREPARE rm_stmt FROM @rm_sql; EXECUTE rm_stmt; DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='workspace_guidance' AND column_name='completed_topics'), 'ALTER TABLE `workspace_guidance` ADD COLUMN `completed_topics` TEXT NULL DEFAULT NULL AFTER `active_step`', 'DO 0');
PREPARE rm_stmt FROM @rm_sql; EXECUTE rm_stmt; DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='workspace_guidance' AND column_name='invitation_status'), 'ALTER TABLE `workspace_guidance` ADD COLUMN `invitation_status` VARCHAR(30) NULL DEFAULT NULL AFTER `completed_topics`', 'DO 0');
PREPARE rm_stmt FROM @rm_sql; EXECUTE rm_stmt; DEALLOCATE PREPARE rm_stmt;

INSERT INTO schema_migrations (migration_key,description) VALUES ('202611020002_workspace_walkthrough_progress','Persist interactive walkthrough progress per staff account and Workspace') ON DUPLICATE KEY UPDATE description=VALUES(description);

SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='notifications' AND column_name='resolved_at'), 'ALTER TABLE `notifications` ADD COLUMN `resolved_at` DATETIME NULL', 'DO 0');
PREPARE rm_stmt FROM @rm_sql; EXECUTE rm_stmt; DEALLOCATE PREPARE rm_stmt;
INSERT INTO schema_migrations (migration_key,description) VALUES ('202611030001_notification_resolution','Retain resolution for each notification occurrence (#420)') ON DUPLICATE KEY UPDATE description=VALUES(description);

-- 202611100001_backup_keyring_and_history: repair backup history metadata and
-- record per-account recovery-key acknowledgements.
INSERT INTO schema_migrations (migration_key,description) VALUES ('202611100001_backup_keyring_and_history','Repair backup history metadata and record per-account recovery-key acknowledgements') ON DUPLICATE KEY UPDATE description=VALUES(description);

-- 202611100001_fiscal_period_scheduling: reserve future Fiscal Periods without accepting transactions.
ALTER TABLE `fiscal_periods` MODIFY COLUMN `status` ENUM('scheduled','open','closed','locked') NULL DEFAULT 'open';
INSERT INTO schema_migrations (migration_key,description) VALUES ('202611100001_fiscal_period_scheduling','Allow scheduled future Fiscal Periods and opt-in automatic rollover') ON DUPLICATE KEY UPDATE description=VALUES(description);

-- 202611100002_scheduled_backup_settings: seed Sunday 23:00 Scheduled Backup
-- schedule, Backup Destination, and last-run state.
INSERT IGNORE INTO platform_settings (setting_key, setting_value) VALUES ('backup_schedule_weekday', '0');
INSERT IGNORE INTO platform_settings (setting_key, setting_value) VALUES ('backup_schedule_time', '23:00');
INSERT IGNORE INTO platform_settings (setting_key, setting_value) VALUES ('backup_destination_path', '');
INSERT IGNORE INTO platform_settings (setting_key, setting_value) VALUES ('backup_schedule_last_success_at', '');
INSERT IGNORE INTO platform_settings (setting_key, setting_value) VALUES ('backup_schedule_last_attempt_at', '');
INSERT IGNORE INTO platform_settings (setting_key, setting_value) VALUES ('backup_schedule_last_outcome', '');
INSERT IGNORE INTO platform_settings (setting_key, setting_value) VALUES ('backup_schedule_last_message', '');
INSERT IGNORE INTO platform_settings (setting_key, setting_value) VALUES ('backup_schedule_last_backup_id', '');
INSERT IGNORE INTO platform_settings (setting_key, setting_value) VALUES ('backup_schedule_catchup_checked_at', '');
INSERT INTO schema_migrations (migration_key,description) VALUES ('202611100002_scheduled_backup_settings','Seed the Sunday 23:00 Scheduled Backup schedule, Backup Destination, and last-run state') ON DUPLICATE KEY UPDATE description=VALUES(description);

-- 202611020001_ml_jobs_evidence_cutoff: add logical work deduplication columns.
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='ml_jobs' AND column_name='evidence_cutoff'), 'ALTER TABLE `ml_jobs` ADD COLUMN `evidence_cutoff` VARCHAR(20) NULL AFTER `requester_id`', 'DO 0');
PREPARE rm_stmt FROM @rm_sql; EXECUTE rm_stmt; DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='ml_jobs' AND column_name='model_version'), 'ALTER TABLE `ml_jobs` ADD COLUMN `model_version` VARCHAR(50) NULL AFTER `evidence_cutoff`', 'DO 0');
PREPARE rm_stmt FROM @rm_sql; EXECUTE rm_stmt; DEALLOCATE PREPARE rm_stmt;
INSERT INTO schema_migrations (migration_key,description) VALUES ('202611020001_ml_jobs_evidence_cutoff','Add evidence_cutoff and model_version columns to ml_jobs for logical work deduplication') ON DUPLICATE KEY UPDATE description=VALUES(description);

-- 202611020003_forecasting_schedule_policy_defaults: correct the legacy 23:00 default.
UPDATE ml_settings SET setting_value = '01:00' WHERE setting_key = 'schedule_daily_forecast_time' AND setting_value = '23:00' AND updated_by IS NULL;
INSERT IGNORE INTO ml_settings (setting_key, setting_value) VALUES ('schedule_daily_forecast_time', '01:00');
INSERT INTO schema_migrations (migration_key,description) VALUES ('202611020003_forecasting_schedule_policy_defaults','Correct conflicting 23:00 forecasting schedule default to accepted 01:00 policy') ON DUPLICATE KEY UPDATE description=VALUES(description);

-- 202611030002_retire_recovery_account_page: point saved warnings at Protected Audit Records.
UPDATE notifications
   SET attention_destination = 'components/system_administrator/audit_logs.php'
 WHERE attention_destination = 'components/system_administrator/recovery_account.php';
INSERT INTO schema_migrations (migration_key,description) VALUES ('202611030002_retire_recovery_account_page','Point saved Recovery Account warnings to Protected Audit Records') ON DUPLICATE KEY UPDATE description=VALUES(description);

-- 202611090001_super_admin_single_workspace: keep Super Administrators on platform governance only.
DELETE store_role FROM user_roles store_role
  JOIN user_roles super_role ON super_role.user_id = store_role.user_id
  JOIN roles super_definition ON super_definition.role_id = super_role.role_id AND super_definition.role_name = 'super_admin'
  JOIN roles store_definition ON store_definition.role_id = store_role.role_id AND store_definition.role_name <> 'super_admin';
UPDATE user_roles super_role
  JOIN roles super_definition ON super_definition.role_id = super_role.role_id AND super_definition.role_name = 'super_admin'
   SET super_role.is_primary = 1;
UPDATE users account
  JOIN user_roles super_role ON super_role.user_id = account.user_id
  JOIN roles super_definition ON super_definition.role_id = super_role.role_id AND super_definition.role_name = 'super_admin'
   SET account.role_id = super_definition.role_id;
INSERT INTO schema_migrations (migration_key,description) VALUES ('202611090001_super_admin_single_workspace','Keep the Super Administrator account on platform governance only') ON DUPLICATE KEY UPDATE description=VALUES(description);

-- Explicit Product eligibility: existing stock remains ineligible.
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='products' AND column_name='supplier_pullout_eligible'), 'ALTER TABLE `products` ADD COLUMN `supplier_pullout_eligible` TINYINT(1) NOT NULL DEFAULT 0', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
INSERT INTO schema_migrations (migration_key,description) VALUES ('202611120001_supplier_pullout_eligibility','Explicit Product eligibility for Supplier Pullouts, default off') ON DUPLICATE KEY UPDATE description=VALUES(description);

UPDATE notifications n
JOIN product_batches pb ON pb.batch_id = n.reference_id
JOIN products p ON p.product_id = pb.product_id
SET n.title = CONCAT(IF(n.type = 'expired_stock', 'Expired Stock Alert: ', 'Expiry Alert: '), p.product_name),
    n.attention_destination = CONCAT('components/', IF(n.workspace = 'admin', 'administrator', 'inventory_management'), '/stock_issues.php')
WHERE p.supplier_pullout_eligible = 0
  AND (n.reference_type = 'product_batch' OR n.reference_type LIKE 'product_batch_expiry_%')
  AND n.type IN ('expiring_stock', 'expired_stock', 'system');

-- 202611130001_user_last_workspace: Resume each account in its last-used workspace.
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='users' AND column_name='last_workspace_role'), 'ALTER TABLE `users` ADD COLUMN `last_workspace_role` VARCHAR(32) NULL AFTER `theme_preference`', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
INSERT INTO schema_migrations (migration_key,description) VALUES ('202611130001_user_last_workspace','Remember each user account’s last-used workspace') ON DUPLICATE KEY UPDATE description=VALUES(description);

-- 202611180001_receiving_allocations: Preserve allocation modes and cost provenance.
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='stock_receiving' AND column_name='quantity_mode'), 'ALTER TABLE `stock_receiving` ADD COLUMN `quantity_mode` VARCHAR(20) NULL', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='stock_receiving' AND column_name='cost_source'), 'ALTER TABLE `stock_receiving` ADD COLUMN `cost_source` VARCHAR(20) NULL', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='stock_receiving' AND column_name='current_product_cost'), 'ALTER TABLE `stock_receiving` ADD COLUMN `current_product_cost` DECIMAL(10,2) NULL', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
INSERT INTO schema_migrations (migration_key,description) VALUES ('202611180001_receiving_allocations','Preserve receiving allocation modes, cost provenance and current-cost choices') ON DUPLICATE KEY UPDATE description=VALUES(description);

-- 202611180002_receiving_cost_basis: Preserve the original amount without rewriting legacy rows.
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='stock_receiving' AND column_name='entered_cost'), 'ALTER TABLE `stock_receiving` ADD COLUMN `entered_cost` DECIMAL(10,2) NULL', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='stock_receiving' AND column_name='cost_basis'), 'ALTER TABLE `stock_receiving` ADD COLUMN `cost_basis` VARCHAR(20) NULL', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='stock_receiving' AND column_name='cost_units_used'), 'ALTER TABLE `stock_receiving` ADD COLUMN `cost_units_used` INT NULL', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
INSERT INTO schema_migrations (migration_key,description) VALUES ('202611180002_receiving_cost_basis','Preserve the entered purchase amount and its receiving cost conversion') ON DUPLICATE KEY UPDATE description=VALUES(description);

-- 202611180003_product_sku_provenance: leave origin unknown for existing SKUs.
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='products' AND column_name='sku_follows_barcode'), 'ALTER TABLE `products` ADD COLUMN `sku_follows_barcode` TINYINT(1) NULL DEFAULT NULL', 'DO 0');
PREPARE rm_stmt FROM @rm_sql; EXECUTE rm_stmt; DEALLOCATE PREPARE rm_stmt;
INSERT INTO schema_migrations (migration_key,description) VALUES ('202611180003_product_sku_provenance','Record whether a Product SKU follows its Individual Item barcode') ON DUPLICATE KEY UPDATE description=VALUES(description);

-- 202611180004_product_declared_size: Store package label size alongside operational units.
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='products' AND column_name='declared_size'), 'ALTER TABLE `products` ADD COLUMN `declared_size` VARCHAR(100) NULL DEFAULT NULL', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
INSERT INTO schema_migrations (migration_key,description) VALUES ('202611180004_product_declared_size','Store the size printed on the Individual Item separately from operational units') ON DUPLICATE KEY UPDATE description=VALUES(description);

-- 202611180005_product_image_source: keep attribution for Open Food Facts Product photos.
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='products' AND column_name='product_image_source'), 'ALTER TABLE `products` ADD COLUMN `product_image_source` VARCHAR(255) NULL DEFAULT NULL', 'DO 0');
PREPARE rm_product_image_source FROM @rm_sql;
EXECUTE rm_product_image_source;
DEALLOCATE PREPARE rm_product_image_source;
INSERT INTO schema_migrations (migration_key,description) VALUES ('202611180005_product_image_source','Keep attribution for saved Open Food Facts Product photos') ON DUPLICATE KEY UPDATE description=VALUES(description);

-- 202611250001_notification_dismissal: preserve notification history when staff dismiss it.
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='notifications' AND column_name='dismissed_at'), 'ALTER TABLE `notifications` ADD COLUMN `dismissed_at` DATETIME(6) NULL', 'DO 0');
PREPARE rm_stmt FROM @rm_sql;
EXECUTE rm_stmt;
DEALLOCATE PREPARE rm_stmt;
INSERT INTO schema_migrations (migration_key,description) VALUES ('202611250001_notification_dismissal','Track dismissal of read notifications') ON DUPLICATE KEY UPDATE description=VALUES(description);

CREATE TABLE IF NOT EXISTS `refund_return_condition_corrections` (
  `correction_id` INT AUTO_INCREMENT PRIMARY KEY,
  `refund_item_id` INT NOT NULL,
  `previous_condition` VARCHAR(30) NOT NULL,
  `new_condition` VARCHAR(30) NOT NULL,
  `quantity` INT NOT NULL,
  `selling_form` VARCHAR(20) NOT NULL,
  `pack_size` INT NULL,
  `reason` VARCHAR(255) NOT NULL,
  `actor_id` INT NOT NULL,
  `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  `stock_movement_id` INT NOT NULL,
  `request_token` VARCHAR(64) NOT NULL UNIQUE,
  `version` INT NOT NULL,
  UNIQUE (`refund_item_id`, `version`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 202611250002_gcash_cashier_recording: preserve existing records and their historical approvals.
ALTER TABLE gcash_funding_movements MODIFY authorized_by INT NULL;
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='gcash_transactions' AND column_name='customer_name'), 'ALTER TABLE `gcash_transactions` ADD COLUMN `customer_name` VARCHAR(100) NULL', 'DO 0');
PREPARE rm_stmt FROM @rm_sql; EXECUTE rm_stmt; DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='gcash_transactions' AND column_name='customer_gcash_number'), 'ALTER TABLE `gcash_transactions` ADD COLUMN `customer_gcash_number` VARCHAR(11) NULL', 'DO 0');
PREPARE rm_stmt FROM @rm_sql; EXECUTE rm_stmt; DEALLOCATE PREPARE rm_stmt;
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='gcash_service_sessions' AND column_name='wallet_number'), 'ALTER TABLE `gcash_service_sessions` ADD COLUMN `wallet_number` VARCHAR(11) NULL', 'DO 0');
PREPARE rm_stmt FROM @rm_sql; EXECUTE rm_stmt; DEALLOCATE PREPARE rm_stmt;
INSERT INTO schema_migrations (migration_key,description) VALUES ('202611250002_gcash_cashier_recording','Retain GCash customer and wallet details and allow direct service funding records') ON DUPLICATE KEY UPDATE description=VALUES(description);

-- 202612040001_training_checkpoints: persist model training progress per job.
SET @rm_sql = IF(NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='ml_jobs' AND column_name='training_checkpoints'), 'ALTER TABLE `ml_jobs` ADD COLUMN `training_checkpoints` TINYINT UNSIGNED NULL', 'DO 0');
PREPARE rm_stmt FROM @rm_sql; EXECUTE rm_stmt; DEALLOCATE PREPARE rm_stmt;
INSERT INTO schema_migrations (migration_key,description) VALUES ('202612040001_training_checkpoints','Track completed model training checkpoints') ON DUPLICATE KEY UPDATE description=VALUES(description);
