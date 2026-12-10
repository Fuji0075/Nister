<?php

require_once __DIR__ . '/db.php';

function ensure_admin_logs_table(PDO $pdo): void
{
    static $checked = false;

    if ($checked) {
        return;
    }

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS admin_logs (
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
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    $checked = true;
}

function log_admin_action(string $action, ?string $targetType = null, ?int $targetId = null, array $details = []): void
{
    try {
        $user = $_SESSION['user'] ?? null;
        if (!is_array($user) || ($user['role'] ?? '') !== 'admin') {
            return;
        }

        $pdo = db();
        ensure_admin_logs_table($pdo);

        $payload = $details ? json_encode($details, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null;
        if ($payload === false) {
            $payload = null;
        }

        $stmt = $pdo->prepare('
            INSERT INTO admin_logs (admin_user_id, action, target_type, target_id, details, ip_address, user_agent)
            VALUES (:admin_user_id, :action, :target_type, :target_id, :details, :ip_address, :user_agent)
        ');
        $stmt->execute([
            'admin_user_id' => (int) $user['id'],
            'action' => $action,
            'target_type' => $targetType,
            'target_id' => $targetId,
            'details' => $payload,
            'ip_address' => (string) ($_SERVER['REMOTE_ADDR'] ?? ''),
            'user_agent' => substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255),
        ]);
    } catch (Throwable $e) {
        // Do not block business flow when audit logging fails.
    }
}

