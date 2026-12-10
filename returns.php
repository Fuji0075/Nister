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
ensure_return_reminder_table($pdo);
$user = current_user();

if (request_method_is_post()) {
    verify_csrf_or_die();

    try {
        $action = $_POST['action'] ?? '';
        $groupKeyRaw = $_POST['return_group_key'] ?? '';
        if (!is_scalar($action) || (string) $action !== 'return_batch') {
            throw new InvalidArgumentException('รายการดำเนินการไม่ถูกต้อง');
        }
        $postedReturns = $_POST['returns'] ?? [];
        if (!is_scalar($groupKeyRaw)) {
            throw new InvalidArgumentException('ข้อมูลรายการคืนไม่ถูกต้อง');
        }
        $groupKey = trim((string) $groupKeyRaw);
        if (!is_array($postedReturns) || $groupKey === '') {
            throw new InvalidArgumentException('ข้อมูลรายการคืนไม่ถูกต้อง');
        }

        $returnItems = [];
        foreach ($postedReturns as $rawId => $line) {
            $movementId = filter_var((string) $rawId, FILTER_VALIDATE_INT);
            if ($movementId === false || $movementId <= 0 || !is_array($line)) {
                throw new InvalidArgumentException('ข้อมูลรายการคืนไม่ถูกต้อง');
            }
            $qtyRaw = $line['qty'] ?? null;
            $dispositionRaw = $line['disposition'] ?? null;
            $noteRaw = $line['note'] ?? '';
            if (!is_scalar($qtyRaw)) {
                throw new InvalidArgumentException('กรุณาระบุจำนวนคืนให้ถูกต้อง');
            }
            $qtyText = trim((string) $qtyRaw);
            if ($qtyText === '') {
                continue;
            }
            if (!is_numeric($qtyText) || !is_finite((float) $qtyText) || (float) $qtyText < 0) {
                throw new InvalidArgumentException('กรุณาระบุจำนวนคืนให้ถูกต้อง');
            }
            if ((float) $qtyText === 0.0) {
                continue;
            }
            if (!is_scalar($dispositionRaw) || !in_array((string) $dispositionRaw, ['stock', 'repair'], true)) {
                throw new InvalidArgumentException('กรุณาเลือกสถานะของอุปกรณ์ทุกรายการ');
            }
            if (!is_scalar($noteRaw)) {
                throw new InvalidArgumentException('หมายเหตุไม่ถูกต้อง');
            }
            $returnItems[] = [
                'movement_id' => $movementId,
                'qty' => (float) $qtyText,
                'disposition' => (string) $dispositionRaw,
                'note' => trim((string) $noteRaw),
            ];
        }
        if (!$returnItems) {
            throw new InvalidArgumentException('ระบุจำนวนคืนให้มากกว่า 0 อย่างน้อย 1 รายการ');
        }

        $returnResults = record_stock_return_batch(
            $pdo,
            $returnItems,
            (int) ($user['id'] ?? 0),
            $groupKey
        );
        foreach ($returnResults as $returnDetails) {
            $disposition = (string) $returnDetails['disposition'];
            log_admin_action($disposition === 'repair' ? 'stock.return.send_to_repair' : 'stock.return.record', 'stock_movement', (int) $returnDetails['movement_id'], [
                'product_id' => $returnDetails['product_id'],
                'qty_returned' => $returnDetails['qty_returned'],
                'qty_remaining' => $returnDetails['qty_remaining'],
                'disposition' => $disposition,
            ]);
        }
        trigger_low_stock_alerts($pdo);
        $repairCount = count(array_filter($returnResults, static fn(array $item): bool => $item['disposition'] === 'repair'));
        $stockCount = count($returnResults) - $repairCount;
        set_flash('success', 'บันทึกคืน ' . count($returnResults) . ' รายการแล้ว (พร้อมใช้ ' . $stockCount . ' · ส่งซ่อม ' . $repairCount . ')');
        redirect('return_form.php?code=' . rawurlencode((string) $returnResults[0]['return_slip_code']));
    } catch (Throwable $e) {
        set_flash('error', $e->getMessage());
    }

    redirect('returns.php');
}

$openReturns = fetch_open_returns($pdo);
$openReturnGroups = [];
foreach ($openReturns as $item) {
    $groupKey = stock_return_group_key($item);
    if (!isset($openReturnGroups[$groupKey])) {
        $openReturnGroups[$groupKey] = [
            'group_key' => $groupKey,
            'slip_code' => (string) ($item['slip_code'] ?? ''),
            'reference_no' => (string) ($item['reference_no'] ?? ''),
            'borrower_name' => (string) ($item['borrower_name'] ?? ''),
            'return_due_date' => (string) $item['return_due_date'],
            'items' => [],
        ];
    }
    $openReturnGroups[$groupKey]['items'][] = $item;
}
$pendingSlipsStmt = $pdo->query("
    SELECT ls.id, ls.slip_code, ls.borrower_name, ls.return_due_date, ls.created_at,
           COUNT(sm.id) AS line_count
    FROM loan_slips ls
    LEFT JOIN stock_movements sm ON sm.loan_slip_id = ls.id AND sm.movement_type = 'OUT'
    WHERE ls.status = 'pending_signature'
    GROUP BY ls.id, ls.slip_code, ls.borrower_name, ls.return_due_date, ls.created_at
    ORDER BY ls.created_at ASC
");
$pendingSlips = $pendingSlipsStmt->fetchAll();
$recentReturns = $pdo->query("
    SELECT sm.id, sm.loan_slip_id, sm.qty, sm.unit_name, sm.note, sm.movement_date, sm.reference_no,
           p.name AS product_name, p.image_path, ls.slip_code, ls.borrower_name
    FROM stock_movements sm
    INNER JOIN products p ON p.id = sm.product_id
    LEFT JOIN loan_slips ls ON ls.id = sm.loan_slip_id
    WHERE sm.movement_type = 'IN'
      AND sm.reference_no LIKE 'RET-%'
    ORDER BY sm.movement_date DESC, sm.id DESC
    LIMIT 30
")->fetchAll();
$recentReturnGroups = [];
foreach ($recentReturns as $returnItem) {
    $groupKey = $returnItem['loan_slip_id'] !== null
        ? 'slip:' . (int) $returnItem['loan_slip_id']
        : 'return:' . (int) $returnItem['id'];
    if (!isset($recentReturnGroups[$groupKey])) {
        $recentReturnGroups[$groupKey] = [
            'slip_code' => (string) ($returnItem['slip_code'] ?? ''),
            'borrower_name' => (string) ($returnItem['borrower_name'] ?? ''),
            'items' => [],
        ];
    }
    $recentReturnGroups[$groupKey]['items'][] = $returnItem;
}
$today = date('Y-m-d');
$pageTitle = 'รายการคืนอุปกรณ์';
require_once __DIR__ . '/templates/header.php';
?>
<?php if ($pendingSlips): ?>
<section class="panel">
    <div class="panel-head wrap">
        <h1>ใบยืมที่รอตรวจลายเซ็น / ยืนยันจ่ายของ</h1>
    </div>
    <p>รายการเหล่านี้ตัดสต็อกไว้แล้ว กรุณาตรวจลายเซ็นบนใบกระดาษก่อนยืนยันจ่ายอุปกรณ์</p>
    <div class="table-wrap">
        <table>
            <thead>
                <tr><th>เลขที่ใบยืม</th><th>ผู้ยืม</th><th>สร้างเมื่อ</th><th>กำหนดคืน</th><th>จำนวนรายการ</th><th>ดำเนินการ</th></tr>
            </thead>
            <tbody>
                <?php foreach ($pendingSlips as $slip): ?>
                    <tr>
                        <td><?= h((string) $slip['slip_code']) ?></td>
                        <td><?= h((string) $slip['borrower_name']) ?></td>
                        <td><?= h(date('d/m/Y H:i', strtotime((string) $slip['created_at']))) ?></td>
                        <td><?= h(date('d/m/Y', strtotime((string) $slip['return_due_date']))) ?></td>
                        <td><?= (int) $slip['line_count'] ?></td>
                        <td><a class="btn btn-small" href="loan_form.php?code=<?= rawurlencode((string) $slip['slip_code']) ?>">เปิด / พิมพ์ใบยืม</a></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</section>
<?php endif; ?>
<section class="panel">
    <div class="panel-head wrap">
        <h1>อุปกรณ์ยืมที่ยังคืนไม่ครบ</h1>
        <div class="row gap-sm">
            <a class="btn btn-ghost btn-small" href="loan_history.php">ประวัติยืม/คืน</a>
            <a class="btn btn-ghost btn-small" href="loans.php">สร้างใบยืม</a>
            <a class="btn btn-ghost btn-small" href="repairs.php">รายการส่งซ่อม</a>
        </div>
    </div>
    <p>อุปกรณ์จากใบยืมเดียวกันรวมอยู่ในการ์ดเดียว ปรับจำนวนและสถานะแต่ละรายการ แล้วบันทึกใบงานครั้งเดียว</p>
    <div class="return-groups">
        <?php if (!$openReturnGroups): ?>
            <div class="loan-empty-state">ไม่มีอุปกรณ์ยืมค้างคืน</div>
        <?php else: ?>
            <?php foreach ($openReturnGroups as $group): ?>
                <?php
                $dueDate = (string) $group['return_due_date'];
                $dueStatus = $dueDate < $today
                    ? 'เกินกำหนด'
                    : ($dueDate === $today ? 'ครบกำหนดวันนี้' : 'ยังไม่ถึงกำหนด');
                $dueBadge = $dueDate < $today ? 'badge-out' : ($dueDate === $today ? 'badge-warning' : 'badge-in');
                $groupLabel = $group['slip_code'] ?: ($group['reference_no'] ?: 'ไม่มีเลขที่ใบงาน');
                ?>
                <form method="post" class="return-group-form" data-return-group>
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="return_batch">
                    <input type="hidden" name="return_group_key" value="<?= h((string) $group['group_key']) ?>">
                    <div class="return-group-header">
                        <div>
                            <span class="return-group-kicker">ใบงาน</span>
                            <h2><?= h($groupLabel) ?></h2>
                            <p>ผู้ยืม: <?= h($group['borrower_name'] ?: 'ไม่ระบุผู้ยืม') ?> · กำหนดคืน <?= h(date('d/m/Y', strtotime($dueDate))) ?> · <?= count($group['items']) ?> รายการค้าง</p>
                        </div>
                        <span class="badge <?= h($dueBadge) ?>"><?= h($dueStatus) ?></span>
                        <?php if ($group['slip_code'] !== ''): ?>
                            <a class="btn btn-ghost btn-small" href="loan_form.php?code=<?= rawurlencode($group['slip_code']) ?>">เปิดใบยืม</a>
                        <?php endif; ?>
                    </div>
                    <div class="return-group-tools">
                        <span>ระบบเตรียมทุกรายการในใบงานไว้ให้แล้ว หากชิ้นไหนยังไม่คืนให้ใส่จำนวน 0 หรือเว้นว่าง</span>
                    </div>
                    <div class="return-batch-items">
                        <?php foreach ($group['items'] as $item): ?>
                            <?php
                            $movementId = (int) $item['id'];
                            $remaining = round((float) $item['qty_remaining'], 2);
                            ?>
                            <article class="return-batch-item">
                                <div class="return-batch-item-main">
                                    <?php if (!empty($item['image_path'])): ?>
                                        <a class="product-image-link loan-list-image" href="<?= h((string) $item['image_path']) ?>" aria-label="ดูรูป <?= h((string) $item['product_name']) ?>">
                                            <img class="product-thumb" src="<?= h((string) $item['image_path']) ?>" alt="<?= h((string) $item['product_name']) ?>">
                                        </a>
                                    <?php else: ?>
                                        <span class="loan-product-placeholder loan-list-image">ไม่มีรูป</span>
                                    <?php endif; ?>
                                    <div class="return-batch-product">
                                        <strong><?= h((string) $item['product_name']) ?></strong>
                                        <span>SKU: <?= h((string) $item['sku']) ?> · ล็อต: <?= h((string) ($item['lot_no'] ?: '-')) ?></span>
                                        <span>ค้าง <?= number_format($remaining, 2) ?> <?= h((string) $item['base_unit']) ?> · ยืมเมื่อ <?= h(date('d/m/Y', strtotime((string) $item['movement_date']))) ?></span>
                                    </div>
                                </div>
                                <div class="return-batch-fields">
                                    <label>จำนวนที่รับคืน
                                        <input type="number" name="returns[<?= $movementId ?>][qty]" min="0" max="<?= h((string) $remaining) ?>" step="0.01" value="<?= h((string) $remaining) ?>" data-return-qty>
                                    </label>
                                    <label>สถานะ
                                        <select name="returns[<?= $movementId ?>][disposition]" required>
                                            <option value="stock">คืนพร้อมใช้</option>
                                            <option value="repair">ส่งซ่อม</option>
                                        </select>
                                    </label>
                                    <label class="return-batch-note">หมายเหตุ (ถ้ามี)
                                        <input type="text" name="returns[<?= $movementId ?>][note]" maxlength="255" placeholder="เช่น สภาพอุปกรณ์หรืออาการเสีย">
                                    </label>
                                </div>
                            </article>
                        <?php endforeach; ?>
                    </div>
                    <div class="return-group-footer">
                        <span data-return-count></span>
                        <button type="submit" class="btn" data-save-returns>บันทึกคืนทั้งใบงาน</button>
                    </div>
                </form>
            <?php endforeach; ?>
        <?php endif; ?>
    </div>
</section>
<section class="panel">
    <div class="panel-head wrap">
        <h2>ประวัติรับคืนเข้าสต็อกพร้อมใช้</h2>
        <a class="btn btn-ghost btn-small" href="repairs.php">ดูรายการส่งซ่อม</a>
    </div>
    <div class="return-groups">
        <?php if (!$recentReturnGroups): ?>
            <div class="loan-empty-state">ยังไม่มีประวัติรับคืนเข้าสต็อก</div>
        <?php else: ?>
            <?php foreach ($recentReturnGroups as $returnGroup): ?>
                <article class="loan-return-card loan-return-history">
                    <div class="loan-return-card-head">
                        <div class="loan-return-product">
                            <strong>ใบงาน <?= h($returnGroup['slip_code'] ?: 'เดิม / ไม่มีเลขใบยืม') ?></strong>
                            <?php if ($returnGroup['borrower_name'] !== ''): ?><span>ผู้ยืม: <?= h($returnGroup['borrower_name']) ?></span><?php endif; ?>
                            <span>บันทึกคืนแล้ว <?= count($returnGroup['items']) ?> รายการ</span>
                        </div>
                    </div>
                    <div class="return-history-items">
                        <?php foreach ($returnGroup['items'] as $returnItem): ?>
                            <div class="return-history-item">
                                <?php if (!empty($returnItem['image_path'])): ?>
                                    <a class="product-image-link loan-list-image" href="<?= h((string) $returnItem['image_path']) ?>" aria-label="ดูรูป <?= h((string) $returnItem['product_name']) ?>">
                                        <img class="product-thumb" src="<?= h((string) $returnItem['image_path']) ?>" alt="<?= h((string) $returnItem['product_name']) ?>">
                                    </a>
                                <?php else: ?>
                                    <span class="loan-product-placeholder loan-list-image">ไม่มีรูป</span>
                                <?php endif; ?>
                                <div class="loan-return-product">
                                    <strong><?= h((string) $returnItem['product_name']) ?></strong>
                                    <span><?= number_format((float) $returnItem['qty'], 2) ?> <?= h((string) ($returnItem['unit_name'] ?: 'หน่วยหลัก')) ?> · <?= h(date('d/m/Y H:i', strtotime((string) $returnItem['movement_date']))) ?></span>
                                    <?php if (!empty($returnItem['note'])): ?><span>หมายเหตุ: <?= h((string) $returnItem['note']) ?></span><?php endif; ?>
                                </div>
                                <span class="badge badge-in">พร้อมใช้</span>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </article>
            <?php endforeach; ?>
        <?php endif; ?>
    </div>
</section>
<script>
(() => {
    document.querySelectorAll('[data-return-group]').forEach((form) => {
        const quantityInputs = Array.from(form.querySelectorAll('[data-return-qty]'));
        const countLabel = form.querySelector('[data-return-count]');
        const saveButton = form.querySelector('[data-save-returns]');
        const getReturnCount = () => quantityInputs.filter((input) => Number(input.value) > 0).length;
        const updateReturnCount = () => {
            const count = getReturnCount();
            if (countLabel) countLabel.textContent = `พร้อมบันทึก ${count} / ${quantityInputs.length} รายการ`;
            if (saveButton) saveButton.disabled = count === 0;
            if (saveButton) saveButton.textContent = count === quantityInputs.length
                ? 'บันทึกคืนทั้งใบงาน'
                : `บันทึกคืน ${count} รายการ`;
        };
        quantityInputs.forEach((input) => input.addEventListener('input', updateReturnCount));
        form.addEventListener('submit', (event) => {
            const count = getReturnCount();
            if (count === 0) {
                event.preventDefault();
                return;
            }
            if (!window.confirm(`ยืนยันบันทึกคืน ${count} รายการในใบงานนี้หรือไม่? รายการที่เป็น 0 หรือเว้นว่างจะไม่ถูกบันทึก`)) {
                event.preventDefault();
            }
        });
        updateReturnCount();
    });
})();
</script>
<?php require_once __DIR__ . '/templates/footer.php';
