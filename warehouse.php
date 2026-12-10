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

$search = trim((string) ($_GET['q'] ?? ''));
$filterCategoryId = (int) ($_GET['category_id'] ?? 0);
$stockStatus = (string) ($_GET['stock_status'] ?? 'all');
$lotMode = (string) ($_GET['lot_mode'] ?? 'all');
$expiryDays = max(1, min(365, (int) ($_GET['expiry_days'] ?? 60)));

$allowedStockStatuses = ['all', 'available', 'low', 'out', 'negative'];
if (!in_array($stockStatus, $allowedStockStatuses, true)) {
    $stockStatus = 'all';
}

$allowedLotModes = ['all', 'expiring', 'no_expiry'];
if (!in_array($lotMode, $allowedLotModes, true)) {
    $lotMode = 'all';
}

$categories = $pdo->query('
    SELECT id, name
    FROM categories
    ORDER BY name ASC
')->fetchAll();

$stockBalanceSubQuery = "
    SELECT
        sm.product_id,
        COALESCE(SUM(CASE WHEN sm.movement_type = 'IN' THEN sm.qty ELSE -sm.qty END), 0) AS current_stock,
        MAX(sm.movement_date) AS last_movement_at
    FROM stock_movements sm
    GROUP BY sm.product_id
";

$summarySql = "
    SELECT
        COUNT(*) AS total_products,
        SUM(CASE WHEN COALESCE(sb.current_stock, 0) > 0 THEN 1 ELSE 0 END) AS in_stock_products,
        SUM(CASE WHEN COALESCE(sb.current_stock, 0) <= p.reorder_level THEN 1 ELSE 0 END) AS low_stock_products,
        SUM(CASE WHEN COALESCE(sb.current_stock, 0) < 0 THEN 1 ELSE 0 END) AS negative_stock_products,
        COALESCE(SUM(COALESCE(sb.current_stock, 0)), 0) AS total_qty,
        COALESCE(SUM(CASE WHEN COALESCE(sb.current_stock, 0) > 0 THEN COALESCE(sb.current_stock, 0) * p.cost_price ELSE 0 END), 0) AS total_value
    FROM products p
    LEFT JOIN ({$stockBalanceSubQuery}) sb ON sb.product_id = p.id
    WHERE p.is_active = 1
";
$summary = $pdo->query($summarySql)->fetch();

$movementSummary = $pdo->query("
    SELECT
        COALESCE(SUM(CASE WHEN movement_type = 'IN' AND loan_slip_id IS NULL
            AND COALESCE(reference_no, '') NOT LIKE 'RET-%' AND COALESCE(reference_no, '') NOT LIKE 'RPR-%'
            AND movement_date >= DATE_SUB(NOW(), INTERVAL 7 DAY) THEN qty ELSE 0 END), 0) AS in_7d,
        COALESCE(SUM(CASE WHEN movement_type = 'OUT' AND COALESCE(is_returnable, 0) = 0 AND loan_slip_id IS NULL
            AND movement_date >= DATE_SUB(NOW(), INTERVAL 7 DAY) THEN qty ELSE 0 END), 0) AS out_7d,
        COALESCE(SUM(CASE WHEN movement_type = 'IN' AND loan_slip_id IS NULL
            AND COALESCE(reference_no, '') NOT LIKE 'RET-%' AND COALESCE(reference_no, '') NOT LIKE 'RPR-%'
            AND DATE(movement_date) = CURDATE() THEN qty ELSE 0 END), 0) AS in_today,
        COALESCE(SUM(CASE WHEN movement_type = 'OUT' AND COALESCE(is_returnable, 0) = 0 AND loan_slip_id IS NULL
            AND DATE(movement_date) = CURDATE() THEN qty ELSE 0 END), 0) AS out_today
    FROM stock_movements
")->fetch();

$where = ['p.is_active = 1'];
$params = [];

if ($search !== '') {
    $where[] = '(p.name LIKE :name_q OR p.sku LIKE :sku_q OR p.barcode LIKE :barcode_q OR c.name LIKE :category_name_q)';
    $searchPattern = '%' . $search . '%';
    $params['name_q'] = $searchPattern;
    $params['sku_q'] = $searchPattern;
    $params['barcode_q'] = $searchPattern;
    $params['category_name_q'] = $searchPattern;
}

if ($filterCategoryId > 0) {
    $where[] = 'p.category_id = :category_id';
    $params['category_id'] = $filterCategoryId;
}

if ($stockStatus === 'available') {
    $where[] = 'COALESCE(sb.current_stock, 0) > p.reorder_level';
} elseif ($stockStatus === 'low') {
    $where[] = 'COALESCE(sb.current_stock, 0) > 0 AND COALESCE(sb.current_stock, 0) <= p.reorder_level';
} elseif ($stockStatus === 'out') {
    $where[] = 'COALESCE(sb.current_stock, 0) <= 0';
} elseif ($stockStatus === 'negative') {
    $where[] = 'COALESCE(sb.current_stock, 0) < 0';
}

$warehouseSql = "
    SELECT
        p.id,
        p.sku,
        p.barcode,
        p.name,
        p.image_path,
        p.unit,
        p.cost_price,
        p.reorder_level,
        c.name AS category_name,
        COALESCE(sb.current_stock, 0) AS current_stock,
        sb.last_movement_at
    FROM products p
    LEFT JOIN categories c ON c.id = p.category_id
    LEFT JOIN ({$stockBalanceSubQuery}) sb ON sb.product_id = p.id
    WHERE " . implode(' AND ', $where) . "
    ORDER BY p.name ASC
    LIMIT 1000
";

$warehouseStmt = $pdo->prepare($warehouseSql);
$warehouseStmt->execute($params);
$warehouseRows = $warehouseStmt->fetchAll();

$filteredStockValue = 0.0;
foreach ($warehouseRows as $index => $row) {
    $currentStock = (float) $row['current_stock'];
    $reorderLevel = (float) $row['reorder_level'];
    $stockValue = max(0, $currentStock) * (float) $row['cost_price'];
    $filteredStockValue += $stockValue;

    $statusLabel = 'พร้อมจ่าย';
    $statusClass = 'badge-in';
    if ($currentStock < 0) {
        $statusLabel = 'สต็อกติดลบ';
        $statusClass = 'badge-out';
    } elseif ($currentStock <= 0) {
        $statusLabel = 'หมดสต็อก';
        $statusClass = 'badge-out';
    } elseif ($currentStock <= $reorderLevel) {
        $statusLabel = 'ใกล้หมด';
        $statusClass = 'badge-warning';
    }

    $warehouseRows[$index]['stock_value'] = $stockValue;
    $warehouseRows[$index]['status_label'] = $statusLabel;
    $warehouseRows[$index]['status_class'] = $statusClass;
}

$lotWhere = [
    'p.is_active = 1',
    "sm.lot_no IS NOT NULL",
    "sm.lot_no <> ''",
];
$lotParams = [];

if ($search !== '') {
    $lotWhere[] = '(p.name LIKE :lot_name_q OR p.sku LIKE :lot_sku_q OR p.barcode LIKE :lot_barcode_q OR sm.lot_no LIKE :lot_no_q)';
    $searchPattern = '%' . $search . '%';
    $lotParams['lot_name_q'] = $searchPattern;
    $lotParams['lot_sku_q'] = $searchPattern;
    $lotParams['lot_barcode_q'] = $searchPattern;
    $lotParams['lot_no_q'] = $searchPattern;
}
if ($filterCategoryId > 0) {
    $lotWhere[] = 'p.category_id = :lot_category_id';
    $lotParams['lot_category_id'] = $filterCategoryId;
}

if ($lotMode === 'expiring') {
    $lotWhere[] = 'sm.expiry_date IS NOT NULL';
    $lotWhere[] = 'sm.expiry_date >= CURDATE()';
    $lotWhere[] = 'sm.expiry_date <= DATE_ADD(CURDATE(), INTERVAL ' . $expiryDays . ' DAY)';
} elseif ($lotMode === 'no_expiry') {
    $lotWhere[] = 'sm.expiry_date IS NULL';
}

$lotSql = "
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
    WHERE " . implode(' AND ', $lotWhere) . "
    GROUP BY p.id, p.name, p.sku, p.barcode, p.unit, sm.lot_no, sm.expiry_date
    HAVING COALESCE(SUM(CASE WHEN sm.movement_type = 'IN' THEN sm.qty ELSE -sm.qty END), 0) > 0
    ORDER BY (sm.expiry_date IS NULL) ASC, sm.expiry_date ASC, p.name ASC
    LIMIT 500
";

$lotStmt = $pdo->prepare($lotSql);
$lotStmt->execute($lotParams);
$lotRows = $lotStmt->fetchAll();

$emptyLotMessage = 'ไม่พบล็อตคงเหลือในคลัง';
if ($lotMode === 'expiring') {
    $emptyLotMessage = 'ไม่พบล็อตที่ใกล้หมดอายุภายในช่วงวันที่ที่เลือก';
} elseif ($lotMode === 'no_expiry') {
    $emptyLotMessage = 'ไม่พบล็อตที่ยังไม่ระบุวันหมดอายุ';
}

$pageTitle = 'คลังสินค้า';
require_once __DIR__ . '/templates/header.php';
?>
<section class="grid-metrics">
    <article class="metric-card">
        <h2>สินค้าใช้งาน</h2>
        <strong><?= number_format((int) ($summary['total_products'] ?? 0)) ?></strong>
    </article>
    <article class="metric-card success">
        <h2>สินค้ามีสต็อก</h2>
        <strong><?= number_format((int) ($summary['in_stock_products'] ?? 0)) ?></strong>
    </article>
    <article class="metric-card warning">
        <h2>สินค้าต่ำกว่าจุดสั่งซื้อ</h2>
        <strong><?= number_format((int) ($summary['low_stock_products'] ?? 0)) ?></strong>
    </article>
    <article class="metric-card danger">
        <h2>สต็อกติดลบ</h2>
        <strong><?= number_format((int) ($summary['negative_stock_products'] ?? 0)) ?></strong>
    </article>
    <article class="metric-card">
        <h2>ปริมาณคงเหลือรวม (หน่วยหลัก)</h2>
        <strong><?= number_format((float) ($summary['total_qty'] ?? 0), 2) ?></strong>
    </article>
    <article class="metric-card">
        <h2>รับเข้า/เบิกออก 7 วัน</h2>
        <strong><?= number_format((float) ($movementSummary['in_7d'] ?? 0), 2) ?> / <?= number_format((float) ($movementSummary['out_7d'] ?? 0), 2) ?></strong>
        <div class="small-muted">วันนี้ รับ <?= number_format((float) ($movementSummary['in_today'] ?? 0), 2) ?> | เบิก <?= number_format((float) ($movementSummary['out_today'] ?? 0), 2) ?></div>
    </article>
</section>

<section class="panel">
    <div class="panel-head wrap">
        <h1>แดชบอร์ดคลังสินค้า</h1>
        <div class="row gap-sm">
            <a class="btn btn-ghost btn-small" href="stock_movements.php">รับเข้า/เบิกออก</a>
            <a class="btn btn-ghost btn-small" href="stock_batch.php">รับเข้า/เบิกออกแบบชุด</a>
            <a class="btn btn-ghost btn-small" href="reports.php">ดูรายงาน</a>
        </div>
    </div>

    <form method="get" class="filter-grid">
        <label>ค้นหา
            <input type="text" name="q" value="<?= h($search) ?>" placeholder="ชื่อสินค้า, SKU, บาร์โค้ด, ล็อต">
        </label>

        <label>หมวดหมู่
            <select name="category_id">
                <option value="0">ทั้งหมด</option>
                <?php foreach ($categories as $category): ?>
                    <option value="<?= (int) $category['id'] ?>" <?= $filterCategoryId === (int) $category['id'] ? 'selected' : '' ?>>
                        <?= h((string) $category['name']) ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </label>

        <label>สถานะสต็อก
            <select name="stock_status">
                <option value="all" <?= $stockStatus === 'all' ? 'selected' : '' ?>>ทั้งหมด</option>
                <option value="available" <?= $stockStatus === 'available' ? 'selected' : '' ?>>พร้อมจ่าย</option>
                <option value="low" <?= $stockStatus === 'low' ? 'selected' : '' ?>>ใกล้หมด</option>
                <option value="out" <?= $stockStatus === 'out' ? 'selected' : '' ?>>หมดสต็อก</option>
                <option value="negative" <?= $stockStatus === 'negative' ? 'selected' : '' ?>>สต็อกติดลบ</option>
            </select>
        </label>

        <label>มุมมองล็อต
            <select name="lot_mode">
                <option value="all" <?= $lotMode === 'all' ? 'selected' : '' ?>>ทั้งหมด</option>
                <option value="expiring" <?= $lotMode === 'expiring' ? 'selected' : '' ?>>ใกล้หมดอายุ</option>
                <option value="no_expiry" <?= $lotMode === 'no_expiry' ? 'selected' : '' ?>>ไม่ระบุวันหมดอายุ</option>
            </select>
        </label>

        <label>แสดงล็อตใกล้หมดอายุภายใน (วัน)
            <input type="number" name="expiry_days" min="1" max="365" value="<?= (int) $expiryDays ?>">
        </label>

        <div class="row gap-sm align-end">
            <button class="btn btn-small" type="submit">กรองข้อมูล</button>
            <a class="btn btn-ghost btn-small" href="warehouse.php">ล้างค่า</a>
        </div>
    </form>

    <div class="card">
        <div class="row gap-lg">
            <span><strong>จำนวนสินค้าที่แสดง:</strong> <?= number_format(count($warehouseRows)) ?> รายการ</span>
            <span><strong>มูลค่าทุนในรายการที่แสดง:</strong> <?= number_format($filteredStockValue, 2) ?></span>
        </div>
    </div>

    <div class="table-wrap">
        <table>
            <thead>
                <tr>
                    <th>รูปภาพ</th>
                    <th>SKU</th>
                    <th>บาร์โค้ด</th>
                    <th>สินค้า</th>
                    <th>หมวดหมู่</th>
                    <th class="text-right">คงเหลือ</th>
                    <th class="text-right">จุดสั่งซื้อ</th>
                    <th>สถานะ</th>
                    <th class="text-right">มูลค่าทุน</th>
                    <th>เคลื่อนไหวล่าสุด</th>
                </tr>
            </thead>
            <tbody>
                <?php if (!$warehouseRows): ?>
                    <tr><td colspan="10" class="text-center">ไม่พบข้อมูลสินค้าตามเงื่อนไขที่เลือก</td></tr>
                <?php else: ?>
                    <?php foreach ($warehouseRows as $row): ?>
                        <tr>
                            <td class="image-cell">
                                <?php if (!empty($row['image_path'])): ?>
                                    <a class="product-image-link" href="<?= h((string) $row['image_path']) ?>" aria-label="ดูรูปสินค้า <?= h((string) $row['name']) ?>">
                                        <img class="product-thumb" src="<?= h((string) $row['image_path']) ?>" alt="<?= h((string) $row['name']) ?>">
                                    </a>
                                <?php else: ?>
                                    <span class="img-placeholder">ไม่มีรูป</span>
                                <?php endif; ?>
                            </td>
                            <td><?= h((string) $row['sku']) ?></td>
                            <td><code><?= h((string) ($row['barcode'] ?: $row['sku'])) ?></code></td>
                            <td><?= h((string) $row['name']) ?></td>
                            <td><?= h((string) ($row['category_name'] ?: '-')) ?></td>
                            <td class="text-right"><?= number_format((float) $row['current_stock'], 2) ?> <?= h((string) $row['unit']) ?></td>
                            <td class="text-right"><?= number_format((float) $row['reorder_level'], 2) ?></td>
                            <td><span class="badge <?= h((string) $row['status_class']) ?>"><?= h((string) $row['status_label']) ?></span></td>
                            <td class="text-right"><?= number_format((float) $row['stock_value'], 2) ?></td>
                            <td>
                                <?php if (!empty($row['last_movement_at'])): ?>
                                    <?= h(date('d/m/Y H:i', strtotime((string) $row['last_movement_at']))) ?>
                                <?php else: ?>
                                    -
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
    <div class="hint">แสดงข้อมูลสูงสุด 1,000 รายการต่อครั้ง</div>
</section>

<section class="panel">
    <h2>ล็อตคงเหลือในคลัง</h2>
    <div class="table-wrap">
        <table>
            <thead>
                <tr>
                    <th>สินค้า</th>
                    <th>บาร์โค้ด</th>
                    <th>เลขล็อต</th>
                    <th>วันหมดอายุ</th>
                    <th>สถานะวันหมดอายุ</th>
                    <th class="text-right">คงเหลือ (หน่วยหลัก)</th>
                    <th>หน่วย</th>
                </tr>
            </thead>
            <tbody>
                <?php if (!$lotRows): ?>
                    <tr><td colspan="7" class="text-center"><?= h($emptyLotMessage) ?></td></tr>
                <?php else: ?>
                    <?php foreach ($lotRows as $row): ?>
                        <?php
                        $expiryDate = (string) ($row['expiry_date'] ?? '');
                        $expiryStatusLabel = 'ไม่ระบุวันหมดอายุ';
                        $expiryStatusClass = 'badge-warning';
                        if ($expiryDate !== '') {
                            $daysDiff = (int) floor((strtotime($expiryDate . ' 00:00:00') - strtotime(date('Y-m-d 00:00:00'))) / 86400);
                            if ($daysDiff < 0) {
                                $expiryStatusLabel = 'หมดอายุแล้ว ' . abs($daysDiff) . ' วัน';
                                $expiryStatusClass = 'badge-out';
                            } elseif ($daysDiff === 0) {
                                $expiryStatusLabel = 'หมดอายุวันนี้';
                                $expiryStatusClass = 'badge-out';
                            } elseif ($daysDiff <= 30) {
                                $expiryStatusLabel = 'เหลือ ' . $daysDiff . ' วัน';
                                $expiryStatusClass = 'badge-warning';
                            } else {
                                $expiryStatusLabel = 'เหลือ ' . $daysDiff . ' วัน';
                                $expiryStatusClass = 'badge-in';
                            }
                        }
                        ?>
                        <tr>
                            <td><?= h((string) $row['product_name']) ?></td>
                            <td><code><?= h((string) ($row['barcode'] ?: $row['sku'])) ?></code></td>
                            <td><?= h((string) $row['lot_no']) ?></td>
                            <td><?= $expiryDate !== '' ? h(date('d/m/Y', strtotime($expiryDate))) : '-' ?></td>
                            <td><span class="badge <?= h($expiryStatusClass) ?>"><?= h($expiryStatusLabel) ?></span></td>
                            <td class="text-right"><?= number_format((float) $row['lot_balance'], 2) ?></td>
                            <td><?= h((string) $row['unit']) ?></td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
    <div class="hint">แสดงข้อมูลล็อตสูงสุด 500 รายการต่อครั้ง</div>
</section>
<?php require_once __DIR__ . '/templates/footer.php';
