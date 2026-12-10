<?php

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/lib/helpers.php';
require_once __DIR__ . '/lib/auth.php';
require_once __DIR__ . '/lib/db.php';
require_once __DIR__ . '/lib/audit.php';
require_once __DIR__ . '/lib/alerts.php';
require_once __DIR__ . '/lib/returns.php';

require_internal_user();
$pdo = db();
ensure_stock_movement_extensions($pdo);
ensure_loan_slip_table($pdo);
ensure_product_image_column($pdo);
ensure_repair_items_table($pdo);
ensure_admin_logs_table($pdo);
ensure_alert_tables($pdo);
$user = current_user();

if (request_method_is_post()) {
    verify_csrf_or_die();
    try {
        if ((string) ($_POST['action'] ?? '') !== 'complete_repair') {
            throw new InvalidArgumentException('รายการดำเนินการไม่ถูกต้อง');
        }
        $repairId = (int) ($_POST['repair_id'] ?? 0);
        $details = complete_repair_item($pdo, $repairId, (int) ($user['id'] ?? 0));
        log_admin_action('stock.repair.complete', 'repair_item', $repairId, [
            'product_id' => $details['product_id'],
            'qty' => $details['qty'],
            'stock_movement_id' => $details['stock_movement_id'],
        ]);
        trigger_low_stock_alerts($pdo);
        set_flash('success', 'บันทึกซ่อมเสร็จและเพิ่ม ' . $details['product_name'] . ' กลับเข้าสต็อกพร้อมใช้แล้ว');
    } catch (Throwable $e) {
        set_flash('error', $e->getMessage());
    }
    redirect('repairs.php');
}

$pendingStmt = $pdo->query("
    SELECT ri.id, ri.qty, ri.lot_no, ri.note, ri.created_at,
           p.name AS product_name, p.sku, p.unit AS base_unit, p.image_path,
           ls.slip_code, ls.borrower_name,
           u.full_name AS recorded_by
    FROM repair_items ri
    INNER JOIN products p ON p.id = ri.product_id
    LEFT JOIN loan_slips ls ON ls.id = ri.loan_slip_id
    LEFT JOIN users u ON u.id = ri.created_by
    WHERE ri.status = 'pending_repair'
    ORDER BY ri.created_at ASC, ri.id ASC
");
$pendingRepairs = $pendingStmt->fetchAll();

$completedStmt = $pdo->query("
    SELECT ri.id, ri.qty, ri.lot_no, ri.note, ri.created_at, ri.completed_at,
           p.name AS product_name, p.sku, p.unit AS base_unit, p.image_path,
           ls.slip_code, ls.borrower_name,
           u.full_name AS completed_by
    FROM repair_items ri
    INNER JOIN products p ON p.id = ri.product_id
    LEFT JOIN loan_slips ls ON ls.id = ri.loan_slip_id
    LEFT JOIN users u ON u.id = ri.completed_by
    WHERE ri.status = 'returned_to_stock'
    ORDER BY ri.completed_at DESC, ri.id DESC
    LIMIT 200
");
$completedRepairs = $completedStmt->fetchAll();

$pageTitle = 'อุปกรณ์ส่งซ่อม';
require_once __DIR__ . '/templates/header.php';
?>
<section class="panel">
    <div class="panel-head wrap">
        <h1>อุปกรณ์รอซ่อม</h1>
        <a class="btn btn-ghost btn-small" href="returns.php">กลับไปหน้าคืนอุปกรณ์</a>
    </div>
    <p>ของในรายการนี้ถูกนำออกจากสต็อกพร้อมใช้แล้ว เมื่อซ่อมเสร็จให้ยืนยันด้านล่างเพื่อรับกลับเข้าสต็อก</p>
    <div class="table-wrap">
        <table>
            <thead>
                <tr><th>อุปกรณ์</th><th>จำนวน</th><th>ล็อต</th><th>ผู้ยืม / ใบยืม</th><th>รับเข้าซ่อมเมื่อ</th><th>การดำเนินการ</th></tr>
            </thead>
            <tbody>
                <?php if (!$pendingRepairs): ?>
                    <tr><td colspan="6" class="text-center">ไม่มีอุปกรณ์รอซ่อม</td></tr>
                <?php else: ?>
                    <?php foreach ($pendingRepairs as $repair): ?>
                        <tr>
                            <td>
                                <?php if (!empty($repair['image_path'])): ?>
                                    <a class="product-image-link loan-list-image" href="<?= h((string) $repair['image_path']) ?>" aria-label="ดูรูป <?= h((string) $repair['product_name']) ?>">
                                        <img class="product-thumb" src="<?= h((string) $repair['image_path']) ?>" alt="<?= h((string) $repair['product_name']) ?>">
                                    </a>
                                <?php else: ?><span class="loan-product-placeholder loan-list-image">ไม่มีรูป</span><?php endif; ?>
                                <?= h((string) $repair['product_name']) ?><div class="small-muted">SKU: <?= h((string) $repair['sku']) ?></div>
                                <?php if (!empty($repair['note'])): ?><div class="small-muted"><?= h((string) $repair['note']) ?></div><?php endif; ?>
                            </td>
                            <td><?= number_format((float) $repair['qty'], 2) ?> <?= h((string) $repair['base_unit']) ?></td>
                            <td><?= h((string) ($repair['lot_no'] ?: '-')) ?></td>
                            <td>
                                <?= h((string) ($repair['borrower_name'] ?: '-')) ?>
                                <?php if (!empty($repair['slip_code'])): ?>
                                    <div><a href="loan_form.php?code=<?= rawurlencode((string) $repair['slip_code']) ?>"><?= h((string) $repair['slip_code']) ?> — เปิดใบ / เพิ่มของทดแทน</a></div>
                                <?php endif; ?>
                            </td>
                            <td><?= h(date('d/m/Y H:i', strtotime((string) $repair['created_at']))) ?></td>
                            <td>
                                <form method="post" class="inline-form" onsubmit="return confirm('ยืนยันว่าซ่อมเสร็จและพร้อมนำกลับเข้าสต็อกใช่หรือไม่?');">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="action" value="complete_repair">
                                    <input type="hidden" name="repair_id" value="<?= (int) $repair['id'] ?>">
                                    <button class="btn btn-small" type="submit">ซ่อมเสร็จ - รับเข้าสต็อก</button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</section>

<section class="panel">
    <div class="panel-head wrap"><h2>ประวัติซ่อมเสร็จและรับเข้าสต็อก</h2></div>
    <div class="table-wrap">
        <table>
            <thead><tr><th>อุปกรณ์</th><th>จำนวน</th><th>ใบยืม</th><th>รับเข้าซ่อม</th><th>ซ่อมเสร็จ</th><th>ผู้ยืนยัน</th></tr></thead>
            <tbody>
                <?php if (!$completedRepairs): ?>
                    <tr><td colspan="6" class="text-center">ยังไม่มีประวัติซ่อมเสร็จ</td></tr>
                <?php else: ?>
                    <?php foreach ($completedRepairs as $repair): ?>
                        <tr>
                            <td>
                                <?php if (!empty($repair['image_path'])): ?>
                                    <a class="product-image-link loan-list-image" href="<?= h((string) $repair['image_path']) ?>" aria-label="ดูรูป <?= h((string) $repair['product_name']) ?>">
                                        <img class="product-thumb" src="<?= h((string) $repair['image_path']) ?>" alt="<?= h((string) $repair['product_name']) ?>">
                                    </a>
                                <?php else: ?><span class="loan-product-placeholder loan-list-image">ไม่มีรูป</span><?php endif; ?>
                                <?= h((string) $repair['product_name']) ?>
                                <div class="small-muted">SKU: <?= h((string) $repair['sku']) ?></div>
                                <?php if (!empty($repair['note'])): ?><div class="small-muted"><?= h((string) $repair['note']) ?></div><?php endif; ?>
                            </td>
                            <td><?= number_format((float) $repair['qty'], 2) ?> <?= h((string) $repair['base_unit']) ?></td>
                            <td><?= h((string) ($repair['slip_code'] ?: '-')) ?></td>
                            <td><?= h(date('d/m/Y H:i', strtotime((string) $repair['created_at']))) ?></td>
                            <td><?= h(date('d/m/Y H:i', strtotime((string) $repair['completed_at']))) ?></td>
                            <td><?= h((string) ($repair['completed_by'] ?: '-')) ?></td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</section>
<?php require_once __DIR__ . '/templates/footer.php';
