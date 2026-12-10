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
ensure_product_units_table($pdo);
ensure_product_image_column($pdo);
ensure_loan_slip_table($pdo);
ensure_return_slip_tables($pdo);
$user = current_user();
$slipCodeValue = $_GET['code'] ?? $_POST['code'] ?? '';
$slipCode = is_scalar($slipCodeValue) ? trim((string) $slipCodeValue) : '';
if ($slipCode === '') {
    http_response_code(400);
    exit('ไม่พบเลขที่ใบยืม');
}

$slipStmt = $pdo->prepare('SELECT * FROM loan_slips WHERE slip_code = :code LIMIT 1');
$slipStmt->execute(['code' => $slipCode]);
$slip = $slipStmt->fetch();
if (!$slip) {
    http_response_code(404);
    exit('ไม่พบใบยืม');
}

if (request_method_is_post()) {
    verify_csrf_or_die();

    try {
        $action = (string) ($_POST['action'] ?? '');
        if ($action === 'confirm_handover') {
            if ((string) ($_POST['paper_signed'] ?? '') !== '1') {
                throw new RuntimeException('กรุณาตรวจสอบว่าผู้ยืมเซ็นใบกระดาษแล้วก่อนยืนยันจ่ายของ');
            }

            $confirmStmt = $pdo->prepare("
                UPDATE loan_slips
                SET status = 'active',
                    confirmed_by = :confirmed_by,
                    confirmed_at = NOW()
                WHERE id = :id AND status = 'pending_signature'
            ");
            $confirmStmt->execute([
                'confirmed_by' => (int) ($user['id'] ?? 0),
                'id' => (int) $slip['id'],
            ]);
            if ($confirmStmt->rowCount() !== 1) {
                throw new RuntimeException('ใบยืมนี้ถูกยืนยันแล้วหรือไม่อยู่ในสถานะรอเซ็น');
            }

            log_admin_action('stock.loan.confirm_handover', 'loan_slip', (int) $slip['id'], [
                'slip_code' => $slipCode,
                'borrower_name' => $slip['borrower_name'],
            ]);
            set_flash('success', 'ยืนยันใบเซ็นและจ่ายของเรียบร้อย');
        } elseif ($action === 'add_replacement') {
            $productId = (int) ($_POST['product_id'] ?? 0);
            $unitId = (int) ($_POST['unit_id'] ?? 0);
            $qtyInput = to_decimal($_POST['qty'] ?? 0);
            $lotNo = trim((string) ($_POST['lot_no'] ?? ''));
            if ($productId <= 0 || $unitId <= 0 || $qtyInput <= 0) {
                throw new RuntimeException('กรุณาเลือกอุปกรณ์ทดแทน หน่วย และจำนวนให้ถูกต้อง');
            }

            $pdo->beginTransaction();
            $lockSlip = $pdo->prepare('SELECT status, borrower_name, return_due_date FROM loan_slips WHERE id = :id FOR UPDATE');
            $lockSlip->execute(['id' => (int) $slip['id']]);
            $lockedSlip = $lockSlip->fetch();
            if (!$lockedSlip || !in_array($lockedSlip['status'], ['active', 'returned'], true)) {
                throw new RuntimeException('ยืนยันจ่ายของตามใบเดิมก่อน จึงจะเพิ่มอุปกรณ์ทดแทนได้');
            }

            $unitStmt = $pdo->prepare("
                SELECT pu.unit_name, pu.factor_to_base, p.name AS product_name, p.unit AS base_unit
                FROM product_units pu
                INNER JOIN products p ON p.id = pu.product_id
                WHERE pu.id = :unit_id AND pu.product_id = :product_id AND p.is_active = 1
                LIMIT 1
            ");
            $unitStmt->execute(['unit_id' => $unitId, 'product_id' => $productId]);
            $unit = $unitStmt->fetch();
            if (!$unit || (float) $unit['factor_to_base'] <= 0) {
                throw new RuntimeException('ไม่พบอุปกรณ์หรือหน่วยที่เลือก');
            }
            $factor = (float) $unit['factor_to_base'];
            $qtyBase = round($qtyInput * $factor, 2);

            $stockStmt = $pdo->prepare("
                SELECT COALESCE(SUM(CASE WHEN movement_type = 'IN' THEN qty ELSE -qty END), 0)
                FROM stock_movements WHERE product_id = :product_id
            ");
            $stockStmt->execute(['product_id' => $productId]);
            $stock = (float) $stockStmt->fetchColumn();
            if ($qtyBase > $stock) {
                throw new RuntimeException('สต็อกอุปกรณ์ทดแทนไม่พอ คงเหลือ ' . number_format($stock, 2));
            }
            if ($lotNo !== '') {
                $lotStmt = $pdo->prepare("
                    SELECT COALESCE(SUM(CASE WHEN movement_type = 'IN' THEN qty ELSE -qty END), 0)
                    FROM stock_movements WHERE product_id = :product_id AND lot_no = :lot_no
                ");
                $lotStmt->execute(['product_id' => $productId, 'lot_no' => $lotNo]);
                $lotStock = (float) $lotStmt->fetchColumn();
                if ($qtyBase > $lotStock) {
                    throw new RuntimeException('สต็อกล็อตที่เลือกไม่พอ คงเหลือ ' . number_format($lotStock, 2));
                }
            }
            $expiryStmt = $pdo->prepare("
                SELECT expiry_date
                FROM stock_movements
                WHERE product_id = :product_id
                  AND lot_no = :lot_no
                  AND movement_type = 'IN'
                  AND expiry_date IS NOT NULL
                ORDER BY movement_date DESC, id DESC
                LIMIT 1
            ");
            $expiryStmt->execute(['product_id' => $productId, 'lot_no' => $lotNo]);
            $expiryDate = $expiryStmt->fetchColumn();

            $insertReplacement = $pdo->prepare("
                INSERT INTO stock_movements (
                    product_id, movement_type, qty, qty_input, unit_name, unit_factor,
                    movement_date, reference_no, note, lot_no, expiry_date, borrower_name,
                    is_returnable, return_due_date, loan_slip_id, created_by
                )
                VALUES (
                    :product_id, 'OUT', :qty, :qty_input, :unit_name, :unit_factor,
                    :movement_date, :reference_no, :note, :lot_no, :expiry_date, :borrower_name,
                    1, :return_due_date, :loan_slip_id, :created_by
                )
            ");
            $insertReplacement->execute([
                'product_id' => $productId,
                'qty' => $qtyBase,
                'qty_input' => $qtyInput,
                'unit_name' => $unit['unit_name'],
                'unit_factor' => $factor,
                'movement_date' => date('Y-m-d H:i:s'),
                'reference_no' => $slipCode,
                'note' => 'อุปกรณ์ทดแทนจากการเปลี่ยนหน้างาน',
                'lot_no' => $lotNo !== '' ? $lotNo : null,
                'expiry_date' => $expiryDate !== false ? $expiryDate : null,
                'borrower_name' => $lockedSlip['borrower_name'],
                'return_due_date' => $lockedSlip['return_due_date'],
                'loan_slip_id' => (int) $slip['id'],
                'created_by' => (int) ($user['id'] ?? 0),
            ]);
            $reopenSlip = $pdo->prepare("
                UPDATE loan_slips SET status = 'active', returned_at = NULL
                WHERE id = :id AND status = 'returned'
            ");
            $reopenSlip->execute(['id' => (int) $slip['id']]);
            $pdo->commit();

            log_admin_action('stock.loan.add_replacement', 'loan_slip', (int) $slip['id'], [
                'slip_code' => $slipCode,
                'product_id' => $productId,
                'qty' => $qtyBase,
            ]);
            trigger_low_stock_alerts($pdo);
            set_flash('success', 'บันทึกอุปกรณ์ทดแทนในใบยืมเดิมแล้ว และตัดสต็อกเรียบร้อย');
        } else {
            throw new InvalidArgumentException('รายการดำเนินการไม่ถูกต้อง');
        }
    } catch (Throwable $e) {
        set_flash('error', $e->getMessage());
    }

    redirect('loan_form.php?code=' . rawurlencode($slipCode));
}

$itemsStmt = $pdo->prepare("
    SELECT sm.id, sm.qty, sm.qty_input, sm.unit_name, sm.lot_no, sm.expiry_date, sm.returned_qty,
           sm.reference_no, sm.note, p.name AS product_name, p.sku, p.barcode, p.image_path
    FROM stock_movements sm
    INNER JOIN products p ON p.id = sm.product_id
    WHERE sm.loan_slip_id = :loan_slip_id
      AND sm.movement_type = 'OUT'
    ORDER BY sm.id ASC
");
$itemsStmt->execute(['loan_slip_id' => (int) $slip['id']]);
$items = $itemsStmt->fetchAll();

$returnHistoryStmt = $pdo->prepare("
    SELECT rs.id AS return_slip_id, rs.return_code, rs.created_at AS returned_at,
           rsi.qty, rsi.disposition, rsi.note,
           p.name AS product_name, p.sku, p.unit AS base_unit, sm.lot_no
    FROM return_slips rs
    INNER JOIN return_slip_items rsi ON rsi.return_slip_id = rs.id
    INNER JOIN stock_movements sm ON sm.id = rsi.source_movement_id
    INNER JOIN products p ON p.id = sm.product_id
    WHERE rs.loan_slip_id = :loan_slip_id
    ORDER BY rs.created_at DESC, rsi.id ASC
");
$returnHistoryStmt->execute(['loan_slip_id' => (int) $slip['id']]);
$returnHistoryRows = $returnHistoryStmt->fetchAll();
$returnHistory = [];
foreach ($returnHistoryRows as $returnRow) {
    $returnId = (int) $returnRow['return_slip_id'];
    if (!isset($returnHistory[$returnId])) {
        $returnHistory[$returnId] = [
            'code' => (string) $returnRow['return_code'],
            'returned_at' => (string) $returnRow['returned_at'],
            'items' => [],
        ];
    }
    $returnHistory[$returnId]['items'][] = $returnRow;
}

$replacementProducts = [];
$replacementUnits = [];
$replacementMeta = [];
if (in_array($slip['status'], ['active', 'returned'], true)) {
    $replacementProducts = $pdo->query("
        SELECT p.id, p.name, p.sku, p.barcode, p.default_lot_no, p.image_path,
               COALESCE(SUM(CASE WHEN sm.movement_type = 'IN' THEN sm.qty ELSE -sm.qty END), 0) AS stock
        FROM products p
        LEFT JOIN stock_movements sm ON sm.product_id = p.id
        WHERE p.is_active = 1
        GROUP BY p.id, p.name, p.sku, p.barcode, p.default_lot_no
        ORDER BY p.name
    ")->fetchAll();
    $unitRows = $pdo->query("
        SELECT pu.id, pu.product_id, pu.unit_name, pu.factor_to_base, pu.is_base
        FROM product_units pu
        INNER JOIN products p ON p.id = pu.product_id
        WHERE p.is_active = 1
        ORDER BY pu.product_id, pu.is_base DESC, pu.factor_to_base
    ")->fetchAll();
    foreach ($unitRows as $unitRow) {
        $replacementUnits[(string) $unitRow['product_id']][] = [
            'id' => (int) $unitRow['id'],
            'name' => (string) $unitRow['unit_name'],
            'factor' => (float) $unitRow['factor_to_base'],
            'is_base' => (int) $unitRow['is_base'] === 1,
        ];
    }
    foreach ($replacementProducts as $product) {
        $productId = (string) $product['id'];
        $units = $replacementUnits[$productId] ?? [];
        $defaultUnitId = 0;
        foreach ($units as $unit) {
            if ($unit['is_base']) {
                $defaultUnitId = $unit['id'];
                break;
            }
        }
        if ($defaultUnitId === 0 && $units) {
            $defaultUnitId = $units[0]['id'];
        }
        $replacementMeta[$productId] = [
            'id' => (int) $product['id'],
            'name' => (string) $product['name'],
            'sku' => (string) $product['sku'],
            'barcode' => (string) ($product['barcode'] ?: $product['sku']),
            'image' => (string) ($product['image_path'] ?? ''),
            'default_lot_no' => (string) ($product['default_lot_no'] ?? ''),
            'stock' => (float) $product['stock'],
            'default_unit_id' => $defaultUnitId,
            'units' => $units,
        ];
    }
}

$loanDateValue = (string) ($slip['confirmed_at'] ?: $slip['created_at']);
$loanDate = date('d/m/Y', strtotime($loanDateValue));
$loanDateTime = date('d/m/Y H:i', strtotime($loanDateValue));
$pageTitle = 'ใบยืมอุปกรณ์';
require_once __DIR__ . '/templates/header.php';
?>
<section class="panel loan-slip" id="loanSlipPrint">
    <div class="panel-head wrap">
        <div>
            <h1>ใบยืม / ใบรับอุปกรณ์</h1>
            <div class="small-muted">เลขที่ <?= h($slipCode) ?></div>
        </div>
        <span class="badge <?= $slip['status'] === 'active' ? 'badge-in' : ($slip['status'] === 'returned' ? 'badge-in' : 'badge-warning') ?>">
            <?= $slip['status'] === 'active' ? 'ยืนยันและจ่ายของแล้ว' : ($slip['status'] === 'returned' ? 'คืนครบแล้ว' : 'รอลายเซ็นบนใบกระดาษ') ?>
        </span>
    </div>

    <div class="loan-slip-details">
        <div><strong>ผู้ยืม:</strong> <?= h((string) $slip['borrower_name']) ?></div>
        <div><strong>วันที่ยืม:</strong> <?= h($loanDateTime) ?></div>
        <div><strong>กำหนดคืน:</strong> <?= h(date('d/m/Y', strtotime((string) $slip['return_due_date']))) ?></div>
    </div>

    <div class="table-wrap">
        <table>
            <thead>
                <tr>
                    <th>รายการอุปกรณ์</th>
                    <th>SKU / บาร์โค้ด</th>
                    <th class="text-right">จำนวนที่ยืม</th>
                    <th>คงค้าง</th>
                    <th>ล็อต</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($items as $item): ?>
                    <tr>
                        <td>
                            <?php if (!empty($item['image_path'])): ?>
                                <a class="product-image-link loan-slip-item-image" href="<?= h((string) $item['image_path']) ?>" aria-label="ดูรูป <?= h((string) $item['product_name']) ?>">
                                    <img class="product-thumb" src="<?= h((string) $item['image_path']) ?>" alt="<?= h((string) $item['product_name']) ?>">
                                </a>
                            <?php else: ?>
                                <span class="loan-product-placeholder loan-slip-item-image">ไม่มีรูป</span>
                            <?php endif; ?>
                            <?= h((string) $item['product_name']) ?>
                            <?php if (!empty($item['note'])): ?><div class="small-muted"><?= h((string) $item['note']) ?></div><?php endif; ?>
                        </td>
                        <td><?= h((string) ($item['barcode'] ?: $item['sku'])) ?></td>
                        <td class="text-right">
                            <?= number_format((float) ($item['qty_input'] ?? $item['qty']), 2) ?>
                            <?= h((string) ($item['unit_name'] ?: '')) ?>
                        </td>
                        <td><?= number_format(max(0, (float) $item['qty'] - (float) $item['returned_qty']), 2) ?> หน่วยหลัก</td>
                        <td><?= h((string) ($item['lot_no'] ?: '-')) ?></td>
                    </tr>
                <?php endforeach; ?>
                <?php if (!$items): ?>
                    <tr><td colspan="5" class="text-center">ไม่พบรายการอุปกรณ์ในใบยืมนี้</td></tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>

    <div class="loan-slip-agreement">
        ข้าพเจ้ารับอุปกรณ์ตามรายการข้างต้น และยินยอมคืนอุปกรณ์ให้ครบภายในวันที่กำหนด
        หากอุปกรณ์สูญหายหรือเสียหาย จะแจ้งผู้รับผิดชอบทันที
    </div>

    <div class="loan-slip-signatures">
        <div class="signature-block">
            <strong>ผู้ยืม</strong>
            <div class="signature-row"><span>ลายมือชื่อ</span><span class="signature-writein"></span></div>
            <div class="signature-row"><span>ชื่อผู้ยืม</span><strong class="signature-value"><?= h((string) $slip['borrower_name']) ?></strong></div>
            <div class="signature-row"><span>วันที่ยืม</span><strong class="signature-value"><?= h($loanDate) ?></strong></div>
        </div>
        <div class="signature-block">
            <strong>ผู้จ่ายอุปกรณ์</strong>
            <div class="signature-row"><span>ลายมือชื่อ</span><span class="signature-writein"></span></div>
            <div class="signature-row"><span>ผู้ตรวจสอบ</span><strong class="signature-value">ผู้ตรวจสอบลายเซ็นและการจ่ายของ</strong></div>
            <div class="signature-row"><span>วันที่จ่าย</span><strong class="signature-value"><?= h($loanDate) ?></strong></div>
        </div>
    </div>

    <?php if ($slip['status'] === 'pending_signature'): ?>
        <div class="no-print loan-slip-confirm">
            <p class="hint">พิมพ์ใบนี้ให้ผู้ยืมเซ็นก่อนส่งมอบอุปกรณ์ จากนั้นพนักงานตรวจลายเซ็นและยืนยันในระบบ รายการนี้จะจองสต็อกไว้ระหว่างรอยืนยัน</p>
            <button type="button" class="btn btn-ghost" onclick="printIsolatedDocument('loanSlipPrint')">พิมพ์ใบยืม</button>
            <form method="post" class="loan-slip-confirm-form">
                <?= csrf_field() ?>
                <input type="hidden" name="code" value="<?= h($slipCode) ?>">
                <input type="hidden" name="action" value="confirm_handover">
                <label class="checkbox-inline">
                    <input type="checkbox" name="paper_signed" value="1" required>
                    ตรวจแล้วว่าผู้ยืมเซ็นชื่อในใบกระดาษและได้รับอุปกรณ์แล้ว
                </label>
                <button class="btn" type="submit">ยืนยันเซ็นและจ่ายของ</button>
            </form>
        </div>
    <?php else: ?>
        <p class="small-muted no-print">
            <?php if ($slip['confirmed_at']): ?>
                ยืนยันจ่ายของเมื่อ <?= h(date('d/m/Y H:i', strtotime((string) $slip['confirmed_at']))) ?>
            <?php endif; ?>
        </p>
        <button type="button" class="btn btn-ghost no-print" onclick="printIsolatedDocument('loanSlipPrint')">พิมพ์ใบยืม</button>
    <?php endif; ?>
</section>
<section class="panel no-print">
    <div class="panel-head wrap">
        <h2>ประวัติการคืนในใบงานนี้</h2>
        <span class="small-muted">ผู้ยืม: <?= h((string) $slip['borrower_name']) ?></span>
    </div>
    <?php if (!$returnHistory): ?>
        <p>ยังไม่มีรายการคืน</p>
    <?php else: ?>
        <?php foreach ($returnHistory as $returnEvent): ?>
            <article class="loan-return-card">
                <div class="loan-return-card-head">
                    <div class="loan-return-product">
                        <strong>ใบคืน <?= h($returnEvent['code']) ?></strong>
                        <span>รับคืนเมื่อ <?= h(date('d/m/Y H:i', strtotime($returnEvent['returned_at']))) ?></span>
                    </div>
                    <a class="btn btn-ghost btn-small" href="return_form.php?code=<?= rawurlencode($returnEvent['code']) ?>">เปิด / พิมพ์ใบคืน</a>
                </div>
                <div class="return-history-items">
                    <?php foreach ($returnEvent['items'] as $returnItem): ?>
                        <div class="return-history-item">
                            <div class="loan-return-product">
                                <strong><?= h((string) $returnItem['product_name']) ?></strong>
                                <span><?= number_format((float) $returnItem['qty'], 2) ?> <?= h((string) $returnItem['base_unit']) ?> · <?= $returnItem['disposition'] === 'repair' ? 'ส่งซ่อม' : 'คืนพร้อมใช้' ?></span>
                                <span>SKU: <?= h((string) $returnItem['sku']) ?> · ล็อต: <?= h((string) ($returnItem['lot_no'] ?: '-')) ?></span>
                                <span>หมายเหตุ: <?= h((string) ($returnItem['note'] ?: '-')) ?></span>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            </article>
        <?php endforeach; ?>
    <?php endif; ?>
</section>
<script src="assets/print.js"></script>
<?php if ($replacementMeta): ?>
    <section class="panel no-print">
        <div class="panel-head wrap"><h2>เพิ่มอุปกรณ์ทดแทน</h2></div>
        <p>ใช้เมื่ออุปกรณ์เดิมถูกส่งซ่อมและต้องจ่ายอุปกรณ์อื่นแทน ระบบจะตัดสต็อกและผูกของทดแทนไว้กับใบยืมเลขเดิม</p>
        <form method="post" class="stack">
            <?= csrf_field() ?>
            <input type="hidden" name="code" value="<?= h($slipCode) ?>">
            <input type="hidden" name="action" value="add_replacement">
            <input type="hidden" name="product_id" id="replacement_product_id">
            <label>ค้นหาอุปกรณ์ด้วยชื่อ, SKU หรือบาร์โค้ด
                <input type="search" id="replacement_product_search" autocomplete="off" placeholder="พิมพ์คำค้น แล้วเลือกอุปกรณ์ทดแทน">
            </label>
            <div id="replacement_search_results" class="loan-search-results" hidden></div>
            <div id="replacement_selected_product" class="small-muted">ยังไม่ได้เลือกอุปกรณ์ทดแทน</div>
            <div class="filter-grid">
                <label>หน่วย
                    <select name="unit_id" id="replacement_unit_id" required>
                        <option value="">-- เลือกอุปกรณ์ก่อน --</option>
                    </select>
                </label>
                <label>จำนวน
                    <input type="number" name="qty" min="0.01" step="0.01" value="1" required>
                </label>
                <label>ล็อต (ถ้ามี)
                    <input type="text" name="lot_no" id="replacement_lot_no" maxlength="80">
                </label>
            </div>
            <button type="submit" class="btn">บันทึกของทดแทนและตัดสต็อก</button>
        </form>
    </section>
    <script>
    (() => {
        const products = <?= json_encode($replacementMeta, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;
        const search = document.getElementById('replacement_product_search');
        const results = document.getElementById('replacement_search_results');
        const selectedId = document.getElementById('replacement_product_id');
        const selectedLabel = document.getElementById('replacement_selected_product');
        const unitSelect = document.getElementById('replacement_unit_id');
        const lotInput = document.getElementById('replacement_lot_no');
        if (!search || !results || !selectedId || !unitSelect || !lotInput) return;
        const escapeHtml = (value) => String(value)
            .replaceAll('&', '&amp;').replaceAll('<', '&lt;').replaceAll('>', '&gt;')
            .replaceAll('"', '&quot;').replaceAll("'", '&#39;');

        const selectProduct = (product) => {
            selectedId.value = String(product.id);
            selectedLabel.textContent = `${product.name} | คงเหลือ ${Number(product.stock).toFixed(2)}`;
            unitSelect.innerHTML = product.units.map((unit) =>
                `<option value="${unit.id}" ${String(unit.id) === String(product.default_unit_id) ? 'selected' : ''}>${escapeHtml(unit.name)} (x${Number(unit.factor).toFixed(4)})</option>`
            ).join('');
            lotInput.value = product.default_lot_no || '';
            search.value = '';
            results.replaceChildren();
            results.hidden = true;
        };

        search.addEventListener('input', () => {
            const query = search.value.trim().toLowerCase();
            results.replaceChildren();
            if (!query) {
                results.hidden = true;
                return;
            }
            const matches = Object.values(products).filter((product) =>
                [product.name, product.sku, product.barcode]
                    .some((value) => String(value || '').toLowerCase().includes(query))
            ).slice(0, 12);
            if (!matches.length) {
                results.textContent = 'ไม่พบอุปกรณ์ที่ตรงกับคำค้น';
                results.hidden = false;
                return;
            }
            matches.forEach((product) => {
                const button = document.createElement('button');
                button.type = 'button';
                button.className = 'loan-search-result';
                const imageBox = document.createElement('span');
                imageBox.className = 'loan-search-image';
                if (product.image) {
                    const image = document.createElement('img');
                    image.src = product.image;
                    image.alt = '';
                    image.addEventListener('error', () => {
                        imageBox.textContent = 'ไม่มีรูป';
                    }, { once: true });
                    imageBox.appendChild(image);
                } else {
                    imageBox.textContent = 'ไม่มีรูป';
                }
                const productInfo = document.createElement('span');
                productInfo.className = 'loan-search-result-text';
                productInfo.innerHTML = `<strong>${escapeHtml(product.name)}</strong><small>SKU: ${escapeHtml(product.sku)} | บาร์โค้ด: ${escapeHtml(product.barcode)} | คงเหลือ ${Number(product.stock).toFixed(2)}</small>`;
                button.append(imageBox, productInfo);
                button.addEventListener('click', () => selectProduct(product));
                results.appendChild(button);
            });
            results.hidden = false;
        });
    })();
    </script>
<?php endif; ?>
<?php require_once __DIR__ . '/templates/footer.php';
