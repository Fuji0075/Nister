<?php

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/lib/db.php';
require_once __DIR__ . '/lib/alerts.php';
require_once __DIR__ . '/lib/returns.php';

try {
    $pdo = db();
    ensure_stock_movement_extensions($pdo);
    ensure_loan_slip_table($pdo);
    ensure_alert_tables($pdo);

    $sentCount = send_due_return_reminders($pdo);
    fwrite(STDOUT, 'Return reminder entries sent: ' . $sentCount . PHP_EOL);
} catch (Throwable $e) {
    fwrite(STDERR, 'Return reminder task failed: ' . $e->getMessage() . PHP_EOL);
    exit(1);
}
