<?php

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/lib/helpers.php';
require_once __DIR__ . '/lib/auth.php';
require_once __DIR__ . '/lib/db.php';

require_internal_user();
$pdo = db();
ensure_product_image_column($pdo);
ensure_product_barcode_column($pdo);
ensure_stock_movement_extensions($pdo);

$products = $pdo->query('
    SELECT id, sku, barcode, name
    FROM products
    WHERE is_active = 1
    ORDER BY name ASC
')->fetchAll();

$defaultDateFrom = date('Y-m-01');
$defaultDateTo = date('Y-m-d');
$isValidDate = static function ($value): bool {
    if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value)) {
        return false;
    }

    [$year, $month, $day] = array_map('intval', explode('-', $value));
    return checkdate($month, $day, $year);
};
$dateFromValue = $_GET['date_from'] ?? $defaultDateFrom;
$dateToValue = $_GET['date_to'] ?? $defaultDateTo;
$dateFilterError = false;
if (!$isValidDate($dateFromValue) || !$isValidDate($dateToValue)) {
    $dateFrom = $defaultDateFrom;
    $dateTo = $defaultDateTo;
    $dateFilterError = true;
} else {
    $dateFrom = $dateFromValue;
    $dateTo = $dateToValue;
    if ($dateFrom > $dateTo) {
        $dateFrom = $defaultDateFrom;
        $dateTo = $defaultDateTo;
        $dateFilterError = true;
    }
}
$selectedProductValue = $_GET['product_id'] ?? 0;
$selectedProductId = is_scalar($selectedProductValue) ? max(0, (int) $selectedProductValue) : 0;
$reportSearchValue = $_GET['q'] ?? '';
$reportSearch = is_scalar($reportSearchValue) ? trim((string) $reportSearchValue) : '';
$searchPattern = '%' . strtr($reportSearch, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
$expiryDaysValue = $_GET['expiry_days'] ?? 30;
$expiryDays = is_scalar($expiryDaysValue) ? max(1, min(365, (int) $expiryDaysValue)) : 30;
$today = new DateTimeImmutable('today');
$daysUntilExpiry = static function (string $expiryDate) use ($today): int {
    $expiry = DateTimeImmutable::createFromFormat('!Y-m-d', $expiryDate);
    return $expiry ? (int) $today->diff($expiry)->format('%r%a') : 0;
};

$lowStockStmt = $pdo->prepare("
    SELECT p.id, p.sku, p.barcode, p.name, p.image_path, p.unit, p.reorder_level,
           COALESCE(SUM(CASE WHEN sm.movement_type = 'IN' THEN sm.qty ELSE -sm.qty END), 0) AS current_stock
    FROM products p
    LEFT JOIN stock_movements sm ON sm.product_id = p.id
    WHERE p.is_active = 1
      AND (
          p.name LIKE :search_name ESCAPE '!'
          OR p.sku LIKE :search_sku ESCAPE '!'
          OR COALESCE(p.barcode, '') LIKE :search_barcode ESCAPE '!'
      )
    GROUP BY p.id, p.sku, p.barcode, p.name, p.image_path, p.unit, p.reorder_level
    HAVING current_stock <= p.reorder_level
    ORDER BY current_stock ASC
");
$lowStockStmt->execute([
    'search_name' => $searchPattern,
    'search_sku' => $searchPattern,
    'search_barcode' => $searchPattern,
]);
$lowStockItems = $lowStockStmt->fetchAll();

$expiringItemsStmt = $pdo->prepare("
    SELECT
        p.id AS product_id,
        p.name AS product_name,
        p.sku,
        p.barcode,
        p.unit,
        sm.lot_no,
        sm.expiry_date,
        COALESCE(SUM(CASE WHEN sm.movement_type = 'IN' THEN sm.qty ELSE -sm.qty END), 0) AS lot_balance
    FROM stock_movements sm
    INNER JOIN products p ON p.id = sm.product_id
    WHERE p.is_active = 1
      AND sm.lot_no IS NOT NULL
      AND sm.lot_no <> ''
      AND sm.expiry_date IS NOT NULL
      AND sm.expiry_date >= CURDATE()
      AND sm.expiry_date <= DATE_ADD(CURDATE(), INTERVAL :days DAY)
      AND (
          p.name LIKE :search_name ESCAPE '!'
          OR p.sku LIKE :search_sku ESCAPE '!'
          OR COALESCE(p.barcode, '') LIKE :search_barcode ESCAPE '!'
          OR sm.lot_no LIKE :search_lot ESCAPE '!'
      )
    GROUP BY p.id, p.name, p.sku, p.barcode, p.unit, sm.lot_no, sm.expiry_date
    HAVING lot_balance > 0
    ORDER BY sm.expiry_date ASC, p.name ASC
");
$expiringItemsStmt->execute([
    'days' => $expiryDays,
    'search_name' => $searchPattern,
    'search_sku' => $searchPattern,
    'search_barcode' => $searchPattern,
    'search_lot' => $searchPattern,
]);
$expiringItems = $expiringItemsStmt->fetchAll();

$stockCardRows = [];
$openingBalance = 0.0;
$closingBalance = 0.0;
$stockCardProduct = null;

if ($selectedProductId > 0) {
    $productStmt = $pdo->prepare('SELECT id, sku, barcode, name, unit FROM products WHERE id = :id AND is_active = 1 LIMIT 1');
    $productStmt->execute(['id' => $selectedProductId]);
    $stockCardProduct = $productStmt->fetch();

    if ($stockCardProduct) {
        $openStmt = $pdo->prepare('
            SELECT COALESCE(SUM(CASE WHEN movement_type = "IN" THEN qty ELSE -qty END), 0)
            FROM stock_movements
            WHERE product_id = :product_id
              AND movement_date < :from_date
        ');
        $openStmt->execute([
            'product_id' => $selectedProductId,
            'from_date' => $dateFrom . ' 00:00:00',
        ]);
        $openingBalance = (float) $openStmt->fetchColumn();

        $rowsStmt = $pdo->prepare('
            SELECT movement_date, movement_type, qty, qty_input, unit_name, unit_factor, reference_no, note, lot_no, expiry_date
            FROM stock_movements
            WHERE product_id = :product_id
              AND movement_date >= :from_date
              AND movement_date <= :to_date
            ORDER BY movement_date ASC, id ASC
        ');
        $rowsStmt->execute([
            'product_id' => $selectedProductId,
            'from_date' => $dateFrom . ' 00:00:00',
            'to_date' => $dateTo . ' 23:59:59',
        ]);

        $balance = $openingBalance;
        foreach ($rowsStmt->fetchAll() as $row) {
            $qtyBase = (float) $row['qty'];
            $in = $row['movement_type'] === 'IN' ? $qtyBase : 0.0;
            $out = $row['movement_type'] === 'OUT' ? $qtyBase : 0.0;
            $balance += $in - $out;

            $stockCardRows[] = [
                'movement_date' => $row['movement_date'],
                'reference_no' => $row['reference_no'],
                'note' => $row['note'],
                'lot_no' => $row['lot_no'],
                'expiry_date' => $row['expiry_date'],
                'in' => $in,
                'out' => $out,
                'balance' => $balance,
                'qty_input' => $row['qty_input'],
                'unit_name' => $row['unit_name'],
                'unit_factor' => $row['unit_factor'],
                'movement_type' => $row['movement_type'],
            ];
        }

        $closingBalance = $balance;
    }
}

$exportValue = $_GET['export'] ?? '';
$exportType = is_string($exportValue) ? $exportValue : '';
if (in_array($exportType, ['low_stock', 'expiring', 'stock_card'], true)) {
    $protectCsvCell = static function ($value): string {
        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }

        $value = (string) $value;
        return preg_match('/^[\x00-\x20]*[=+\-@]/', $value) ? "'" . $value : $value;
    };
    $output = fopen('php://output', 'wb');
    if ($output === false) {
        throw new RuntimeException('ไม่สามารถสร้างไฟล์ CSV ได้');
    }

    $filename = 'nister-' . $exportType . '-' . date('Ymd') . '.csv';
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('X-Content-Type-Options: nosniff');
    fwrite($output, "\xEF\xBB\xBF");

    if ($exportType === 'low_stock') {
        fputcsv($output, array_map($protectCsvCell, ['SKU', 'บาร์โค้ด', 'สินค้า', 'คงเหลือ', 'หน่วย', 'จุดสั่งซื้อ', 'สถานะ']));
        foreach ($lowStockItems as $item) {
            $currentStock = (float) $item['current_stock'];
            fputcsv($output, array_map($protectCsvCell, [
                $item['sku'],
                $item['barcode'] ?: $item['sku'],
                $item['name'],
                $currentStock,
                $item['unit'],
                (float) $item['reorder_level'],
                $currentStock <= 0 ? 'หมดแล้ว' : 'สต็อกต่ำ',
            ]));
        }
    } elseif ($exportType === 'expiring') {
        fputcsv($output, array_map($protectCsvCell, ['SKU', 'บาร์โค้ด', 'สินค้า', 'เลขล็อต', 'วันหมดอายุ', 'เหลือ (วัน)', 'คงเหลือ', 'หน่วย']));
        foreach ($expiringItems as $item) {
            fputcsv($output, array_map($protectCsvCell, [
                $item['sku'],
                $item['barcode'] ?: $item['sku'],
                $item['product_name'],
                $item['lot_no'],
                $item['expiry_date'],
                $daysUntilExpiry((string) $item['expiry_date']),
                (float) $item['lot_balance'],
                $item['unit'],
            ]));
        }
    } else {
        fputcsv($output, array_map($protectCsvCell, ['วันที่', 'เลขอ้างอิง', 'ล็อต', 'วันหมดอายุ', 'หมายเหตุ', 'รับเข้า (หน่วยหลัก)', 'จ่ายออก (หน่วยหลัก)', 'จำนวนที่บันทึก', 'หน่วยที่บันทึก', 'คงเหลือ (หน่วยหลัก)']));
        foreach ($stockCardRows as $row) {
            $quantityInput = $row['qty_input'] !== null
                ? (float) $row['qty_input']
                : (float) ($row['movement_type'] === 'IN' ? $row['in'] : $row['out']);
            fputcsv($output, array_map($protectCsvCell, [
                $row['movement_date'],
                $row['reference_no'],
                $row['lot_no'],
                $row['expiry_date'],
                $row['note'],
                (float) $row['in'],
                (float) $row['out'],
                $quantityInput,
                $row['unit_name'],
                (float) $row['balance'],
            ]));
        }
    }

    fclose($output);
    exit;
}

$pageTitle = 'รายงาน';
require_once __DIR__ . '/templates/header.php';
?>
<section class="panel">
    <div class="row gap-sm">
        <h1>รายงานสต็อกต่ำ</h1>
        <a class="btn btn-ghost btn-small" href="low_stock_settings.php">ตั้งค่าจุดสั่งซื้อ</a>
        <a class="btn btn-ghost btn-small" href="reports.php?export=low_stock&amp;q=<?= rawurlencode($reportSearch) ?>">ดาวน์โหลด CSV</a>
        <?php if (is_admin_user()): ?>
            <a class="btn btn-ghost btn-small" href="alerts.php">ตั้งค่าการแจ้งเตือน</a>
        <?php endif; ?>
    </div>
    <form method="get" class="filter-grid">
        <input type="hidden" name="product_id" value="<?= (int) $selectedProductId ?>">
        <input type="hidden" name="date_from" value="<?= h($dateFrom) ?>">
        <input type="hidden" name="date_to" value="<?= h($dateTo) ?>">
        <input type="hidden" name="expiry_days" value="<?= (int) $expiryDays ?>">
        <label>ค้นหารายงาน (ชื่อสินค้า, SKU, บาร์โค้ด หรือเลขล็อต)
            <input type="search" name="q" value="<?= h($reportSearch) ?>" placeholder="พิมพ์คำค้นหา">
        </label>
        <div class="row gap-sm align-end">
            <button class="btn btn-small" type="submit">ค้นหา</button>
            <a class="btn btn-ghost btn-small" href="reports.php">ล้างคำค้น</a>
        </div>
    </form>
    <div class="table-wrap">
        <table>
            <thead>
                <tr>
                    <th>รูปภาพ</th>
                    <th>รหัสสินค้า (SKU)</th>
                    <th>บาร์โค้ด</th>
                    <th>สินค้า</th>
                    <th class="text-right">คงเหลือ</th>
                    <th>หน่วย</th>
                    <th class="text-right">จุดสั่งซื้อ</th>
                    <th>สถานะ</th>
                    <th>ทางลัด</th>
                </tr>
            </thead>
            <tbody>
                <?php if (!$lowStockItems): ?>
                    <tr><td colspan="9" class="text-center"><?= $reportSearch !== '' ? 'ไม่พบรายการที่ตรงกับคำค้นหา' : 'ไม่มีรายการสต็อกต่ำ' ?></td></tr>
                <?php else: ?>
                    <?php foreach ($lowStockItems as $item): ?>
                        <?php $currentStock = (float) $item['current_stock']; ?>
                        <tr>
                            <td class="image-cell">
                                <?php if (!empty($item['image_path'])): ?>
                                    <a class="product-image-link" href="<?= h($item['image_path']) ?>" aria-label="ดูรูปสินค้า <?= h($item['name']) ?>">
                                        <img class="product-thumb" src="<?= h($item['image_path']) ?>" alt="<?= h($item['name']) ?>">
                                    </a>
                                <?php else: ?>
                                    <span class="img-placeholder">ไม่มีรูป</span>
                                <?php endif; ?>
                            </td>
                            <td><?= h($item['sku']) ?></td>
                            <td><code><?= h((string) ($item['barcode'] ?: $item['sku'])) ?></code></td>
                            <td><?= h($item['name']) ?></td>
                            <td class="text-right"><?= number_format($currentStock, 2) ?></td>
                            <td><?= h($item['unit']) ?></td>
                            <td class="text-right"><?= number_format((float) $item['reorder_level'], 2) ?></td>
                            <td>
                                <span class="badge <?= $currentStock <= 0 ? 'badge-out' : 'badge-warning' ?>">
                                    <?= $currentStock <= 0 ? 'หมดแล้ว' : 'สต็อกต่ำ' ?>
                                </span>
                            </td>
                            <td>
                                <div class="row gap-sm">
                                    <a class="btn btn-ghost btn-small" href="low_stock_settings.php?q=<?= rawurlencode((string) $item['name']) ?>">ตั้งจุดสั่งซื้อ</a>
                                    <a class="btn btn-small" href="stock_movements.php?select_product=<?= (int) $item['id'] ?>#movement-entry-form">รับเข้า</a>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</section>

<section class="panel">
    <div class="panel-head wrap">
        <h2>ล็อตใกล้หมดอายุ</h2>
        <a class="btn btn-ghost btn-small" href="reports.php?export=expiring&amp;expiry_days=<?= (int) $expiryDays ?>&amp;q=<?= rawurlencode($reportSearch) ?>">ดาวน์โหลด CSV</a>
    </div>
    <form method="get" class="filter-grid">
        <input type="hidden" name="product_id" value="<?= (int) $selectedProductId ?>">
        <input type="hidden" name="date_from" value="<?= h($dateFrom) ?>">
        <input type="hidden" name="date_to" value="<?= h($dateTo) ?>">
        <input type="hidden" name="q" value="<?= h($reportSearch) ?>">
        <label>แสดงวันที่หมดอายุภายใน (วัน)
            <input type="number" name="expiry_days" min="1" max="365" value="<?= (int) $expiryDays ?>">
        </label>
        <div class="row gap-sm align-end">
            <button class="btn btn-small" type="submit">รีเฟรช</button>
        </div>
    </form>

    <div class="table-wrap">
        <table>
            <thead>
                <tr>
                    <th>สินค้า</th>
                    <th>บาร์โค้ด</th>
                    <th>เลขล็อต</th>
                    <th>วันหมดอายุ / สถานะ</th>
                    <th class="text-right">คงเหลือ (หน่วยหลัก)</th>
                    <th>หน่วย</th>
                </tr>
            </thead>
            <tbody>
                <?php if (!$expiringItems): ?>
                    <tr><td colspan="6" class="text-center"><?= $reportSearch !== '' ? 'ไม่พบรายการที่ตรงกับคำค้นหา' : 'ไม่มีล็อตหมดอายุในช่วงที่เลือก' ?></td></tr>
                <?php else: ?>
                    <?php foreach ($expiringItems as $item): ?>
                        <tr>
                            <td><?= h($item['product_name']) ?></td>
                            <td><code><?= h((string) ($item['barcode'] ?: $item['sku'])) ?></code></td>
                            <td><?= h($item['lot_no']) ?></td>
                            <?php $daysLeft = $daysUntilExpiry((string) $item['expiry_date']); ?>
                            <td>
                                <?= h(date('d/m/Y', strtotime($item['expiry_date']))) ?>
                                <span class="badge <?= $daysLeft <= 7 ? 'badge-out' : 'badge-warning' ?>">
                                    <?= $daysLeft === 0 ? 'หมดอายุวันนี้' : 'เหลือ ' . $daysLeft . ' วัน' ?>
                                </span>
                            </td>
                            <td class="text-right"><?= number_format((float) $item['lot_balance'], 2) ?></td>
                            <td><?= h($item['unit']) ?></td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</section>

<section class="panel">
    <div class="panel-head wrap">
        <h2>สต็อกการ์ดรายสินค้า</h2>
        <?php if ($stockCardProduct): ?>
            <a class="btn btn-ghost btn-small" href="reports.php?export=stock_card&amp;product_id=<?= (int) $selectedProductId ?>&amp;date_from=<?= h($dateFrom) ?>&amp;date_to=<?= h($dateTo) ?>">ดาวน์โหลด CSV</a>
        <?php endif; ?>
    </div>
    <form method="get" class="filter-grid">
        <label>สินค้า
            <select name="product_id">
                <option value="0">-- เลือกสินค้า --</option>
                <?php foreach ($products as $product): ?>
                    <option
                        value="<?= (int) $product['id'] ?>"
                        <?= (int) $product['id'] === $selectedProductId ? 'selected' : '' ?>
                    >
                        <?= h($product['name']) ?> (<?= h((string) ($product['barcode'] ?: $product['sku'])) ?>)
                    </option>
                <?php endforeach; ?>
            </select>
        </label>

        <label>จากวันที่
            <input type="date" name="date_from" value="<?= h($dateFrom) ?>">
        </label>

        <label>ถึงวันที่
            <input type="date" name="date_to" value="<?= h($dateTo) ?>">
        </label>

        <input type="hidden" name="expiry_days" value="<?= (int) $expiryDays ?>">
        <input type="hidden" name="q" value="<?= h($reportSearch) ?>">

        <div class="row gap-sm align-end">
            <button class="btn btn-small" type="submit">แสดงข้อมูล</button>
            <a class="btn btn-ghost btn-small" href="reports.php">ล้างค่า</a>
        </div>
    </form>

    <?php if ($dateFilterError): ?>
        <div class="alert alert-error">ช่วงวันที่ไม่ถูกต้องหรือวันที่เริ่มต้นอยู่หลังวันที่สิ้นสุด ระบบจึงใช้ช่วงวันที่เริ่มต้นให้</div>
    <?php endif; ?>

    <?php if ($selectedProductId > 0 && !$stockCardProduct): ?>
        <div class="alert alert-error">ไม่พบสินค้าที่เลือก</div>
    <?php endif; ?>

    <?php if ($stockCardProduct): ?>
        <div class="card">
            <strong><?= h($stockCardProduct['name']) ?> (<?= h((string) ($stockCardProduct['barcode'] ?: $stockCardProduct['sku'])) ?>)</strong>
            <div class="row gap-lg mt-sm">
                <span>ยอดยกมา: <b><?= number_format($openingBalance, 2) ?></b></span>
                <span>ยอดคงเหลือ: <b><?= number_format($closingBalance, 2) ?></b></span>
                <span>หน่วยหลัก: <b><?= h($stockCardProduct['unit']) ?></b></span>
            </div>
        </div>

        <div class="table-wrap">
            <table>
                <thead>
                    <tr>
                        <th>วันที่</th>
                        <th>เลขอ้างอิง</th>
                        <th>ล็อต / วันหมดอายุ</th>
                        <th>หมายเหตุ</th>
                        <th class="text-right">รับเข้า (หน่วยหลัก)</th>
                        <th class="text-right">จ่ายออก (หน่วยหลัก)</th>
                        <th class="text-right">จำนวนที่บันทึก</th>
                        <th class="text-right">คงเหลือ (หน่วยหลัก)</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (!$stockCardRows): ?>
                        <tr><td colspan="8" class="text-center">ไม่มีรายการในช่วงวันที่ที่เลือก</td></tr>
                    <?php else: ?>
                        <?php foreach ($stockCardRows as $row): ?>
                            <tr>
                                <td><?= h(date('d/m/Y H:i', strtotime($row['movement_date']))) ?></td>
                                <td><?= h((string) $row['reference_no']) ?></td>
                                <td>
                                    <?php if (!empty($row['lot_no'])): ?>
                                        <div>ล็อต: <?= h((string) $row['lot_no']) ?></div>
                                    <?php endif; ?>
                                    <?php if (!empty($row['expiry_date'])): ?>
                                        <div class="small-muted">หมดอายุ: <?= h(date('d/m/Y', strtotime($row['expiry_date']))) ?></div>
                                    <?php endif; ?>
                                    <?php if (empty($row['lot_no']) && empty($row['expiry_date'])): ?>
                                        -
                                    <?php endif; ?>
                                </td>
                                <td><?= h((string) $row['note']) ?></td>
                                <td class="text-right"><?= number_format((float) $row['in'], 2) ?></td>
                                <td class="text-right"><?= number_format((float) $row['out'], 2) ?></td>
                                <td class="text-right">
                                    <?= number_format((float) ($row['qty_input'] !== null ? $row['qty_input'] : ($row['movement_type'] === 'IN' ? $row['in'] : $row['out'])), 2) ?>
                                    <?= h((string) ($row['unit_name'] ?? '')) ?>
                                </td>
                                <td class="text-right"><b><?= number_format((float) $row['balance'], 2) ?></b></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</section>
<?php require_once __DIR__ . '/templates/footer.php';
