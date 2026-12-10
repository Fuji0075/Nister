<?php

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/lib/helpers.php';
require_once __DIR__ . '/lib/auth.php';
require_once __DIR__ . '/lib/db.php';
require_once __DIR__ . '/lib/returns.php';

require_internal_user();
$pdo = db();
ensure_loan_slip_table($pdo);
ensure_return_slip_tables($pdo);
$codeValue = $_GET['code'] ?? '';
$returnCode = is_scalar($codeValue) ? trim((string) $codeValue) : '';
if ($returnCode === '') {
    http_response_code(400);
    exit('ไม่พบเลขที่ใบคืน');
}

$slipStmt = $pdo->prepare("
    SELECT rs.*, ls.slip_code AS loan_slip_code
    FROM return_slips rs
    LEFT JOIN loan_slips ls ON ls.id = rs.loan_slip_id
    WHERE rs.return_code = :code
    LIMIT 1
");
$slipStmt->execute(['code' => $returnCode]);
$slip = $slipStmt->fetch();
if (!$slip) {
    http_response_code(404);
    exit('ไม่พบใบคืน');
}

$itemsStmt = $pdo->prepare("
    SELECT rsi.qty, rsi.disposition, rsi.note,
           sm.lot_no, p.name AS product_name, p.sku, p.unit AS base_unit
    FROM return_slip_items rsi
    INNER JOIN stock_movements sm ON sm.id = rsi.source_movement_id
    INNER JOIN products p ON p.id = sm.product_id
    WHERE rsi.return_slip_id = :return_slip_id
    ORDER BY rsi.id ASC
");
$itemsStmt->execute(['return_slip_id' => (int) $slip['id']]);
$items = $itemsStmt->fetchAll();
$returnDate = date('d/m/Y', strtotime((string) $slip['created_at']));

$pageTitle = 'ใบรับคืนอุปกรณ์';
require_once __DIR__ . '/templates/header.php';
?>
<section class="panel loan-slip return-slip" id="returnSlipPrint">
    <div class="panel-head wrap">
        <div>
            <h1>ใบรับคืนอุปกรณ์</h1>
            <div class="small-muted">เลขที่ใบคืน <?= h($returnCode) ?></div>
            <?php if (!empty($slip['loan_slip_code'])): ?>
                <div class="small-muted">ใบงานเลขที่ <?= h((string) $slip['loan_slip_code']) ?></div>
            <?php endif; ?>
        </div>
        <div class="small-muted">รับคืนเมื่อ <?= h(date('d/m/Y H:i', strtotime((string) $slip['created_at']))) ?></div>
    </div>

    <div class="loan-slip-details">
        <div><strong>ผู้ยืม:</strong> <?= h((string) $slip['borrower_name']) ?></div>
    </div>

    <div class="table-wrap">
        <table>
            <thead>
                <tr>
                    <th>รายการอุปกรณ์</th>
                    <th>SKU</th>
                    <th class="text-right">จำนวนที่คืน</th>
                    <th>สถานะ</th>
                    <th>หมายเหตุ</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($items as $item): ?>
                    <tr>
                        <td><?= h((string) $item['product_name']) ?><div class="small-muted">ล็อต: <?= h((string) ($item['lot_no'] ?: '-')) ?></div></td>
                        <td><?= h((string) $item['sku']) ?></td>
                        <td class="text-right"><?= number_format((float) $item['qty'], 2) ?> <?= h((string) $item['base_unit']) ?></td>
                        <td><?= $item['disposition'] === 'repair' ? 'ส่งซ่อม' : 'คืนพร้อมใช้' ?></td>
                        <td><?= h((string) ($item['note'] ?: '-')) ?></td>
                    </tr>
                <?php endforeach; ?>
                <?php if (!$items): ?>
                    <tr><td colspan="5" class="text-center">ไม่พบรายการในใบคืนนี้</td></tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>

    <div class="loan-slip-signatures">
        <div class="signature-block">
            <strong>ผู้คืน</strong>
            <div class="signature-row"><span>ลายมือชื่อ</span><span class="signature-writein"></span></div>
            <div class="signature-row"><span>ชื่อผู้คืน</span><strong class="signature-value"><?= h((string) $slip['borrower_name']) ?></strong></div>
            <div class="signature-row"><span>วันที่คืน</span><strong class="signature-value"><?= h($returnDate) ?></strong></div>
        </div>
        <div class="signature-block">
            <strong>ผู้รับคืน</strong>
            <div class="signature-row"><span>ลายมือชื่อ</span><span class="signature-writein"></span></div>
            <div class="signature-row"><span>ผู้ตรวจสอบ</span><strong class="signature-value">ผู้ตรวจสอบอุปกรณ์</strong></div>
            <div class="signature-row"><span>วันที่รับคืน</span><strong class="signature-value"><?= h($returnDate) ?></strong></div>
        </div>
    </div>

    <div class="row gap-sm no-print">
        <button type="button" class="btn btn-ghost" onclick="printIsolatedDocument('returnSlipPrint')">พิมพ์ใบคืน</button>
        <?php if (!empty($slip['loan_slip_code'])): ?>
            <a class="btn btn-ghost" href="loan_form.php?code=<?= rawurlencode((string) $slip['loan_slip_code']) ?>">เปิดใบยืมในใบงานนี้</a>
        <?php endif; ?>
        <a class="btn btn-ghost" href="returns.php">กลับหน้าคืนอุปกรณ์</a>
        <a class="btn btn-ghost" href="loan_history.php">ประวัติยืม/คืน</a>
    </div>
</section>
<script src="assets/print.js"></script>
<?php require_once __DIR__ . '/templates/footer.php';
