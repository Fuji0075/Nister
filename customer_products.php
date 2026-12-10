<?php

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/lib/helpers.php';
require_once __DIR__ . '/lib/auth.php';
require_once __DIR__ . '/lib/db.php';

require_customer_user();
$pdo = db();
ensure_product_image_column($pdo);
ensure_product_barcode_column($pdo);
ensure_stock_movement_extensions($pdo);

$search = trim((string) ($_GET['q'] ?? ''));
$filterCategoryId = (int) ($_GET['category_id'] ?? 0);
$stockStatus = (string) ($_GET['stock_status'] ?? 'ready');

$allowedStockStatus = ['all', 'ready', 'out'];
if (!in_array($stockStatus, $allowedStockStatus, true)) {
    $stockStatus = 'ready';
}

$categories = $pdo->query('
    SELECT id, name
    FROM categories
    ORDER BY name ASC
')->fetchAll();

$stockBalanceSubQuery = "
    SELECT
        sm.product_id,
        COALESCE(SUM(CASE WHEN sm.movement_type = 'IN' THEN sm.qty ELSE -sm.qty END), 0) AS current_stock
    FROM stock_movements sm
    GROUP BY sm.product_id
";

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

if ($stockStatus === 'ready') {
    $where[] = 'COALESCE(sb.current_stock, 0) > 0';
} elseif ($stockStatus === 'out') {
    $where[] = 'COALESCE(sb.current_stock, 0) <= 0';
}

$whereClause = implode(' AND ', $where);
$sql = "
    SELECT
        p.id,
        p.sku,
        p.barcode,
        p.name,
        p.image_path,
        p.unit,
        p.selling_price,
        p.reorder_level,
        COALESCE(c.name, 'ไม่ระบุหมวดหมู่') AS category_name,
        COALESCE(sb.current_stock, 0) AS current_stock
    FROM products p
    LEFT JOIN categories c ON c.id = p.category_id
    LEFT JOIN ({$stockBalanceSubQuery}) sb ON sb.product_id = p.id
    WHERE {$whereClause}
    ORDER BY
        CASE WHEN COALESCE(sb.current_stock, 0) > 0 THEN 0 ELSE 1 END,
        p.name ASC
";
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$products = $stmt->fetchAll();

$summary = $pdo->query("
    SELECT
        COUNT(*) AS total_products,
        SUM(CASE WHEN COALESCE(sb.current_stock, 0) > 0 THEN 1 ELSE 0 END) AS ready_products,
        SUM(CASE WHEN COALESCE(sb.current_stock, 0) <= 0 THEN 1 ELSE 0 END) AS out_products
    FROM products p
    LEFT JOIN ({$stockBalanceSubQuery}) sb ON sb.product_id = p.id
    WHERE p.is_active = 1
")->fetch();

$pageTitle = 'รายการสินค้า';
require_once __DIR__ . '/templates/header.php';
?>
<section class="panel">
    <div class="panel-head wrap">
        <h1>รายการสินค้า</h1>
        <div class="row gap-sm">
            <a class="btn btn-ghost btn-small" href="index2.php">กลับหน้าหลักลูกค้า</a>
            <a class="btn btn-small" href="index2.php">ดูโปรไฟล์บริษัท</a>
        </div>
    </div>
    <p>ค้นหาและตรวจสอบสถานะสินค้าที่พร้อมสั่งซื้อได้จากหน้านี้</p>

    <div class="grid-metrics">
        <article class="metric-card">
            <h2>สินค้าทั้งหมด</h2>
            <strong><?= number_format((int) ($summary['total_products'] ?? 0)) ?></strong>
        </article>
        <article class="metric-card success">
            <h2>พร้อมสั่งซื้อ</h2>
            <strong><?= number_format((int) ($summary['ready_products'] ?? 0)) ?></strong>
        </article>
        <article class="metric-card warning">
            <h2>หมดสต็อก</h2>
            <strong><?= number_format((int) ($summary['out_products'] ?? 0)) ?></strong>
        </article>
    </div>
</section>

<section class="panel">
    <form method="get" class="filter-grid">
        <label>ค้นหา
            <input type="text" name="q" value="<?= h($search) ?>" placeholder="ชื่อสินค้า, SKU, บาร์โค้ด หรือหมวดหมู่">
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
                <option value="ready" <?= $stockStatus === 'ready' ? 'selected' : '' ?>>พร้อมสั่งซื้อ</option>
                <option value="all" <?= $stockStatus === 'all' ? 'selected' : '' ?>>ทั้งหมด</option>
                <option value="out" <?= $stockStatus === 'out' ? 'selected' : '' ?>>หมดสต็อก</option>
            </select>
        </label>

        <label>&nbsp;
            <button type="submit" class="btn">ค้นหา</button>
        </label>
    </form>

    <div class="table-wrap">
        <table>
            <thead>
            <tr>
                <th>รูป</th>
                <th>สินค้า</th>
                <th>หมวดหมู่</th>
                <th class="text-right">ราคา</th>
                <th class="text-right">คงเหลือ</th>
                <th>สถานะ</th>
            </tr>
            </thead>
            <tbody>
            <?php if (!$products): ?>
                <tr>
                    <td colspan="6" class="text-center">ไม่พบรายการสินค้าตามเงื่อนไข</td>
                </tr>
            <?php else: ?>
                <?php foreach ($products as $product): ?>
                    <?php
                    $currentStock = (float) $product['current_stock'];
                    $reorderLevel = (float) $product['reorder_level'];
                    $statusLabel = 'พร้อมสั่งซื้อ';
                    $statusClass = 'badge-in';

                    if ($currentStock <= 0) {
                        $statusLabel = 'หมดสต็อก';
                        $statusClass = 'badge-out';
                    } elseif ($currentStock <= $reorderLevel) {
                        $statusLabel = 'ใกล้หมด';
                        $statusClass = 'badge-warning';
                    }
                    ?>
                    <tr>
                        <td class="image-cell">
                            <?php if (!empty($product['image_path'])): ?>
                                <a class="product-image-link" href="<?= h((string) $product['image_path']) ?>" aria-label="ดูรูปสินค้า <?= h((string) $product['name']) ?>">
                                    <img class="product-thumb" src="<?= h((string) $product['image_path']) ?>" alt="<?= h((string) $product['name']) ?>">
                                </a>
                            <?php else: ?>
                                <span class="img-placeholder">ไม่มีรูป</span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <strong><?= h((string) $product['name']) ?></strong><br>
                            <small class="small-muted">
                                SKU: <?= h((string) $product['sku']) ?>
                                <?php if (!empty($product['barcode'])): ?>
                                    | บาร์โค้ด: <?= h((string) $product['barcode']) ?>
                                <?php endif; ?>
                            </small>
                        </td>
                        <td><?= h((string) $product['category_name']) ?></td>
                        <td class="text-right"><?= number_format((float) $product['selling_price'], 2) ?> บาท</td>
                        <td class="text-right"><?= number_format($currentStock, 2) ?> <?= h((string) $product['unit']) ?></td>
                        <td><span class="badge <?= h($statusClass) ?>"><?= h($statusLabel) ?></span></td>
                    </tr>
                <?php endforeach; ?>
            <?php endif; ?>
            </tbody>
        </table>
    </div>
</section>

<?php require_once __DIR__ . '/templates/footer.php';
