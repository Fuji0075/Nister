<?php

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/lib/helpers.php';
require_once __DIR__ . '/lib/auth.php';
require_once __DIR__ . '/lib/db.php';
require_once __DIR__ . '/lib/audit.php';
require_once __DIR__ . '/lib/alerts.php';
require_once __DIR__ . '/lib/returns.php';

function loan_product_stock(PDO $pdo, int $productId): float
{
    $stmt = $pdo->prepare("
        SELECT COALESCE(SUM(CASE WHEN movement_type = 'IN' THEN qty ELSE -qty END), 0)
        FROM stock_movements
        WHERE product_id = :product_id
    ");
    $stmt->execute(['product_id' => $productId]);
    return (float) $stmt->fetchColumn();
}

function loan_lot_stock(PDO $pdo, int $productId, string $lotNo): float
{
    $stmt = $pdo->prepare("
        SELECT COALESCE(SUM(CASE WHEN movement_type = 'IN' THEN qty ELSE -qty END), 0)
        FROM stock_movements
        WHERE product_id = :product_id AND lot_no = :lot_no
    ");
    $stmt->execute(['product_id' => $productId, 'lot_no' => $lotNo]);
    return (float) $stmt->fetchColumn();
}

function loan_lot_expiry(PDO $pdo, int $productId, string $lotNo): ?string
{
    $stmt = $pdo->prepare("
        SELECT expiry_date
        FROM stock_movements
        WHERE product_id = :product_id
          AND lot_no = :lot_no
          AND movement_type = 'IN'
          AND expiry_date IS NOT NULL
        ORDER BY movement_date DESC, id DESC
        LIMIT 1
    ");
    $stmt->execute(['product_id' => $productId, 'lot_no' => $lotNo]);
    $expiryDate = $stmt->fetchColumn();
    return $expiryDate !== false ? (string) $expiryDate : null;
}

require_internal_user();
$pdo = db();
ensure_product_barcode_column($pdo);
ensure_product_default_lot_column($pdo);
ensure_product_image_column($pdo);
ensure_product_units_table($pdo);
ensure_stock_movement_extensions($pdo);
ensure_loan_slip_table($pdo);
ensure_admin_logs_table($pdo);
ensure_alert_tables($pdo);
$user = current_user();

if (request_method_is_post()) {
    verify_csrf_or_die();

    try {
        $borrowerName = trim((string) ($_POST['borrower_name'] ?? ''));
        $borrowerNameLength = function_exists('mb_strlen') ? mb_strlen($borrowerName, 'UTF-8') : strlen($borrowerName);
        if ($borrowerName === '' || $borrowerNameLength > 120) {
            throw new RuntimeException('กรุณาระบุชื่อผู้ยืม ไม่เกิน 120 ตัวอักษร');
        }

        $dueDateRaw = trim((string) ($_POST['return_due_date'] ?? ''));
        $dueDate = DateTimeImmutable::createFromFormat('!Y-m-d', $dueDateRaw);
        if (!$dueDate || $dueDate->format('Y-m-d') !== $dueDateRaw || $dueDateRaw < date('Y-m-d')) {
            throw new RuntimeException('กรุณาระบุวันที่กำหนดคืนให้ถูกต้องและไม่ย้อนหลัง');
        }

        $lineProductIds = $_POST['line_product_id'] ?? [];
        $lineUnitIds = $_POST['line_unit_id'] ?? [];
        $lineQtys = $_POST['line_qty'] ?? [];
        $lineLotNos = $_POST['line_lot_no'] ?? [];
        $lineCount = max(
            count((array) $lineProductIds),
            count((array) $lineUnitIds),
            count((array) $lineQtys),
            count((array) $lineLotNos)
        );

        $lines = [];
        $productNames = [];
        $outDemandByProduct = [];
        $outDemandByLot = [];
        for ($i = 0; $i < $lineCount; $i++) {
            $productId = (int) ($lineProductIds[$i] ?? 0);
            $unitId = (int) ($lineUnitIds[$i] ?? 0);
            $qtyInput = to_decimal($lineQtys[$i] ?? 0);
            $lotNo = trim((string) ($lineLotNos[$i] ?? ''));
            if ($productId <= 0 && $unitId <= 0 && $qtyInput <= 0 && $lotNo === '') {
                continue;
            }
            if ($productId <= 0 || $unitId <= 0 || $qtyInput <= 0) {
                throw new RuntimeException('บรรทัดที่ ' . ($i + 1) . ': กรุณาเลือกสินค้า หน่วย และจำนวนที่ถูกต้อง');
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
            if (!$unit) {
                throw new RuntimeException('บรรทัดที่ ' . ($i + 1) . ': ไม่พบสินค้าหรือหน่วยที่เลือก');
            }
            $factor = (float) $unit['factor_to_base'];
            if ($factor <= 0) {
                throw new RuntimeException('บรรทัดที่ ' . ($i + 1) . ': ตัวคูณหน่วยไม่ถูกต้อง');
            }

            $qtyBase = round($qtyInput * $factor, 2);
            $productNames[$productId] = (string) $unit['product_name'];
            $expiryDate = $lotNo !== '' ? loan_lot_expiry($pdo, $productId, $lotNo) : null;
            $lines[] = [
                'product_id' => $productId,
                'product_name' => (string) $unit['product_name'],
                'unit_name' => (string) $unit['unit_name'],
                'unit_factor' => $factor,
                'qty_input' => $qtyInput,
                'qty_base' => $qtyBase,
                'lot_no' => $lotNo !== '' ? $lotNo : null,
                'expiry_date' => $expiryDate,
            ];
            $outDemandByProduct[$productId] = ($outDemandByProduct[$productId] ?? 0) + $qtyBase;
            if ($lotNo !== '') {
                $lotKey = $productId . '|' . $lotNo;
                $outDemandByLot[$lotKey] = ($outDemandByLot[$lotKey] ?? 0) + $qtyBase;
            }
        }
        if (!$lines) {
            throw new RuntimeException('กรุณาเพิ่มอุปกรณ์อย่างน้อย 1 รายการ');
        }

        foreach ($outDemandByProduct as $productId => $qtyNeeded) {
            $stock = loan_product_stock($pdo, (int) $productId);
            if ($qtyNeeded > $stock) {
                throw new RuntimeException(
                    'สต็อกของ ' . $productNames[(int) $productId]
                    . ' ไม่พอ คงเหลือ ' . number_format($stock, 2)
                );
            }
        }
        foreach ($outDemandByLot as $key => $qtyNeeded) {
            [$productId, $lotNo] = explode('|', $key, 2);
            $stock = loan_lot_stock($pdo, (int) $productId, $lotNo);
            if ($qtyNeeded > $stock) {
                throw new RuntimeException('สต็อกในล็อต ' . $lotNo . ' ไม่พอ คงเหลือ ' . number_format($stock, 2));
            }
        }

        $slipCode = 'LN-' . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(4)));
        $pdo->beginTransaction();
        $slipStmt = $pdo->prepare("
            INSERT INTO loan_slips (slip_code, borrower_name, return_due_date, created_by)
            VALUES (:slip_code, :borrower_name, :return_due_date, :created_by)
        ");
        $slipStmt->execute([
            'slip_code' => $slipCode,
            'borrower_name' => $borrowerName,
            'return_due_date' => $dueDateRaw,
            'created_by' => (int) ($user['id'] ?? 0),
        ]);
        $slipId = (int) $pdo->lastInsertId();

        $insertMovement = $pdo->prepare("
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
        $movementDate = date('Y-m-d H:i:s');
        foreach ($lines as $line) {
            $insertMovement->execute([
                'product_id' => $line['product_id'],
                'qty' => $line['qty_base'],
                'qty_input' => $line['qty_input'],
                'unit_name' => $line['unit_name'],
                'unit_factor' => $line['unit_factor'],
                'movement_date' => $movementDate,
                'reference_no' => $slipCode,
                'note' => 'ยืมอุปกรณ์ รอยืนยันลายเซ็น',
                'lot_no' => $line['lot_no'],
                'expiry_date' => $line['expiry_date'],
                'borrower_name' => $borrowerName,
                'return_due_date' => $dueDateRaw,
                'loan_slip_id' => $slipId,
                'created_by' => (int) ($user['id'] ?? 0),
            ]);
        }
        $pdo->commit();

        log_admin_action('stock.loan.create', 'loan_slip', $slipId, [
            'slip_code' => $slipCode,
            'borrower_name' => $borrowerName,
            'line_count' => count($lines),
        ]);
        trigger_low_stock_alerts($pdo);
        set_flash('success', 'สร้างใบยืมแล้ว กรุณาพิมพ์ให้ผู้ยืมเซ็นก่อนส่งมอบอุปกรณ์');
        redirect('loan_form.php?code=' . rawurlencode($slipCode));
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        set_flash('error', $e->getMessage());
        redirect('loans.php');
    }
}

$products = $pdo->query("
    SELECT p.id, p.sku, p.barcode, p.default_lot_no, p.name, p.unit, p.image_path,
           COALESCE(SUM(CASE WHEN sm.movement_type = 'IN' THEN sm.qty ELSE -sm.qty END), 0) AS current_stock
    FROM products p
    LEFT JOIN stock_movements sm ON sm.product_id = p.id
    WHERE p.is_active = 1
    GROUP BY p.id, p.sku, p.barcode, p.default_lot_no, p.name, p.unit
    ORDER BY p.name ASC
")->fetchAll();
$unitsRows = $pdo->query("
    SELECT pu.id, pu.product_id, pu.unit_name, pu.factor_to_base, pu.is_base
    FROM product_units pu
    INNER JOIN products p ON p.id = pu.product_id
    WHERE p.is_active = 1
    ORDER BY pu.product_id, pu.is_base DESC, pu.factor_to_base
")->fetchAll();
$unitsByProduct = [];
foreach ($unitsRows as $unit) {
    $unitsByProduct[(int) $unit['product_id']][] = [
        'id' => (int) $unit['id'],
        'name' => (string) $unit['unit_name'],
        'factor' => (float) $unit['factor_to_base'],
        'is_base' => (int) $unit['is_base'] === 1,
    ];
}
$productMeta = [];
foreach ($products as $product) {
    $productId = (int) $product['id'];
    $units = $unitsByProduct[$productId] ?? [];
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
    $productMeta[(string) $productId] = [
        'id' => $productId,
        'name' => (string) $product['name'],
        'sku' => (string) $product['sku'],
        'barcode' => (string) ($product['barcode'] ?: $product['sku']),
        'image' => (string) ($product['image_path'] ?? ''),
        'stock' => (float) $product['current_stock'],
        'default_lot_no' => (string) ($product['default_lot_no'] ?? ''),
        'default_unit_id' => $defaultUnitId,
        'units' => $units,
    ];
}

$pageTitle = 'สร้างใบยืมอุปกรณ์';
require_once __DIR__ . '/templates/header.php';
?>
<section class="panel">
    <div class="panel-head wrap">
        <h1>สร้างใบยืมอุปกรณ์</h1>
        <div class="row gap-sm">
            <a class="btn btn-ghost btn-small" href="loan_history.php">ประวัติยืม/คืน</a>
            <a class="btn btn-ghost btn-small" href="returns.php">รายการคืน</a>
        </div>
    </div>
    <div class="loan-steps" aria-label="ขั้นตอนการยืม">
        <span><b>1</b> ระบุผู้ยืม</span><span><b>2</b> เลือกอุปกรณ์</span><span><b>3</b> พิมพ์ใบและให้เซ็น</span>
    </div>
    <form method="post" class="stack">
        <?= csrf_field() ?>
        <div class="filter-grid loan-borrower-fields">
            <label>ชื่อผู้ยืม
                <input type="text" name="borrower_name" maxlength="120" required>
            </label>
            <label>กำหนดคืน
                <input type="date" name="return_due_date" min="<?= h(date('Y-m-d')) ?>" required>
            </label>
        </div>
        <div class="loan-search-area">
            <label for="loan_product_search">ค้นหาหรือสแกนบาร์โค้ด
                <input type="search" id="loan_product_search" autocomplete="off" placeholder="พิมพ์ชื่อ, SKU, บาร์โค้ด หรือสแกนแล้วกด Enter">
            </label>
            <div id="loan_search_results" class="loan-search-results" hidden></div>
            <small class="small-muted">ค้นหาได้ด้วยชื่อสินค้า, SKU หรือบาร์โค้ด; สแกนแล้วกด Enter เพื่อเพิ่มทันที</small>
        </div>
        <div class="loan-lines-heading">
            <h2>รายการอุปกรณ์</h2>
            <button type="button" class="btn btn-ghost btn-small" id="loan_add_line">+ เลือกเอง</button>
        </div>
        <div id="loan_lines_body" class="loan-lines"></div>
        <div id="loan_lines_empty" class="loan-empty-state">ยังไม่มีอุปกรณ์ในใบยืม</div>
        <button class="btn" type="submit">สร้างใบยืมและพิมพ์</button>
    </form>
</section>
<script>
(() => {
    const body = document.getElementById('loan_lines_body');
    const emptyState = document.getElementById('loan_lines_empty');
    const addButton = document.getElementById('loan_add_line');
    const searchInput = document.getElementById('loan_product_search');
    const searchResults = document.getElementById('loan_search_results');
    if (!body || !emptyState || !addButton || !searchInput || !searchResults) return;

    const products = <?= json_encode($productMeta, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;
    const escapeHtml = (value) => String(value)
        .replaceAll('&', '&amp;').replaceAll('<', '&lt;').replaceAll('>', '&gt;')
        .replaceAll('"', '&quot;').replaceAll("'", '&#39;');

    const createRow = (productId = '') => {
        const row = document.createElement('article');
        row.className = 'loan-line-card';
        const product = products[String(productId)];
        const productOptions = Object.values(products).map((item) =>
            `<option value="${item.id}" ${String(item.id) === String(productId) ? 'selected' : ''}>${escapeHtml(item.name)} (คงเหลือ ${Number(item.stock).toFixed(2)})</option>`
        ).join('');
        const unitOptions = (item, selectedId = null) => item
            ? item.units.map((unit) => `<option value="${unit.id}" ${String(unit.id) === String(selectedId ?? item.default_unit_id) ? 'selected' : ''}>${escapeHtml(unit.name)} (x${Number(unit.factor).toFixed(4)})</option>`).join('')
            : '<option value="">-- เลือกหน่วย --</option>';

        row.innerHTML = `
            <div class="loan-line-main">
                <div class="loan-line-product-cell">
                    <div class="loan-row-image"></div>
                    <div>
                        <label>อุปกรณ์
                        <select name="line_product_id[]" class="loan-product" required><option value="">-- เลือกอุปกรณ์ --</option>${productOptions}</select>
                        </label>
                        <small class="loan-row-meta"></small>
                    </div>
                </div>
            </div>
            <div class="loan-line-fields">
                <label>หน่วย<select name="line_unit_id[]" class="loan-unit" required>${unitOptions(product)}</select></label>
                <label>จำนวน<input type="number" name="line_qty[]" min="0.01" step="0.01" value="1" required></label>
                <label>ล็อต (ถ้ามี)<input type="text" name="line_lot_no[]" maxlength="80" value="${escapeHtml(product?.default_lot_no || '')}"></label>
                <button type="button" class="btn btn-ghost btn-small loan-line-remove">นำออก</button>
            </div>`;

        const productSelect = row.querySelector('.loan-product');
        const unitSelect = row.querySelector('.loan-unit');
        const imageBox = row.querySelector('.loan-row-image');
        const meta = row.querySelector('.loan-row-meta');
        const renderSelectedProduct = () => {
            const selected = products[String(productSelect.value)];
            unitSelect.innerHTML = unitOptions(selected);
            row.querySelector('input[name="line_lot_no[]"]').value = selected?.default_lot_no || '';
            meta.textContent = selected ? `SKU: ${selected.sku} · คงเหลือ ${Number(selected.stock).toFixed(2)}` : '';
            imageBox.replaceChildren();
            if (selected?.image) {
                const image = document.createElement('img');
                image.src = selected.image;
                image.alt = selected.name;
                image.className = 'loan-product-image';
                image.addEventListener('error', () => {
                    imageBox.textContent = 'ไม่มีรูป';
                }, { once: true });
                imageBox.appendChild(image);
            } else {
                imageBox.textContent = 'ไม่มีรูป';
            }
        };
        productSelect.addEventListener('change', renderSelectedProduct);
        renderSelectedProduct();
        row.querySelector('.loan-line-remove').addEventListener('click', () => {
            row.remove();
            emptyState.hidden = body.children.length > 0;
        });
        return row;
    };

    const appendRow = (productId = '') => {
        body.appendChild(createRow(String(productId)));
        emptyState.hidden = true;
    };

    const addProduct = (productId) => {
        appendRow(productId);
        searchInput.value = '';
        searchResults.replaceChildren();
        searchResults.hidden = true;
        searchInput.focus();
    };

    const renderSearchResults = () => {
        const query = searchInput.value.trim().toLowerCase();
        searchResults.replaceChildren();
        if (!query) {
            searchResults.hidden = true;
            return;
        }
        const matches = Object.values(products).filter((product) =>
            [product.name, product.sku, product.barcode]
                .some((value) => String(value || '').toLowerCase().includes(query))
        ).slice(0, 12);
        if (!matches.length) {
            searchResults.textContent = 'ไม่พบอุปกรณ์ที่ตรงกับคำค้น';
            searchResults.hidden = false;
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
            button.addEventListener('click', () => addProduct(product.id));
            searchResults.appendChild(button);
        });
        searchResults.hidden = false;
    };

    searchInput.addEventListener('input', renderSearchResults);
    searchInput.addEventListener('keydown', (event) => {
        if (event.key === 'Enter') {
            event.preventDefault();
            const query = searchInput.value.trim().toLowerCase();
            const exact = Object.values(products).filter((product) =>
                [product.name, product.sku, product.barcode]
                    .some((value) => String(value || '').toLowerCase() === query)
            );
            if (exact.length === 1) {
                addProduct(exact[0].id);
            } else {
                renderSearchResults();
            }
        }
        if (event.key === 'Escape') {
            searchResults.hidden = true;
        }
    });

    addButton.addEventListener('click', () => appendRow());
    searchInput.focus();
})();
</script>
<?php require_once __DIR__ . '/templates/footer.php';
