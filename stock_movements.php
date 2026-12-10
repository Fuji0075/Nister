<?php

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/lib/helpers.php';
require_once __DIR__ . '/lib/auth.php';
require_once __DIR__ . '/lib/db.php';
require_once __DIR__ . '/lib/audit.php';
require_once __DIR__ . '/lib/alerts.php';

function product_current_stock(PDO $pdo, int $productId): float
{
    $stmt = $pdo->prepare("SELECT COALESCE(SUM(CASE WHEN movement_type = 'IN' THEN qty ELSE -qty END), 0) FROM stock_movements WHERE product_id = :product_id");
    $stmt->execute(['product_id' => $productId]);
    return (float) $stmt->fetchColumn();
}

function product_lot_stock(PDO $pdo, int $productId, string $lotNo): float
{
    $stmt = $pdo->prepare("
        SELECT COALESCE(SUM(CASE WHEN movement_type = 'IN' THEN qty ELSE -qty END), 0)
        FROM stock_movements
        WHERE product_id = :product_id
          AND lot_no = :lot_no
    ");
    $stmt->execute([
        'product_id' => $productId,
        'lot_no' => $lotNo,
    ]);
    return (float) $stmt->fetchColumn();
}

require_internal_user();
$pdo = db();
ensure_product_barcode_column($pdo);
ensure_product_default_lot_column($pdo);
ensure_product_units_table($pdo);
ensure_stock_movement_extensions($pdo);
ensure_admin_logs_table($pdo);
ensure_alert_tables($pdo);
$user = current_user();

if (request_method_is_post()) {
    verify_csrf_or_die();

    $productId = (int) ($_POST['product_id'] ?? 0);
    $movementType = (string) ($_POST['movement_type'] ?? '');
    $qtyInput = to_decimal($_POST['qty'] ?? 0);
    $unitId = (int) ($_POST['unit_id'] ?? 0);
    $movementDate = (string) ($_POST['movement_date'] ?? '');
    $referenceNo = trim((string) ($_POST['reference_no'] ?? ''));
    $note = trim((string) ($_POST['note'] ?? ''));
    $lotNo = trim((string) ($_POST['lot_no'] ?? ''));
    $expiryDateRaw = trim((string) ($_POST['expiry_date'] ?? ''));
    $redirectPath = 'stock_movements.php';
    try {
        if ($productId <= 0 || !in_array($movementType, ['IN', 'OUT'], true)) {
            throw new RuntimeException('สินค้า หรือประเภทการเคลื่อนไหวไม่ถูกต้อง');
        }

        if ($qtyInput <= 0) {
            throw new RuntimeException('จำนวนต้องมากกว่า 0');
        }

        if ($unitId <= 0) {
            throw new RuntimeException('กรุณาเลือกหน่วย');
        }

        if ($movementDate === '') {
            throw new RuntimeException('กรุณาระบุวันที่เคลื่อนไหว');
        }

        $parsedDate = strtotime($movementDate);
        if ($parsedDate === false) {
            throw new RuntimeException('รูปแบบวันที่เคลื่อนไหวไม่ถูกต้อง');
        }

        $expiryDate = null;
        if ($expiryDateRaw !== '') {
            $parsedExpiry = strtotime($expiryDateRaw);
            if ($parsedExpiry === false) {
                throw new RuntimeException('วันหมดอายุไม่ถูกต้อง');
            }
            $expiryDate = date('Y-m-d', $parsedExpiry);
        }

        $productStmt = $pdo->prepare('SELECT id, sku, barcode, name FROM products WHERE id = :id AND is_active = 1');
        $productStmt->execute(['id' => $productId]);
        $product = $productStmt->fetch();
        if (!$product) {
            throw new RuntimeException('ไม่พบสินค้า');
        }

        $unitStmt = $pdo->prepare('
            SELECT id, unit_name, factor_to_base
            FROM product_units
            WHERE id = :unit_id
              AND product_id = :product_id
            LIMIT 1
        ');
        $unitStmt->execute([
            'unit_id' => $unitId,
            'product_id' => $productId,
        ]);
        $unit = $unitStmt->fetch();
        if (!$unit) {
            throw new RuntimeException('หน่วยที่เลือกไม่ถูกต้องสำหรับสินค้านี้');
        }

        $unitFactor = (float) $unit['factor_to_base'];
        if ($unitFactor <= 0) {
            throw new RuntimeException('ตัวคูณหน่วยไม่ถูกต้อง');
        }
        $qtyBase = round($qtyInput * $unitFactor, 2);

        if ($movementType === 'OUT') {
            $currentStock = product_current_stock($pdo, $productId);
            if ($qtyBase > $currentStock) {
                throw new RuntimeException('สต็อกไม่พอ คงเหลือปัจจุบัน: ' . number_format($currentStock, 2));
            }

            if ($lotNo !== '') {
                $lotStock = product_lot_stock($pdo, $productId, $lotNo);
                if ($qtyBase > $lotStock) {
                    throw new RuntimeException('สต็อกในล็อตที่เลือกไม่พอ คงเหลือล็อตนี้: ' . number_format($lotStock, 2));
                }
            }
        }

        $stmt = $pdo->prepare('
            INSERT INTO stock_movements (
                product_id, movement_type, qty, qty_input, unit_name, unit_factor,
                movement_date, reference_no, note, lot_no, expiry_date, created_by
            )
            VALUES (
                :product_id, :movement_type, :qty, :qty_input, :unit_name, :unit_factor,
                :movement_date, :reference_no, :note, :lot_no, :expiry_date, :created_by
            )
        ');
        $stmt->execute([
            'product_id' => $productId,
            'movement_type' => $movementType,
            'qty' => $qtyBase,
            'qty_input' => $qtyInput,
            'unit_name' => $unit['unit_name'],
            'unit_factor' => $unitFactor,
            'movement_date' => date('Y-m-d H:i:s', $parsedDate),
            'reference_no' => $referenceNo !== '' ? $referenceNo : null,
            'note' => $note !== '' ? $note : null,
            'lot_no' => $lotNo !== '' ? $lotNo : null,
            'expiry_date' => $expiryDate,
            'created_by' => $user['id'],
        ]);

        log_admin_action('stock.movement.create', 'stock_movement', (int) $pdo->lastInsertId(), [
            'product_id' => $productId,
            'movement_type' => $movementType,
            'qty_input' => $qtyInput,
            'qty_base' => $qtyBase,
            'unit_name' => $unit['unit_name'],
            'lot_no' => $lotNo,
            'expiry_date' => $expiryDate,
            'reference_no' => $referenceNo,
        ]);

        trigger_low_stock_alerts($pdo);
        set_flash('success', 'บันทึกรายการเคลื่อนไหวเรียบร้อย');
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        set_flash('error', $e->getMessage());
    }

    redirect($redirectPath);
}

$products = $pdo->query('
    SELECT p.id, p.sku, p.barcode, p.default_lot_no, p.name,
           COALESCE(SUM(CASE WHEN sm.movement_type = "IN" THEN sm.qty ELSE -sm.qty END), 0) AS current_stock
    FROM products p
    LEFT JOIN stock_movements sm ON sm.product_id = p.id
    WHERE p.is_active = 1
    GROUP BY p.id, p.sku, p.barcode, p.default_lot_no, p.name
    ORDER BY p.name ASC
')->fetchAll();

$productUnits = $pdo->query('
    SELECT pu.id, pu.product_id, pu.unit_name, pu.factor_to_base, pu.is_base
    FROM product_units pu
    INNER JOIN products p ON p.id = pu.product_id
    WHERE p.is_active = 1
    ORDER BY pu.product_id ASC, pu.is_base DESC, pu.factor_to_base ASC
')->fetchAll();

$unitsByProduct = [];
foreach ($productUnits as $unitRow) {
    $pid = (int) $unitRow['product_id'];
    $unitsByProduct[$pid][] = [
        'id' => (int) $unitRow['id'],
        'name' => (string) $unitRow['unit_name'],
        'factor' => (float) $unitRow['factor_to_base'],
        'is_base' => (int) $unitRow['is_base'] === 1,
    ];
}

$barcodeLookup = [];
$barcodeMeta = [];
foreach ($products as $product) {
    $productId = (int) $product['id'];
    $barcode = strtolower(trim((string) ($product['barcode'] ?? '')));
    $sku = strtolower(trim((string) $product['sku']));
    $productUnitsForRow = $unitsByProduct[$productId] ?? [];
    $defaultUnitId = 0;
    foreach ($productUnitsForRow as $unitRow) {
        if (!empty($unitRow['is_base'])) {
            $defaultUnitId = (int) $unitRow['id'];
            break;
        }
    }
    if ($defaultUnitId === 0 && $productUnitsForRow) {
        $defaultUnitId = (int) $productUnitsForRow[0]['id'];
    }

    $barcodeMeta[(string) $productId] = [
        'name' => (string) $product['name'],
        'sku' => (string) $product['sku'],
        'barcode' => (string) ($product['barcode'] ?: $product['sku']),
        'default_lot_no' => (string) ($product['default_lot_no'] ?? ''),
        'stock' => (float) $product['current_stock'],
        'default_unit_id' => $defaultUnitId,
        'units' => $productUnitsForRow,
    ];

    if ($barcode !== '') {
        $barcodeLookup[$barcode] = $productId;
    }
    if ($sku !== '') {
        $barcodeLookup[$sku] = $productId;
    }
}

$prefillProductValue = $_GET['select_product'] ?? 0;
$prefillProductId = is_scalar($prefillProductValue) ? (int) $prefillProductValue : 0;
if (!isset($barcodeMeta[(string) $prefillProductId])) {
    $prefillProductId = 0;
}

$quickPickProducts = $products;
usort($quickPickProducts, static function (array $a, array $b): int {
    $stockCompare = (float) $b['current_stock'] <=> (float) $a['current_stock'];
    if ($stockCompare !== 0) {
        return $stockCompare;
    }
    return strcasecmp((string) $a['name'], (string) $b['name']);
});
$quickPickProducts = array_slice($quickPickProducts, 0, 24);

$filterProductId = (int) ($_GET['product_id'] ?? 0);
$filterType = (string) ($_GET['movement_type'] ?? '');
$filterFrom = (string) ($_GET['date_from'] ?? date('Y-m-01'));
$filterTo = (string) ($_GET['date_to'] ?? date('Y-m-d'));

$where = [
    'sm.loan_slip_id IS NULL',
    'sm.is_returnable = 0',
    "COALESCE(sm.reference_no, '') NOT LIKE 'RET-%'",
    "COALESCE(sm.reference_no, '') NOT LIKE 'RPR-%'",
];
$params = [];

if ($filterProductId > 0) {
    $where[] = 'sm.product_id = :filter_product_id';
    $params['filter_product_id'] = $filterProductId;
}

if (in_array($filterType, ['IN', 'OUT'], true)) {
    $where[] = 'sm.movement_type = :filter_type';
    $params['filter_type'] = $filterType;
}

if ($filterFrom !== '') {
    $where[] = 'sm.movement_date >= :filter_from';
    $params['filter_from'] = $filterFrom . ' 00:00:00';
}

if ($filterTo !== '') {
    $where[] = 'sm.movement_date <= :filter_to';
    $params['filter_to'] = $filterTo . ' 23:59:59';
}

$sql = '
    SELECT sm.id, sm.movement_type, sm.qty, sm.qty_input, sm.unit_name, sm.unit_factor,
           sm.movement_date, sm.reference_no, sm.note, sm.lot_no, sm.expiry_date,
           sm.borrower_name, sm.is_returnable, sm.return_due_date, sm.returned_qty,
           p.sku, p.barcode, p.name AS product_name, u.full_name
    FROM stock_movements sm
    INNER JOIN products p ON p.id = sm.product_id
    LEFT JOIN users u ON u.id = sm.created_by
    WHERE ' . implode(' AND ', $where) . '
    ORDER BY sm.movement_date DESC, sm.id DESC
    LIMIT 500
';
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$movements = $stmt->fetchAll();

$pageTitle = 'รับเข้า/จ่ายออก';
require_once __DIR__ . '/templates/header.php';
?>
<section class="split-grid">
    <article class="panel">
        <div class="panel-head wrap">
            <h1>รับเข้า / เบิกออก</h1>
            <a class="btn btn-ghost btn-small" href="stock_batch.php">รับเข้า/จ่ายออกแบบชุด</a>
            <a class="btn btn-ghost btn-small" href="loans.php">ยืมอุปกรณ์</a>
        </div>
        <form method="post" class="stack" id="movement-entry-form">
            <?= csrf_field() ?>

            <label>สแกนบาร์โค้ด
                <input type="text" id="barcode_scan" placeholder="สแกนบาร์โค้ดแล้วกด Enter" autocomplete="off">
            </label>
            <div id="barcode_feedback" class="small-muted">สามารถสแกนบาร์โค้ดหรือ SKU เพื่อเลือกสินค้าอัตโนมัติ</div>

            <label>พิมพ์ค้นหาสินค้า
                <input type="text" id="product_quick_search" list="product_quick_list" placeholder="พิมพ์ชื่อสินค้า, SKU หรือบาร์โค้ด แล้วกด Enter" autocomplete="off">
            </label>
            <datalist id="product_quick_list">
                <?php foreach ($products as $product): ?>
                    <option value="<?= h((string) $product['name']) ?>" label="SKU: <?= h((string) $product['sku']) ?> | บาร์โค้ด: <?= h((string) ($product['barcode'] ?: $product['sku'])) ?>"></option>
                <?php endforeach; ?>
            </datalist>
            <div class="small-muted">พิมพ์ข้อความบางส่วนได้ เช่น ชื่อสินค้า หรือ SKU ระบบจะช่วยจับคู่ให้อัตโนมัติ</div>

            <?php if ($quickPickProducts): ?>
                <div class="card quick-pick-box">
                    <div class="panel-head wrap">
                        <h2>ติ๊กเลือกด่วน</h2>
                        <small class="small-muted">แสดง 24 รายการที่สต็อกสูงสุด</small>
                    </div>
                    <div class="quick-pick-grid">
                        <?php foreach ($quickPickProducts as $product): ?>
                            <label class="quick-pick-item">
                                <input type="checkbox" class="quick-product-check" value="<?= (int) $product['id'] ?>">
                                <span>
                                    <?= h((string) $product['name']) ?>
                                    <small>SKU: <?= h((string) $product['sku']) ?> | คงเหลือ <?= number_format((float) $product['current_stock'], 2) ?></small>
                                </span>
                            </label>
                        <?php endforeach; ?>
                    </div>
                </div>
            <?php endif; ?>

            <label>สินค้า
                <select name="product_id" id="product_id" required>
                    <option value="">-- เลือกสินค้า --</option>
                    <?php foreach ($products as $product): ?>
                        <option value="<?= (int) $product['id'] ?>" <?= (int) $product['id'] === $prefillProductId ? 'selected' : '' ?>>
                            <?= h($product['name']) ?> (SKU: <?= h($product['sku']) ?> | บาร์โค้ด: <?= h((string) ($product['barcode'] ?: $product['sku'])) ?>) - คงเหลือ <?= number_format((float) $product['current_stock'], 2) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </label>

            <label>หน่วย
                <select name="unit_id" id="unit_id" required>
                    <option value="">-- เลือกหน่วย --</option>
                </select>
            </label>

            <label>ประเภทการเคลื่อนไหว
                <select name="movement_type" id="movement_type" required>
                    <option value="IN">รับเข้า</option>
                    <option value="OUT">เบิกออก</option>
                </select>
            </label>

            <label>จำนวน
                <input type="number" name="qty" min="0.01" step="0.01" inputmode="decimal" placeholder="เช่น 5" required>
            </label>
            <div class="hint">ใส่จำนวนตามหน่วยที่เลือกด้านบน รองรับจำนวนทศนิยมได้</div>

            <label>เลขล็อต (ถ้ามี)
                <input type="text" name="lot_no" id="lot_no" maxlength="80" placeholder="เช่น LOT-20260215-A">
            </label>

            <label>วันหมดอายุ (ถ้ามี)
                <input type="date" name="expiry_date">
            </label>

            <label>วันที่เคลื่อนไหว
                <input type="datetime-local" name="movement_date" value="<?= h(date('Y-m-d\\TH:i')) ?>" required>
            </label>

            <label>เลขอ้างอิง
                <input type="text" name="reference_no" maxlength="80" placeholder="เช่น PO-2026-001">
            </label>

            <label>หมายเหตุ
                <textarea name="note" rows="3" maxlength="255" placeholder="รายละเอียดเพิ่มเติม (ถ้ามี)"></textarea>
            </label>

            <button class="btn" type="submit">บันทึกรายการ</button>
        </form>
    </article>

    <article class="panel">
        <h2>ประวัติการเคลื่อนไหว</h2>

        <form method="get" class="filter-grid">
            <label>สินค้า
                <select name="product_id">
                    <option value="0">ทั้งหมด</option>
                    <?php foreach ($products as $product): ?>
                        <option value="<?= (int) $product['id'] ?>" <?= $filterProductId === (int) $product['id'] ? 'selected' : '' ?>>
                            <?= h($product['name']) ?> (<?= h((string) ($product['barcode'] ?: $product['sku'])) ?>)
                        </option>
                    <?php endforeach; ?>
                </select>
            </label>

            <label>ประเภท
                <select name="movement_type">
                    <option value="" <?= $filterType === '' ? 'selected' : '' ?>>ทั้งหมด</option>
                    <option value="IN" <?= $filterType === 'IN' ? 'selected' : '' ?>>รับเข้า</option>
                    <option value="OUT" <?= $filterType === 'OUT' ? 'selected' : '' ?>>เบิกออก</option>
                </select>
            </label>

            <label>จากวันที่
                <input type="date" name="date_from" value="<?= h($filterFrom) ?>">
            </label>

            <label>ถึงวันที่
                <input type="date" name="date_to" value="<?= h($filterTo) ?>">
            </label>

            <div class="row gap-sm align-end">
                <button class="btn btn-small" type="submit">กรอง</button>
                <a class="btn btn-ghost btn-small" href="stock_movements.php">ล้างค่า</a>
            </div>
        </form>

        <div class="table-wrap">
            <table>
            <thead>
                <tr>
                    <th>วันที่</th>
                    <th>สินค้า</th>
                    <th>ประเภท</th>
                    <th class="text-right">จำนวน</th>
                    <th>ล็อต / วันหมดอายุ</th>
                    <th>เลขอ้างอิง</th>
                    <th>ผู้เบิก / กำหนดคืน</th>
                    <th>ผู้บันทึก</th>
                </tr>
            </thead>
            <tbody>
                <?php if (!$movements): ?>
                    <tr><td colspan="8" class="text-center">ไม่พบรายการเคลื่อนไหว</td></tr>
                <?php else: ?>
                        <?php foreach ($movements as $row): ?>
                            <?php
                            $qtyInput = $row['qty_input'] !== null ? (float) $row['qty_input'] : (float) $row['qty'];
                            $unitName = (string) ($row['unit_name'] ?: '');
                            $baseQty = (float) $row['qty'];
                            ?>
                            <tr>
                                <td><?= h(date('d/m/Y H:i', strtotime($row['movement_date']))) ?></td>
                                <td>
                                    <?= h($row['product_name']) ?> (<?= h((string) ($row['barcode'] ?: $row['sku'])) ?>)
                                    <?php if (!empty($row['note'])): ?>
                                        <div class="small-muted"><?= h($row['note']) ?></div>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <span class="badge <?= $row['movement_type'] === 'IN' ? 'badge-in' : 'badge-out' ?>">
                                        <?= movement_type_label((string) $row['movement_type']) ?>
                                    </span>
                                </td>
                                <td class="text-right">
                                    <?= number_format($qtyInput, 2) ?> <?= h($unitName) ?>
                                    <?php if ((float) ($row['unit_factor'] ?? 1) !== 1.0): ?>
                                        <div class="small-muted">(หน่วยหลัก: <?= number_format($baseQty, 2) ?>)</div>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php if (!empty($row['lot_no'])): ?>
                                        <div>ล็อต: <?= h($row['lot_no']) ?></div>
                                    <?php endif; ?>
                                    <?php if (!empty($row['expiry_date'])): ?>
                                        <div class="small-muted">หมดอายุ: <?= h(date('d/m/Y', strtotime($row['expiry_date']))) ?></div>
                                    <?php endif; ?>
                                    <?php if (empty($row['lot_no']) && empty($row['expiry_date'])): ?>
                                        -
                                    <?php endif; ?>
                                </td>
                                <td><?= h((string) $row['reference_no']) ?></td>
                                <td>
                                    <?php if ($row['movement_type'] === 'OUT'): ?>
                                        <?= h((string) ($row['borrower_name'] ?: '-')) ?>
                                        <?php if ((int) $row['is_returnable'] === 1): ?>
                                            <div class="small-muted">คืนภายใน <?= h(date('d/m/Y', strtotime((string) $row['return_due_date']))) ?></div>
                                            <div class="small-muted">คืนแล้ว <?= number_format((float) $row['returned_qty'], 2) ?> / <?= number_format((float) $row['qty'], 2) ?> หน่วยหลัก</div>
                                        <?php endif; ?>
                                    <?php else: ?>
                                        -
                                    <?php endif; ?>
                                </td>
                                <td><?= h($row['full_name'] ?? '-') ?></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </article>
</section>
<script>
(() => {
    const barcodeInput = document.getElementById('barcode_scan');
    const quickSearchInput = document.getElementById('product_quick_search');
    const feedback = document.getElementById('barcode_feedback');
    const productSelect = document.getElementById('product_id');
    const unitSelect = document.getElementById('unit_id');
    const lotInput = document.getElementById('lot_no');
    const quickChecks = Array.from(document.querySelectorAll('.quick-product-check'));
    if (!barcodeInput || !feedback || !productSelect || !unitSelect || !lotInput) {
        return;
    }

    const lookup = <?= json_encode($barcodeLookup, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;
    const meta = <?= json_encode($barcodeMeta, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;

    const setFeedback = (text, isError = false) => {
        feedback.textContent = text;
        feedback.style.color = isError ? '#b91c1c' : '#667085';
    };

    const syncQuickChecks = (productId) => {
        quickChecks.forEach((check) => {
            check.checked = productId !== '' && String(check.value) === String(productId);
        });
    };

    const populateUnitOptions = (productId, selectedUnitId = null) => {
        unitSelect.innerHTML = '';
        const row = meta[String(productId)];
        if (!row || !Array.isArray(row.units) || row.units.length === 0) {
            const opt = document.createElement('option');
            opt.value = '';
            opt.textContent = '-- เลือกหน่วย --';
            unitSelect.appendChild(opt);
            return;
        }

        row.units.forEach((unit) => {
            const opt = document.createElement('option');
            opt.value = String(unit.id);
            opt.textContent = `${unit.name} (x${Number(unit.factor).toFixed(4)} หน่วยหลัก)`;
            if (selectedUnitId && String(unit.id) === String(selectedUnitId)) {
                opt.selected = true;
            }
            unitSelect.appendChild(opt);
        });

        if (!selectedUnitId) {
            const defaultUnit = row.default_unit_id ? String(row.default_unit_id) : '';
            if (defaultUnit !== '') {
                unitSelect.value = defaultUnit;
            }
        }
    };

    const resolveTypedProductId = (rawValue) => {
        const raw = String(rawValue || '').trim().toLowerCase();
        if (raw === '') {
            return null;
        }

        if (lookup[raw]) {
            return String(lookup[raw]);
        }

        const entries = Object.entries(meta);
        for (const [productId, row] of entries) {
            const name = String(row.name || '').toLowerCase();
            const sku = String(row.sku || '').toLowerCase();
            const barcode = String(row.barcode || '').toLowerCase();
            if (name.includes(raw) || sku.includes(raw) || barcode.includes(raw)) {
                return productId;
            }
        }

        return null;
    };

    const selectProductById = (productId, preferredUnitId = null) => {
        const normalizedId = String(productId || '').trim();
        if (normalizedId === '' || !meta[normalizedId]) {
            return false;
        }

        const row = meta[normalizedId];
        productSelect.value = normalizedId;
        populateUnitOptions(normalizedId, preferredUnitId || row.default_unit_id || null);
        lotInput.value = String(row.default_lot_no || '');
        syncQuickChecks(normalizedId);
        setFeedback(`เลือกแล้ว: ${row.name} | บาร์โค้ด: ${row.barcode} | คงเหลือ: ${Number(row.stock).toFixed(2)}`);
        return true;
    };

    const applyCode = (keepFocus = false) => {
        const raw = barcodeInput.value.trim().toLowerCase();
        if (raw === '') {
            setFeedback('สามารถสแกนบาร์โค้ดหรือ SKU เพื่อเลือกสินค้าอัตโนมัติ');
            return;
        }

        const productId = resolveTypedProductId(raw);
        if (!productId) {
            setFeedback('ไม่พบสินค้าที่ตรงกับข้อมูลที่พิมพ์', true);
            return;
        }

        selectProductById(productId);
        if (keepFocus) {
            barcodeInput.focus();
            barcodeInput.select();
        }
    };

    const applyQuickSearch = (keepFocus = false) => {
        if (!quickSearchInput) {
            return;
        }
        const productId = resolveTypedProductId(quickSearchInput.value);
        if (!productId) {
            setFeedback('ไม่พบสินค้าที่ตรงกับคำค้น', true);
            return;
        }

        if (selectProductById(productId) && keepFocus) {
            quickSearchInput.focus();
            quickSearchInput.select();
        }
    };

    productSelect.addEventListener('change', () => {
        const productId = productSelect.value;
        if (!productId) {
            populateUnitOptions(null);
            lotInput.value = '';
            syncQuickChecks('');
            return;
        }
        const row = meta[String(productId)];
        populateUnitOptions(productId, row ? row.default_unit_id : null);
        lotInput.value = String((row && row.default_lot_no) ? row.default_lot_no : '');
        syncQuickChecks(productId);
    });

    barcodeInput.addEventListener('keydown', (event) => {
        if (event.key === 'Enter') {
            event.preventDefault();
            applyCode(true);
        }
    });

    barcodeInput.addEventListener('blur', () => {
        if (barcodeInput.value.trim() !== '') {
            applyCode(false);
        }
    });

    if (quickSearchInput) {
        quickSearchInput.addEventListener('keydown', (event) => {
            if (event.key === 'Enter') {
                event.preventDefault();
                applyQuickSearch(true);
            }
        });

        quickSearchInput.addEventListener('blur', () => {
            if (quickSearchInput.value.trim() !== '') {
                applyQuickSearch(false);
            }
        });
    }

    quickChecks.forEach((check) => {
        check.addEventListener('change', () => {
            if (!check.checked) {
                return;
            }
            selectProductById(check.value);
        });
    });

    if (<?= (int) $prefillProductId ?> > 0) {
        selectProductById(<?= (int) $prefillProductId ?>);
    } else {
        barcodeInput.focus();
    }
})();
</script>
<?php require_once __DIR__ . '/templates/footer.php';
