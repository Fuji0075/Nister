<?php

require_once __DIR__ . '/db.php';

function ensure_alert_tables(PDO $pdo): void
{
    static $checked = false;

    if ($checked) {
        return;
    }

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS alert_settings (
            id TINYINT UNSIGNED PRIMARY KEY,
            is_enabled TINYINT(1) NOT NULL DEFAULT 0,
            email_to VARCHAR(255) NULL,
            line_webhook_url VARCHAR(255) NULL,
            line_token VARCHAR(255) NULL,
            return_reminders_enabled TINYINT(1) NOT NULL DEFAULT 0,
            cooldown_minutes INT UNSIGNED NOT NULL DEFAULT 60,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    if (!column_exists($pdo, 'alert_settings', 'return_reminders_enabled')) {
        $pdo->exec("ALTER TABLE alert_settings ADD COLUMN return_reminders_enabled TINYINT(1) NOT NULL DEFAULT 0 AFTER line_token");
    }

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS low_stock_alert_state (
            product_id INT UNSIGNED PRIMARY KEY,
            last_sent_at DATETIME NOT NULL,
            last_qty DECIMAL(12,2) NOT NULL,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            CONSTRAINT fk_low_stock_alert_product FOREIGN KEY (product_id) REFERENCES products(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    $pdo->exec("INSERT IGNORE INTO alert_settings (id, is_enabled, cooldown_minutes) VALUES (1, 0, 60)");

    $checked = true;
}

function get_alert_settings(PDO $pdo): array
{
    ensure_alert_tables($pdo);

    $row = $pdo->query('SELECT * FROM alert_settings WHERE id = 1')->fetch();
    if (!$row) {
        return [
            'id' => 1,
            'is_enabled' => 0,
            'email_to' => null,
            'line_webhook_url' => null,
            'line_token' => null,
            'return_reminders_enabled' => 0,
            'cooldown_minutes' => 60,
        ];
    }

    return $row;
}

function update_alert_settings(PDO $pdo, array $settings): void
{
    ensure_alert_tables($pdo);

    $stmt = $pdo->prepare('
        UPDATE alert_settings
        SET is_enabled = :is_enabled,
            email_to = :email_to,
            line_webhook_url = :line_webhook_url,
            line_token = :line_token,
            return_reminders_enabled = :return_reminders_enabled,
            cooldown_minutes = :cooldown_minutes
        WHERE id = 1
    ');
    $stmt->execute([
        'is_enabled' => !empty($settings['is_enabled']) ? 1 : 0,
        'email_to' => $settings['email_to'] !== '' ? $settings['email_to'] : null,
        'line_webhook_url' => $settings['line_webhook_url'] !== '' ? $settings['line_webhook_url'] : null,
        'line_token' => $settings['line_token'] !== '' ? $settings['line_token'] : null,
        'return_reminders_enabled' => !empty($settings['return_reminders_enabled']) ? 1 : 0,
        'cooldown_minutes' => max(1, (int) ($settings['cooldown_minutes'] ?? 60)),
    ]);
}

function set_alert_enabled(PDO $pdo, bool $enabled): void
{
    ensure_alert_tables($pdo);

    $stmt = $pdo->prepare('UPDATE alert_settings SET is_enabled = :is_enabled WHERE id = 1');
    $stmt->execute(['is_enabled' => $enabled ? 1 : 0]);
}

function fetch_low_stock_items(PDO $pdo): array
{
    $sql = '
        SELECT
            p.id,
            p.sku,
            COALESCE(NULLIF(p.barcode, ""), p.sku) AS barcode,
            p.name,
            p.unit,
            p.reorder_level,
            COALESCE(SUM(CASE WHEN sm.movement_type = "IN" THEN sm.qty ELSE -sm.qty END), 0) AS current_stock
        FROM products p
        LEFT JOIN stock_movements sm ON sm.product_id = p.id
        WHERE p.is_active = 1
        GROUP BY p.id, p.sku, p.barcode, p.name, p.unit, p.reorder_level
        HAVING current_stock <= p.reorder_level
        ORDER BY current_stock ASC
    ';

    return $pdo->query($sql)->fetchAll();
}

function send_line_alert(array $settings, string $message): bool
{
    $webhook = trim((string) ($settings['line_webhook_url'] ?? ''));
    $token = trim((string) ($settings['line_token'] ?? ''));

    if ($webhook === '' && $token === '') {
        return false;
    }

    if (!function_exists('curl_init')) {
        return false;
    }

    if ($webhook !== '') {
        $payload = json_encode(['text' => $message], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($payload === false) {
            return false;
        }

        $ch = curl_init($webhook);
        if ($ch === false) {
            return false;
        }

        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            CURLOPT_POSTFIELDS => $payload,
            CURLOPT_TIMEOUT => 10,
        ]);
        curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        return $status >= 200 && $status < 300;
    }

    $payload = http_build_query(['message' => $message], '', '&');
    $ch = curl_init('https://notify-api.line.me/api/notify');
    if ($ch === false) {
        return false;
    }

    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => [
            'Authorization: Bearer ' . $token,
            'Content-Type: application/x-www-form-urlencoded',
        ],
        CURLOPT_POSTFIELDS => $payload,
        CURLOPT_TIMEOUT => 10,
    ]);
    curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    return $status >= 200 && $status < 300;
}

function send_email_alert(array $settings, string $subject, string $message): bool
{
    $to = trim((string) ($settings['email_to'] ?? ''));
    if ($to === '') {
        return false;
    }

    $headers = [
        'MIME-Version: 1.0',
        'Content-Type: text/plain; charset=UTF-8',
        'From: noreply@localhost',
    ];

    return mail($to, $subject, $message, implode("\r\n", $headers));
}

function trigger_low_stock_alerts(PDO $pdo): void
{
    ensure_alert_tables($pdo);

    $settings = get_alert_settings($pdo);
    if ((int) $settings['is_enabled'] !== 1) {
        return;
    }

    $lowItems = fetch_low_stock_items($pdo);
    $cooldown = max(1, (int) ($settings['cooldown_minutes'] ?? 60));
    $now = new DateTimeImmutable('now');

    $stateRows = $pdo->query('SELECT product_id, last_sent_at, last_qty FROM low_stock_alert_state')->fetchAll();
    $stateMap = [];
    foreach ($stateRows as $row) {
        $stateMap[(int) $row['product_id']] = $row;
    }

    $currentLowIds = [];
    $notifyItems = [];

    foreach ($lowItems as $item) {
        $productId = (int) $item['id'];
        $currentLowIds[] = $productId;

        $shouldNotify = false;
        if (!isset($stateMap[$productId])) {
            $shouldNotify = true;
        } else {
            $state = $stateMap[$productId];
            $lastSent = new DateTimeImmutable((string) $state['last_sent_at']);
            $elapsedMinutes = ($now->getTimestamp() - $lastSent->getTimestamp()) / 60;
            $lastQty = (float) $state['last_qty'];
            $currentQty = (float) $item['current_stock'];

            if ($elapsedMinutes >= $cooldown) {
                $shouldNotify = true;
            } elseif (abs($currentQty - $lastQty) >= 0.01 && $elapsedMinutes >= 3) {
                $shouldNotify = true;
            }
        }

        if ($shouldNotify) {
            $notifyItems[] = $item;
        }
    }

    if ($currentLowIds) {
        $placeholders = implode(',', array_fill(0, count($currentLowIds), '?'));
        $stmt = $pdo->prepare("DELETE FROM low_stock_alert_state WHERE product_id NOT IN ({$placeholders})");
        $stmt->execute($currentLowIds);
    } else {
        $pdo->exec('DELETE FROM low_stock_alert_state');
        return;
    }

    if (!$notifyItems) {
        return;
    }

    $lines = [];
    foreach ($notifyItems as $item) {
        $lines[] = sprintf(
            '- %s [%s] คงเหลือ %.2f <= จุดสั่งซื้อ %.2f %s',
            $item['name'],
            $item['barcode'],
            (float) $item['current_stock'],
            (float) $item['reorder_level'],
            $item['unit']
        );
    }

    $message = "แจ้งเตือนสต็อกต่ำ (" . date('Y-m-d H:i:s') . ")\n" . implode("\n", $lines);
    $subject = 'แจ้งเตือนสต็อกต่ำ - ' . APP_NAME;

    $lineOk = send_line_alert($settings, $message);
    $emailOk = send_email_alert($settings, $subject, $message);

    if (!$lineOk && !$emailOk) {
        return;
    }

    $upsert = $pdo->prepare("
        INSERT INTO low_stock_alert_state (product_id, last_sent_at, last_qty)
        VALUES (:product_id, :last_sent_at, :last_qty)
        ON DUPLICATE KEY UPDATE
            last_sent_at = VALUES(last_sent_at),
            last_qty = VALUES(last_qty)
    ");
    foreach ($notifyItems as $item) {
        $upsert->execute([
            'product_id' => (int) $item['id'],
            'last_sent_at' => $now->format('Y-m-d H:i:s'),
            'last_qty' => (float) $item['current_stock'],
        ]);
    }
}

function send_test_alert(PDO $pdo): bool
{
    ensure_alert_tables($pdo);
    $settings = get_alert_settings($pdo);
    $message = 'ข้อความทดสอบจาก ' . APP_NAME . ' เวลา ' . date('Y-m-d H:i:s');

    $lineOk = send_line_alert($settings, $message);
    $emailOk = send_email_alert($settings, 'แจ้งเตือนทดสอบ - ' . APP_NAME, $message);

    return $lineOk || $emailOk;
}
