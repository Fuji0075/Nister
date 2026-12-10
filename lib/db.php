
<?php

require_once __DIR__ . '/../config.php';

function db_server(): PDO
{
    static $pdo = null;

    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $dsn = sprintf(
        'mysql:host=%s;port=%s;charset=utf8mb4',
        DB_HOST,
        DB_PORT
    );

    $options = [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
        \Pdo\Mysql::ATTR_INIT_COMMAND => 'SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci',
    ];

    $pdo = new PDO($dsn, DB_USER, DB_PASS, $options);

    return $pdo;
}

function db(): PDO
{
    static $pdo = null;

    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $dsn = sprintf(
        'mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
        DB_HOST,
        DB_PORT,
        DB_NAME
    );

    $options = [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
        \Pdo\Mysql::ATTR_INIT_COMMAND => 'SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci',
    ];

    $pdo = new PDO($dsn, DB_USER, DB_PASS, $options);

    return $pdo;
}

function table_exists(PDO $pdo, string $table): bool
{
    $quoted = $pdo->quote($table);
    $stmt = $pdo->query("SHOW TABLES LIKE {$quoted}");

    return (bool) $stmt->fetch();
}

function column_exists(PDO $pdo, string $table, string $column): bool
{
    $quoted = $pdo->quote($column);
    $stmt = $pdo->query("SHOW COLUMNS FROM `{$table}` LIKE {$quoted}");

    return (bool) $stmt->fetch();
}

function index_exists(PDO $pdo, string $table, string $indexName): bool
{
    $quoted = $pdo->quote($indexName);
    $stmt = $pdo->query("SHOW INDEX FROM `{$table}` WHERE Key_name = {$quoted}");

    return (bool) $stmt->fetch();
}

function ensure_product_image_column(PDO $pdo): void
{
    static $checked = false;

    if ($checked || !table_exists($pdo, 'products')) {
        return;
    }

    if (!column_exists($pdo, 'products', 'image_path')) {
        $pdo->exec("ALTER TABLE products ADD COLUMN image_path VARCHAR(255) NULL AFTER name");
    }

    $checked = true;
}

function ensure_user_profile_image_column(PDO $pdo): void
{
    static $checked = false;

    if ($checked || !table_exists($pdo, 'users')) {
        return;
    }

    if (!column_exists($pdo, 'users', 'profile_image')) {
        $pdo->exec("ALTER TABLE users ADD COLUMN profile_image VARCHAR(255) NULL AFTER full_name");
    }

    $checked = true;
}

function ensure_user_role_extensions(PDO $pdo): void
{
    static $checked = false;

    if ($checked || !table_exists($pdo, 'users') || !column_exists($pdo, 'users', 'role')) {
        return;
    }

    $stmt = $pdo->query("SHOW COLUMNS FROM `users` LIKE 'role'");
    $row = $stmt ? $stmt->fetch() : null;
    $type = strtolower((string) ($row['Type'] ?? $row['type'] ?? ''));

    if ($type !== '' && strpos($type, "'customer'") === false) {
        $pdo->exec("ALTER TABLE users MODIFY COLUMN role ENUM('admin','staff','customer') NOT NULL DEFAULT 'customer'");
    }

    $checked = true;
}

function ensure_product_barcode_column(PDO $pdo): void
{
    static $checked = false;

    if ($checked || !table_exists($pdo, 'products')) {
        return;
    }

    if (!column_exists($pdo, 'products', 'barcode')) {
        $pdo->exec("ALTER TABLE products ADD COLUMN barcode VARCHAR(80) NULL AFTER sku");
    }

    $pdo->exec("
        UPDATE products p
        LEFT JOIN products p2 ON p2.barcode = p.sku AND p2.id <> p.id
        SET p.barcode = p.sku
        WHERE (p.barcode IS NULL OR p.barcode = '')
          AND p2.id IS NULL
    ");

    if (!index_exists($pdo, 'products', 'uniq_products_barcode')) {
        try {
            $pdo->exec("ALTER TABLE products ADD UNIQUE KEY uniq_products_barcode (barcode)");
        } catch (Throwable $e) {
            // Keep running even if old data prevents unique index creation.
        }
    }

    $checked = true;
}

function ensure_product_default_lot_column(PDO $pdo): void
{
    static $checked = false;

    if ($checked || !table_exists($pdo, 'products')) {
        return;
    }

    if (!column_exists($pdo, 'products', 'default_lot_no')) {
        $pdo->exec("ALTER TABLE products ADD COLUMN default_lot_no VARCHAR(80) NULL AFTER barcode");
    }

    $pdo->exec("UPDATE products SET default_lot_no = NULL WHERE default_lot_no = ''");

    $checked = true;
}

function ensure_stock_movement_extensions(PDO $pdo): void
{
    static $checked = false;

    if ($checked || !table_exists($pdo, 'stock_movements')) {
        return;
    }

    if (!column_exists($pdo, 'stock_movements', 'qty_input')) {
        $pdo->exec("ALTER TABLE stock_movements ADD COLUMN qty_input DECIMAL(12,2) NULL AFTER qty");
    }

    if (!column_exists($pdo, 'stock_movements', 'unit_name')) {
        $pdo->exec("ALTER TABLE stock_movements ADD COLUMN unit_name VARCHAR(30) NULL AFTER qty_input");
    }

    if (!column_exists($pdo, 'stock_movements', 'unit_factor')) {
        $pdo->exec("ALTER TABLE stock_movements ADD COLUMN unit_factor DECIMAL(12,4) NOT NULL DEFAULT 1 AFTER unit_name");
    }

    if (!column_exists($pdo, 'stock_movements', 'lot_no')) {
        $pdo->exec("ALTER TABLE stock_movements ADD COLUMN lot_no VARCHAR(80) NULL AFTER note");
    }

    if (!column_exists($pdo, 'stock_movements', 'expiry_date')) {
        $pdo->exec("ALTER TABLE stock_movements ADD COLUMN expiry_date DATE NULL AFTER lot_no");
    }

    if (!column_exists($pdo, 'stock_movements', 'borrower_name')) {
        $pdo->exec("ALTER TABLE stock_movements ADD COLUMN borrower_name VARCHAR(120) NULL AFTER expiry_date");
    }

    if (!column_exists($pdo, 'stock_movements', 'is_returnable')) {
        $pdo->exec("ALTER TABLE stock_movements ADD COLUMN is_returnable TINYINT(1) NOT NULL DEFAULT 0 AFTER borrower_name");
    }

    if (!column_exists($pdo, 'stock_movements', 'return_due_date')) {
        $pdo->exec("ALTER TABLE stock_movements ADD COLUMN return_due_date DATE NULL AFTER is_returnable");
    }

    if (!column_exists($pdo, 'stock_movements', 'returned_qty')) {
        $pdo->exec("ALTER TABLE stock_movements ADD COLUMN returned_qty DECIMAL(12,2) NOT NULL DEFAULT 0 AFTER return_due_date");
    }

    if (!column_exists($pdo, 'stock_movements', 'loan_slip_id')) {
        $pdo->exec("ALTER TABLE stock_movements ADD COLUMN loan_slip_id INT UNSIGNED NULL AFTER returned_qty");
    }

    if (!index_exists($pdo, 'stock_movements', 'idx_stock_lot_no')) {
        $pdo->exec("ALTER TABLE stock_movements ADD INDEX idx_stock_lot_no (lot_no)");
    }

    if (!index_exists($pdo, 'stock_movements', 'idx_stock_return_due')) {
        $pdo->exec("ALTER TABLE stock_movements ADD INDEX idx_stock_return_due (is_returnable, return_due_date)");
    }

    if (!index_exists($pdo, 'stock_movements', 'idx_stock_loan_slip')) {
        $pdo->exec("ALTER TABLE stock_movements ADD INDEX idx_stock_loan_slip (loan_slip_id)");
    }

    if (!index_exists($pdo, 'stock_movements', 'idx_stock_expiry_date')) {
        $pdo->exec("ALTER TABLE stock_movements ADD INDEX idx_stock_expiry_date (expiry_date)");
    }

    $pdo->exec("UPDATE stock_movements SET qty_input = qty WHERE qty_input IS NULL");
    $pdo->exec("UPDATE stock_movements SET unit_factor = 1 WHERE unit_factor IS NULL OR unit_factor <= 0");

    $checked = true;
}

function ensure_product_units_table(PDO $pdo): void
{
    static $checked = false;

    if ($checked || !table_exists($pdo, 'products')) {
        return;
    }

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS product_units (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            product_id INT UNSIGNED NOT NULL,
            unit_name VARCHAR(30) NOT NULL,
            factor_to_base DECIMAL(12,4) NOT NULL,
            is_base TINYINT(1) NOT NULL DEFAULT 0,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uniq_product_unit_name (product_id, unit_name),
            INDEX idx_product_units_product (product_id),
            CONSTRAINT fk_product_units_product FOREIGN KEY (product_id) REFERENCES products(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    // Ensure every product has at least its base unit (factor 1).
    $pdo->exec("
        INSERT IGNORE INTO product_units (product_id, unit_name, factor_to_base, is_base)
        SELECT p.id, p.unit, 1, 1
        FROM products p
        WHERE p.is_active = 1
          AND p.unit IS NOT NULL
          AND p.unit <> ''
    ");

    $checked = true;
}

function ensure_digital_signage_categories(PDO $pdo): void
{
    static $checked = false;

    if ($checked) {
        return;
    }

    $pdo->exec("
        INSERT IGNORE INTO categories (name)
        VALUES
            ('จอแสดงผล'),
            ('เครื่องเล่น/Controller'),
            ('ขาตั้งและขายึด'),
            ('สายและอุปกรณ์เชื่อมต่อ'),
            ('อะไหล่')
    ");

    $checked = true;
}

function is_installed(): bool
{
    try {
        $pdo = db();

        return table_exists($pdo, 'users');
    } catch (Throwable $e) {
        return false;
    }
}

function ensure_installed_or_redirect(): void
{
    if (!is_installed()) {
        header('Location: install.php');
        exit;
    }
}
