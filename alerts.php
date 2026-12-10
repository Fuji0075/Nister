<?php

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/lib/helpers.php';
require_once __DIR__ . '/lib/auth.php';
require_once __DIR__ . '/lib/db.php';
require_once __DIR__ . '/lib/audit.php';
require_once __DIR__ . '/lib/alerts.php';

require_admin();

$pdo = db();
ensure_alert_tables($pdo);
$settings = get_alert_settings($pdo);

if (request_method_is_post()) {
    verify_csrf_or_die();
    $action = (string) ($_POST['action'] ?? 'save');

    try {
        if ($action === 'save') {
            $lineTokenInput = trim((string) ($_POST['line_token'] ?? ''));
            $payload = [
                'email_to' => trim((string) ($_POST['email_to'] ?? '')),
                'line_webhook_url' => trim((string) ($_POST['line_webhook_url'] ?? '')),
                'line_token' => $lineTokenInput !== '' ? $lineTokenInput : (string) ($settings['line_token'] ?? ''),
                'return_reminders_enabled' => isset($_POST['return_reminders_enabled']) ? 1 : 0,
                'is_enabled' => (int) ($settings['is_enabled'] ?? 0),
                'cooldown_minutes' => (int) ($_POST['cooldown_minutes'] ?? 60),
            ];
            update_alert_settings($pdo, $payload);
            log_admin_action('alerts.settings.update', 'alert_settings', 1, [
                'is_enabled' => $payload['is_enabled'],
                'email_to' => $payload['email_to'],
                'line_webhook_url_set' => $payload['line_webhook_url'] !== '',
                'line_token_set' => $payload['line_token'] !== '',
                'return_reminders_enabled' => $payload['return_reminders_enabled'],
                'cooldown_minutes' => $payload['cooldown_minutes'],
            ]);
            set_flash('success', 'บันทึกการตั้งค่าการแจ้งเตือนเรียบร้อย');
        } elseif ($action === 'set_enabled') {
            $requestedState = $_POST['is_enabled'] ?? null;
            if (!in_array($requestedState, ['0', '1'], true)) {
                throw new InvalidArgumentException('สถานะการแจ้งเตือนไม่ถูกต้อง');
            }

            $enabled = $requestedState === '1';
            set_alert_enabled($pdo, $enabled);
            log_admin_action('alerts.settings.update', 'alert_settings', 1, [
                'is_enabled' => $enabled ? 1 : 0,
            ]);
            set_flash('success', $enabled ? 'เปิดการแจ้งเตือนสต็อกต่ำแล้ว' : 'ปิดการแจ้งเตือนสต็อกต่ำแล้ว');
        } elseif ($action === 'test') {
            $ok = send_test_alert($pdo);
            if (!$ok) {
                throw new RuntimeException('ทดสอบไม่สำเร็จ กรุณาตรวจสอบการตั้งค่าอีเมล/LINE');
            }
            log_admin_action('alerts.test.send', 'alert_settings', 1);
            set_flash('success', 'ส่งการแจ้งเตือนทดสอบเรียบร้อย');
        } elseif ($action === 'run_now') {
            trigger_low_stock_alerts($pdo);
            log_admin_action('alerts.manual.trigger', 'alert_settings', 1);
            set_flash('success', 'ตรวจสอบและส่งแจ้งเตือนสต็อกต่ำเรียบร้อย');
        }
    } catch (Throwable $e) {
        set_flash('error', $e->getMessage());
    }

    redirect('alerts.php');
}

$settings = get_alert_settings($pdo);
$lowItems = fetch_low_stock_items($pdo);
$stateCount = (int) $pdo->query('SELECT COUNT(*) FROM low_stock_alert_state')->fetchColumn();

$pageTitle = 'การแจ้งเตือน';
require_once __DIR__ . '/templates/header.php';
?>
<section class="panel narrow">
    <h1>แจ้งเตือนสต็อกต่ำ</h1>
    <p>ตั้งค่าช่องทางแจ้งเตือนแบบเรียลไทม์เมื่อสินค้าใกล้หมด</p>

    <?php $alertEnabled = (int) $settings['is_enabled'] === 1; ?>
    <div class="card alert-settings-card">
        <div class="alert-settings-copy">
            <span class="alert-status-dot <?= $alertEnabled ? 'is-enabled' : 'is-disabled' ?>" aria-hidden="true"></span>
            <div>
                <strong>แจ้งเตือนสต็อกต่ำ</strong>
                <small><?= $alertEnabled ? 'ระบบกำลังแจ้งเตือนเมื่อสินค้าเหลือน้อย' : 'ระบบหยุดส่งการแจ้งเตือนชั่วคราว' ?></small>
            </div>
        </div>
        <form method="post">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="set_enabled">
            <input type="hidden" name="is_enabled" value="<?= $alertEnabled ? '0' : '1' ?>">
            <button class="alert-switch <?= $alertEnabled ? 'is-on' : '' ?>" type="submit"
                    role="switch" aria-checked="<?= $alertEnabled ? 'true' : 'false' ?>" aria-label="แจ้งเตือนสต็อกต่ำ">
                <span class="alert-switch-track" aria-hidden="true"><span class="alert-switch-thumb"></span></span>
                <span><?= $alertEnabled ? 'เปิด' : 'ปิด' ?></span>
            </button>
        </form>
    </div>
    <div class="card">
        <div class="row gap-lg">
            <span><b>รายการสต็อกต่ำปัจจุบัน:</b> <?= number_format(count($lowItems)) ?></span>
            <span><b>จำนวนสถานะการแจ้งเตือน:</b> <?= number_format($stateCount) ?></span>
        </div>
    </div>
</section>

<section class="panel narrow">
    <h2>ตั้งค่าช่องทางแจ้งเตือน</h2>
    <p>ใช้ปลายทางเดียวกันสำหรับแจ้งเตือนสต็อกต่ำและกำหนดคืนอุปกรณ์</p>
    <form method="post" class="stack">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="save">

        <label>อีเมลผู้รับ
            <input type="email" name="email_to" maxlength="255" value="<?= h((string) ($settings['email_to'] ?? '')) ?>" placeholder="เช่น stock@example.com">
        </label>

        <label>LINE Webhook URL
            <input type="url" name="line_webhook_url" maxlength="255" value="<?= h((string) ($settings['line_webhook_url'] ?? '')) ?>" placeholder="https://...">
        </label>

        <label>LINE Notify Token (ถ้ายังใช้งานได้)
            <input type="password" name="line_token" maxlength="255" placeholder="<?= !empty($settings['line_token']) ? 'บันทึกค่าไว้แล้ว เว้นว่างเพื่อใช้ค่าเดิม' : 'LINE Notify Token' ?>" autocomplete="new-password">
        </label>

        <label>ช่วงพักแจ้งเตือนสต็อกต่ำ (นาที)
            <input type="number" name="cooldown_minutes" min="1" max="10080" value="<?= (int) ($settings['cooldown_minutes'] ?? 60) ?>" required>
        </label>

        <label class="checkbox-inline">
            <input type="checkbox" name="return_reminders_enabled" value="1" <?= (int) ($settings['return_reminders_enabled'] ?? 0) === 1 ? 'checked' : '' ?>>
            เปิดแจ้งเตือนรายการยืมที่ครบกำหนดพรุ่งนี้และรายการเกินกำหนด
        </label>
        <p class="hint">ระบบส่งสรุปวันละครั้งผ่านช่องทางที่ตั้งค่าไว้ โดยต้องตั้งเวลาเรียก send_return_reminders.php ตามคู่มือ</p>

        <button class="btn" type="submit">บันทึกการตั้งค่า</button>
    </form>
</section>

<section class="panel">
    <h2>รายการสต็อกต่ำปัจจุบัน</h2>
    <div class="table-wrap">
        <table>
            <thead>
                <tr>
                    <th>สินค้า</th>
                    <th>บาร์โค้ด</th>
                    <th class="text-right">คงเหลือ</th>
                    <th class="text-right">จุดสั่งซื้อ</th>
                    <th>หน่วย</th>
                </tr>
            </thead>
            <tbody>
                <?php if (!$lowItems): ?>
                    <tr><td colspan="5" class="text-center">ไม่มีรายการสต็อกต่ำ</td></tr>
                <?php else: ?>
                    <?php foreach ($lowItems as $item): ?>
                        <tr>
                            <td><?= h($item['name']) ?></td>
                            <td><code><?= h($item['barcode']) ?></code></td>
                            <td class="text-right"><?= number_format((float) $item['current_stock'], 2) ?></td>
                            <td class="text-right"><?= number_format((float) $item['reorder_level'], 2) ?></td>
                            <td><?= h($item['unit']) ?></td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</section>
<?php require_once __DIR__ . '/templates/footer.php';
