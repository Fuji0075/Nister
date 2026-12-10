<?php

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/lib/helpers.php';
require_once __DIR__ . '/lib/auth.php';
require_once __DIR__ . '/lib/db.php';
require_once __DIR__ . '/lib/audit.php';
require_once __DIR__ . '/lib/alerts.php';

function batch_product_stock(PDO $pdo, int $productId): float
{
    $stmt = $pdo->prepare("SELECT COALESCE(SUM(CASE WHEN movement_type = 'IN' THEN qty ELSE -qty END), 0) FROM stock_movements WHERE product_id = :product_id");
    $stmt->execute(['product_id' => $productId]);
    return (float) $stmt->fetchColumn();
}

function batch_lot_stock(PDO $pdo, int $productId, string $lotNo): float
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

$products = $pdo->query('
    SELECT p.id, p.sku, p.barcode, p.default_lot_no, p.name,
           COALESCE(SUM(CASE WHEN sm.movement_type = "IN" THEN sm.qty ELSE -sm.qty END), 0) AS current_stock
    FROM products p
    LEFT JOIN stock_movements sm ON sm.product_id = p.id
    WHERE p.is_active = 1
    GROUP BY p.id, p.sku, p.barcode, p.default_lot_no, p.name
    ORDER BY p.name ASC
')->fetchAll();

$unitsRows = $pdo->query('
    SELECT pu.id, pu.product_id, pu.unit_name, pu.factor_to_base, pu.is_base
    FROM product_units pu
    INNER JOIN products p ON p.id = pu.product_id
    WHERE p.is_active = 1
    ORDER BY pu.product_id ASC, pu.is_base DESC, pu.factor_to_base ASC
')->fetchAll();

$productMap = [];
foreach ($products as $product) {
    $pid = (int) $product['id'];
    $productMap[$pid] = $product;
}

$unitsByProduct = [];
foreach ($unitsRows as $unit) {
    $pid = (int) $unit['product_id'];
    $unitsByProduct[$pid][] = [
        'id' => (int) $unit['id'],
        'name' => (string) $unit['unit_name'],
        'factor' => (float) $unit['factor_to_base'],
        'is_base' => (int) $unit['is_base'] === 1,
    ];
}

$barcodeLookup = [];
$productMeta = [];
foreach ($products as $product) {
    $productId = (int) $product['id'];
    $barcode = strtolower(trim((string) ($product['barcode'] ?? '')));
    $sku = strtolower(trim((string) $product['sku']));
    $units = $unitsByProduct[$productId] ?? [];

    $defaultUnitId = 0;
    foreach ($units as $unit) {
        if (!empty($unit['is_base'])) {
            $defaultUnitId = (int) $unit['id'];
            break;
        }
    }
    if ($defaultUnitId === 0 && $units) {
        $defaultUnitId = (int) $units[0]['id'];
    }

    $productMeta[(string) $productId] = [
        'id' => $productId,
        'name' => (string) $product['name'],
        'sku' => (string) $product['sku'],
        'barcode' => (string) ($product['barcode'] ?: $product['sku']),
        'default_lot_no' => (string) ($product['default_lot_no'] ?? ''),
        'stock' => (float) $product['current_stock'],
        'default_unit_id' => $defaultUnitId,
        'units' => $units,
    ];

    if ($barcode !== '') {
        $barcodeLookup[$barcode] = $productId;
    }
    if ($sku !== '') {
        $barcodeLookup[$sku] = $productId;
    }
}

if (request_method_is_post()) {
    verify_csrf_or_die();

    $movementType = (string) ($_POST['movement_type'] ?? '');
    $movementDate = (string) ($_POST['movement_date'] ?? '');
    $referenceNo = trim((string) ($_POST['reference_no'] ?? ''));
    $note = trim((string) ($_POST['note'] ?? ''));
    $lineProductIds = $_POST['line_product_id'] ?? [];
    $lineUnitIds = $_POST['line_unit_id'] ?? [];
    $lineQtys = $_POST['line_qty'] ?? [];
    $lineLotNos = $_POST['line_lot_no'] ?? [];
    $lineExpiryDates = $_POST['line_expiry_date'] ?? [];

    $redirectPath = 'stock_batch.php';
    try {
        if (!in_array($movementType, ['IN', 'OUT'], true)) {
            throw new RuntimeException('ประเภทการเคลื่อนไหวไม่ถูกต้อง');
        }

        $parsedMovementDate = strtotime($movementDate);
        if ($movementDate === '' || $parsedMovementDate === false) {
            throw new RuntimeException('วันที่เคลื่อนไหวไม่ถูกต้อง');
        }

        $lineCount = max(
            count((array) $lineProductIds),
            count((array) $lineUnitIds),
            count((array) $lineQtys),
            count((array) $lineLotNos),
            count((array) $lineExpiryDates)
        );

        $lines = [];
        $outDemandByProduct = [];
        $outDemandByLot = [];

        for ($i = 0; $i < $lineCount; $i++) {
            $productId = (int) ($lineProductIds[$i] ?? 0);
            $unitId = (int) ($lineUnitIds[$i] ?? 0);
            $qtyInput = to_decimal($lineQtys[$i] ?? 0);
            $lotNo = trim((string) ($lineLotNos[$i] ?? ''));
            $expiryRaw = trim((string) ($lineExpiryDates[$i] ?? ''));

            if ($productId <= 0 && $unitId <= 0 && $qtyInput <= 0 && $lotNo === '' && $expiryRaw === '') {
                continue;
            }

            if ($productId <= 0) {
                throw new RuntimeException('บรรทัดที่ ' . ($i + 1) . ': กรุณาเลือกสินค้า');
            }
            if ($unitId <= 0) {
                throw new RuntimeException('บรรทัดที่ ' . ($i + 1) . ': กรุณาเลือกหน่วย');
            }
            if ($qtyInput <= 0) {
                throw new RuntimeException('บรรทัดที่ ' . ($i + 1) . ': จำนวนต้องมากกว่า 0');
            }

            if (!isset($productMap[$productId])) {
                throw new RuntimeException('บรรทัดที่ ' . ($i + 1) . ': ไม่พบสินค้า');
            }

            $unitFound = null;
            foreach ($unitsByProduct[$productId] ?? [] as $unitItem) {
                if ((int) $unitItem['id'] === $unitId) {
                    $unitFound = $unitItem;
                    break;
                }
            }
            if (!$unitFound) {
                throw new RuntimeException('บรรทัดที่ ' . ($i + 1) . ': หน่วยไม่ถูกต้องสำหรับสินค้านี้');
            }

            $factor = (float) $unitFound['factor'];
            if ($factor <= 0) {
                throw new RuntimeException('บรรทัดที่ ' . ($i + 1) . ': ตัวคูณหน่วยไม่ถูกต้อง');
            }

            $qtyBase = round($qtyInput * $factor, 2);
            $expiryDate = null;
            if ($expiryRaw !== '') {
                $parsedExpiry = strtotime($expiryRaw);
                if ($parsedExpiry === false) {
                    throw new RuntimeException('บรรทัดที่ ' . ($i + 1) . ': วันหมดอายุไม่ถูกต้อง');
                }
                $expiryDate = date('Y-m-d', $parsedExpiry);
            }

            $lines[] = [
                'product_id' => $productId,
                'unit_id' => $unitId,
                'unit_name' => $unitFound['name'],
                'unit_factor' => $factor,
                'qty_input' => $qtyInput,
                'qty_base' => $qtyBase,
                'lot_no' => $lotNo !== '' ? $lotNo : null,
                'expiry_date' => $expiryDate,
            ];

            if ($movementType === 'OUT') {
                $outDemandByProduct[$productId] = ($outDemandByProduct[$productId] ?? 0) + $qtyBase;
                if ($lotNo !== '') {
                    $lotKey = $productId . '|' . $lotNo;
                    $outDemandByLot[$lotKey] = ($outDemandByLot[$lotKey] ?? 0) + $qtyBase;
                }
            }
        }

        if (!$lines) {
            throw new RuntimeException('กรุณาเพิ่มอย่างน้อย 1 รายการ');
        }

        if ($movementType === 'OUT') {
            foreach ($outDemandByProduct as $pid => $qtyNeeded) {
                $stock = batch_product_stock($pdo, (int) $pid);
                if ($qtyNeeded > $stock) {
                    $name = $productMap[(int) $pid]['name'] ?? ('สินค้า #' . $pid);
                    throw new RuntimeException("สต็อกของ {$name} ไม่พอ ต้องการ {$qtyNeeded}, คงเหลือ {$stock}");
                }
            }

            foreach ($outDemandByLot as $key => $qtyNeeded) {
                [$pid, $lotNo] = explode('|', $key, 2);
                $stock = batch_lot_stock($pdo, (int) $pid, $lotNo);
                if ($qtyNeeded > $stock) {
                    $name = $productMap[(int) $pid]['name'] ?? ('สินค้า #' . $pid);
                    throw new RuntimeException("สต็อกในล็อต {$lotNo} ของ {$name} ไม่พอ ต้องการ {$qtyNeeded}, คงเหลือ {$stock}");
                }
            }
        }

        if ($referenceNo === '') {
            $referenceNo = 'BATCH-' . date('Ymd-His');
        }

        $pdo->beginTransaction();
        $insert = $pdo->prepare('
            INSERT INTO stock_movements (
                product_id, movement_type, qty, qty_input, unit_name, unit_factor,
                movement_date, reference_no, note, lot_no, expiry_date, created_by
            )
            VALUES (
                :product_id, :movement_type, :qty, :qty_input, :unit_name, :unit_factor,
                :movement_date, :reference_no, :note, :lot_no, :expiry_date, :created_by
            )
        ');

        foreach ($lines as $line) {
            $insert->execute([
                'product_id' => $line['product_id'],
                'movement_type' => $movementType,
                'qty' => $line['qty_base'],
                'qty_input' => $line['qty_input'],
                'unit_name' => $line['unit_name'],
                'unit_factor' => $line['unit_factor'],
                'movement_date' => date('Y-m-d H:i:s', $parsedMovementDate),
                'reference_no' => $referenceNo,
                'note' => $note !== '' ? $note : null,
                'lot_no' => $line['lot_no'],
                'expiry_date' => $line['expiry_date'],
                'created_by' => $user['id'],
            ]);
        }

        $pdo->commit();
        log_admin_action('stock.movement.batch_create', 'stock_movement', null, [
            'movement_type' => $movementType,
            'reference_no' => $referenceNo,
            'line_count' => count($lines),
            'movement_date' => date('Y-m-d H:i:s', $parsedMovementDate),
        ]);
        trigger_low_stock_alerts($pdo);
        set_flash('success', 'บันทึกรายการแบบชุดเรียบร้อย เลขอ้างอิง: ' . $referenceNo . ' (' . count($lines) . ' รายการ)');
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        set_flash('error', $e->getMessage());
    }

    redirect($redirectPath);
}

$pageTitle = 'รับเข้า/เบิกออกแบบชุด';
require_once __DIR__ . '/templates/header.php';
?>
<section class="panel">
    <div class="panel-head wrap">
        <h1>รับเข้า/เบิกออกแบบชุด (สแกนต่อเนื่อง)</h1>
        <a class="btn btn-ghost btn-small" href="stock_movements.php">กลับไปบันทึกรายการเดี่ยว</a>
    </div>

    <form method="post" class="stack">
        <?= csrf_field() ?>

        <div class="filter-grid">
            <label>ประเภทการเคลื่อนไหว
                <select name="movement_type" id="batch_movement_type" required>
                    <option value="IN">รับเข้า</option>
                    <option value="OUT">เบิกออก</option>
                </select>
            </label>

            <label>วันที่เคลื่อนไหว
                <input type="datetime-local" name="movement_date" value="<?= h(date('Y-m-d\\TH:i')) ?>" required>
            </label>

            <label>เลขอ้างอิง
                <input type="text" name="reference_no" maxlength="80" placeholder="เว้นว่างเพื่อให้ระบบสร้างเลข BATCH อัตโนมัติ">
            </label>
        </div>

        <label>หมายเหตุ
            <textarea name="note" rows="2" maxlength="255" placeholder="หมายเหตุสำหรับชุดรายการนี้ (ถ้ามี)"></textarea>
        </label>

        <label>สแกนบาร์โค้ด
            <input type="text" id="batch_barcode_scan" placeholder="สแกนบาร์โค้ดแล้วกด Enter" autocomplete="off">
        </label>
        <div id="batch_scan_feedback" class="small-muted">สแกนบาร์โค้ด/SKU ต่อเนื่องเพื่อเพิ่มหลายรายการอย่างรวดเร็ว</div>

        <div class="row gap-sm">
            <button type="button" id="add_line_btn" class="btn btn-ghost btn-small">+ เพิ่มบรรทัดเอง</button>
        </div>

        <div class="table-wrap">
            <table id="batch_lines_table">
                <thead>
                    <tr>
                        <th style="min-width: 260px;">สินค้า</th>
                        <th style="min-width: 150px;">หน่วย</th>
                        <th style="min-width: 120px;">จำนวน</th>
                        <th style="min-width: 140px;">เลขล็อต</th>
                        <th style="min-width: 150px;">วันหมดอายุ</th>
                        <th>ลบ</th>
                    </tr>
                </thead>
                <tbody id="batch_lines_body"></tbody>
            </table>
        </div>

        <button class="btn" type="submit">บันทึกรายการแบบชุด</button>
    </form>
</section>
<script>
(() => {
    const barcodeInput = document.getElementById('batch_barcode_scan');
    const feedback = document.getElementById('batch_scan_feedback');
    const addLineBtn = document.getElementById('add_line_btn');
    const linesBody = document.getElementById('batch_lines_body');
    if (!barcodeInput || !feedback || !addLineBtn || !linesBody) {
        return;
    }

    const barcodeLookup = <?= json_encode($barcodeLookup, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;
    const productMeta = <?= json_encode($productMeta, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;

    const setFeedback = (text, isError = false) => {
        feedback.textContent = text;
        feedback.style.color = isError ? '#b91c1c' : '#667085';
    };

    const escapeHtml = (value) => String(value)
        .replaceAll('&', '&amp;')
        .replaceAll('<', '&lt;')
        .replaceAll('>', '&gt;')
        .replaceAll('"', '&quot;')
        .replaceAll("'", '&#39;');

    const productOptionsHtml = () => {
        let html = '<option value="">-- เลือกสินค้า --</option>';
        Object.values(productMeta).forEach((p) => {
            html += `<option value="${p.id}">${escapeHtml(p.name)} (SKU: ${escapeHtml(p.sku)} | บาร์โค้ด: ${escapeHtml(p.barcode)})</option>`;
        });
        return html;
    };

    const unitOptionsHtml = (productId, selectedUnitId = null) => {
        const p = productMeta[String(productId)];
        if (!p || !Array.isArray(p.units)) {
            return '<option value="">-- เลือกหน่วย --</option>';
        }

        let html = '';
        p.units.forEach((u) => {
            const selected = String(selectedUnitId ?? '') === String(u.id) ? 'selected' : '';
            html += `<option value="${u.id}" ${selected}>${escapeHtml(u.name)} (x${Number(u.factor).toFixed(4)} หน่วยหลัก)</option>`;
        });
        return html;
    };

    const createRow = (productId = '', qty = '1', lotNo = '') => {
        const tr = document.createElement('tr');
        const selectedMeta = productMeta[String(productId)] || null;
        const defaultUnitId = selectedMeta ? selectedMeta.default_unit_id : null;
        const defaultLotNo = lotNo !== '' ? lotNo : (selectedMeta ? String(selectedMeta.default_lot_no || '') : '');

        tr.innerHTML = `
            <td>
                <select name="line_product_id[]" class="line-product-select" required>
                    ${productOptionsHtml()}
                </select>
                <div class="small-muted line-meta"></div>
            </td>
            <td>
                <select name="line_unit_id[]" class="line-unit-select" required>
                    ${productId ? unitOptionsHtml(productId, defaultUnitId) : '<option value="">-- เลือกหน่วย --</option>'}
                </select>
            </td>
            <td>
                <input type="number" name="line_qty[]" min="0.01" step="0.01" inputmode="decimal" placeholder="จำนวน" value="${qty}" required>
            </td>
            <td>
                <input type="text" name="line_lot_no[]" maxlength="80" placeholder="เลขล็อต (ถ้ามี)" value="${escapeHtml(defaultLotNo)}">
            </td>
            <td>
                <input type="date" name="line_expiry_date[]">
            </td>
            <td>
                <button type="button" class="btn btn-danger btn-small line-remove-btn">ลบ</button>
            </td>
        `;

        const productSelect = tr.querySelector('.line-product-select');
        const unitSelect = tr.querySelector('.line-unit-select');
        const metaNode = tr.querySelector('.line-meta');
        const lotInput = tr.querySelector('input[name="line_lot_no[]"]');
        const removeBtn = tr.querySelector('.line-remove-btn');

        const refreshRow = () => {
            const pid = productSelect.value;
            const p = productMeta[String(pid)];
            if (!p) {
                unitSelect.innerHTML = '<option value="">-- เลือกหน่วย --</option>';
                if (metaNode) {
                    metaNode.textContent = '';
                }
                if (lotInput) {
                    lotInput.value = '';
                }
                return;
            }

            const oldValue = unitSelect.value;
            unitSelect.innerHTML = unitOptionsHtml(pid, oldValue || p.default_unit_id);
            if (metaNode) {
                metaNode.textContent = `บาร์โค้ด: ${p.barcode} | คงเหลือ: ${Number(p.stock).toFixed(2)}`;
            }
            if (lotInput && lotInput.value.trim() === '') {
                lotInput.value = String(p.default_lot_no || '');
            }
        };

        productSelect.addEventListener('change', refreshRow);
        removeBtn.addEventListener('click', () => tr.remove());

        if (productId) {
            productSelect.value = String(productId);
            refreshRow();
        }

        return tr;
    };

    const findExistingScannedRow = (productId) => {
        const product = productMeta[String(productId)];
        const defaultLot = String(product ? (product.default_lot_no || '') : '').trim();
        const rows = Array.from(linesBody.querySelectorAll('tr'));
        return rows.find((row) => {
            const productSelect = row.querySelector('.line-product-select');
            const lotInput = row.querySelector('input[name="line_lot_no[]"]');
            return productSelect && String(productSelect.value) === String(productId) && lotInput && lotInput.value.trim() === defaultLot;
        }) || null;
    };

    const handleScan = () => {
        const raw = barcodeInput.value.trim().toLowerCase();
        if (!raw) {
            setFeedback('สแกนบาร์โค้ด/SKU ต่อเนื่องเพื่อเพิ่มหลายรายการอย่างรวดเร็ว');
            return;
        }

        const productId = barcodeLookup[raw];
        if (!productId) {
            setFeedback('ไม่พบบาร์โค้ดในข้อมูลสินค้า', true);
            return;
        }

        const p = productMeta[String(productId)];
        const existing = findExistingScannedRow(productId);
        if (existing) {
            const qtyInput = existing.querySelector('input[name="line_qty[]"]');
            if (qtyInput) {
                const current = Number(qtyInput.value || 0);
                qtyInput.value = String((current + 1).toFixed(2));
            }
        } else {
            const row = createRow(productId, '1', String(p.default_lot_no || ''));
            linesBody.appendChild(row);
        }

        setFeedback(`เพิ่มแล้ว: ${p.name} (${p.barcode})`);
        barcodeInput.value = '';
        barcodeInput.focus();
    };

    addLineBtn.addEventListener('click', () => {
        linesBody.appendChild(createRow());
    });

    barcodeInput.addEventListener('keydown', (event) => {
        if (event.key === 'Enter') {
            event.preventDefault();
            handleScan();
        }
    });

    if (!linesBody.querySelector('tr')) {
        linesBody.appendChild(createRow());
    }
    barcodeInput.focus();
})();
</script>
<?php require_once __DIR__ . '/templates/footer.php';
