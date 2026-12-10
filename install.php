<?php


require_once __DIR__ . '/config.php';
require_once __DIR__ . '/lib/helpers.php';
require_once __DIR__ . '/lib/db.php';
require_once __DIR__ . '/lib/alerts.php';

$pageTitle = 'ติดตั้งระบบ';
$error = null;
$success = null;
$alreadyInstalled = is_installed();

if (request_method_is_post() && !$alreadyInstalled) {
    verify_csrf_or_die();

    try {
        $server = db_server();
        $dbName = str_replace('`', '', DB_NAME);
        $server->exec("CREATE DATABASE IF NOT EXISTS `{$dbName}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
        $server->exec("ALTER DATABASE `{$dbName}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");

        $pdo = db();
        $statements = [
            "CREATE TABLE IF NOT EXISTS users (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                username VARCHAR(50) NOT NULL UNIQUE,
                password_hash VARCHAR(255) NOT NULL,
                full_name VARCHAR(100) NOT NULL,
                profile_image VARCHAR(255) NULL,
                role ENUM('admin', 'staff', 'customer') NOT NULL DEFAULT 'customer',
                is_active TINYINT(1) NOT NULL DEFAULT 1,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
            "CREATE TABLE IF NOT EXISTS categories (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                name VARCHAR(100) NOT NULL UNIQUE,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
            "CREATE TABLE IF NOT EXISTS products (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                sku VARCHAR(50) NOT NULL UNIQUE,
                barcode VARCHAR(80) NULL,
                default_lot_no VARCHAR(80) NULL,
                name VARCHAR(150) NOT NULL,
                image_path VARCHAR(255) NULL,
                category_id INT UNSIGNED NULL,
                unit VARCHAR(30) NOT NULL DEFAULT 'pcs',
                cost_price DECIMAL(12,2) NOT NULL DEFAULT 0,
                selling_price DECIMAL(12,2) NOT NULL DEFAULT 0,
                reorder_level DECIMAL(12,2) NOT NULL DEFAULT 0,
                is_active TINYINT(1) NOT NULL DEFAULT 1,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                INDEX idx_products_category_id (category_id),
                UNIQUE KEY uniq_products_barcode (barcode),
                CONSTRAINT fk_products_category FOREIGN KEY (category_id) REFERENCES categories(id) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
            "CREATE TABLE IF NOT EXISTS stock_movements (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                product_id INT UNSIGNED NOT NULL,
                movement_type ENUM('IN', 'OUT') NOT NULL,
                qty DECIMAL(12,2) NOT NULL,
                qty_input DECIMAL(12,2) NULL,
                unit_name VARCHAR(30) NULL,
                unit_factor DECIMAL(12,4) NOT NULL DEFAULT 1,
                movement_date DATETIME NOT NULL,
                reference_no VARCHAR(80) NULL,
                note VARCHAR(255) NULL,
                lot_no VARCHAR(80) NULL,
                expiry_date DATE NULL,
                created_by INT UNSIGNED NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_stock_product_id (product_id),
                INDEX idx_stock_movement_date (movement_date),
                INDEX idx_stock_movement_type (movement_type),
                INDEX idx_stock_created_by (created_by),
                INDEX idx_stock_lot_no (lot_no),
                INDEX idx_stock_expiry_date (expiry_date),
                CONSTRAINT fk_stock_product FOREIGN KEY (product_id) REFERENCES products(id) ON DELETE CASCADE,
                CONSTRAINT fk_stock_user FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
            "CREATE TABLE IF NOT EXISTS product_units (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                product_id INT UNSIGNED NOT NULL,
                unit_name VARCHAR(30) NOT NULL,
                factor_to_base DECIMAL(12,4) NOT NULL,
                is_base TINYINT(1) NOT NULL DEFAULT 0,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY uniq_product_unit_name (product_id, unit_name),
                INDEX idx_product_units_product (product_id),
                CONSTRAINT fk_product_units_product FOREIGN KEY (product_id) REFERENCES products(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
            "CREATE TABLE IF NOT EXISTS admin_logs (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                admin_user_id INT UNSIGNED NULL,
                action VARCHAR(80) NOT NULL,
                target_type VARCHAR(80) NULL,
                target_id INT UNSIGNED NULL,
                details TEXT NULL,
                ip_address VARCHAR(45) NULL,
                user_agent VARCHAR(255) NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_admin_logs_admin_user_id (admin_user_id),
                INDEX idx_admin_logs_action (action),
                INDEX idx_admin_logs_created_at (created_at),
                CONSTRAINT fk_admin_logs_user FOREIGN KEY (admin_user_id) REFERENCES users(id) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        ];

        foreach ($statements as $sql) {
            $pdo->exec($sql);
        }

        ensure_product_image_column($pdo);
        ensure_user_profile_image_column($pdo);
        ensure_user_role_extensions($pdo);
        ensure_product_barcode_column($pdo);
        ensure_product_default_lot_column($pdo);
        ensure_stock_movement_extensions($pdo);
        ensure_product_units_table($pdo);
        ensure_alert_tables($pdo);

        $pdo->beginTransaction();

        $stmt = $pdo->query('SELECT COUNT(*) FROM users');
        $userCount = (int) $stmt->fetchColumn();
        if ($userCount === 0) {
            $insertUser = $pdo->prepare('INSERT INTO users (username, password_hash, full_name, role, is_active) VALUES (:username, :password_hash, :full_name, :role, 1)');
            $insertUser->execute([
                'username' => 'admin',
                'password_hash' => password_hash('admin123', PASSWORD_DEFAULT),
                'full_name' => 'ผู้ดูแลระบบ',
                'role' => 'admin',
            ]);
        }

        ensure_digital_signage_categories($pdo);

        $pdo->commit();

        $success = 'ติดตั้งระบบเรียบร้อย เข้าสู่ระบบด้วยชื่อผู้ใช้: admin และรหัสผ่าน: admin123';
        $alreadyInstalled = true;
    } catch (Throwable $e) {
        if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $error = 'ติดตั้งไม่สำเร็จ: ' . $e->getMessage();
    }
}

require_once __DIR__ . '/templates/header.php';
?>
<section class="panel narrow">
    <h1><?= h(APP_NAME) ?> — ระบบจัดการสต็อก</h1>
    <p>หน้านี้จะสร้างฐานข้อมูลและตารางที่จำเป็นให้อัตโนมัติ</p>

    <?php if ($error): ?>
        <div class="alert alert-error"><?= h($error) ?></div>
    <?php endif; ?>

    <?php if ($success): ?>
        <div class="alert alert-success"><?= h($success) ?></div>
    <?php endif; ?>

    <?php if ($alreadyInstalled): ?>
        <div class="card">
            <p>ติดตั้งระบบแล้ว</p>
            <a class="btn" href="login.php">ไปหน้าเข้าสู่ระบบ</a>
        </div>
    <?php else: ?>
        <form method="post" class="stack">
            <?= csrf_field() ?>
            <button class="btn" type="submit">ติดตั้งตอนนี้</button>
        </form>
    <?php endif; ?>
</section>
<?php require_once __DIR__ . '/templates/footer.php';
