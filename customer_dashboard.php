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

$stockSubQuery = "
    SELECT
        sm.product_id,
        COALESCE(SUM(CASE WHEN sm.movement_type = 'IN' THEN sm.qty ELSE -sm.qty END), 0) AS current_stock
    FROM stock_movements sm
    GROUP BY sm.product_id
";

$totalProducts = (int) $pdo->query('SELECT COUNT(*) FROM products WHERE is_active = 1')->fetchColumn();
$readyProducts = (int) $pdo->query("
    SELECT COUNT(*)
    FROM (
        SELECT p.id
        FROM products p
        LEFT JOIN stock_movements sm ON sm.product_id = p.id
        WHERE p.is_active = 1
        GROUP BY p.id
        HAVING COALESCE(SUM(CASE WHEN sm.movement_type = 'IN' THEN sm.qty ELSE -sm.qty END), 0) > 0
    ) AS t
")->fetchColumn();
$outOfStockProducts = max(0, $totalProducts - $readyProducts);
$categoryCount = (int) $pdo->query('SELECT COUNT(*) FROM categories')->fetchColumn();

$categoryRows = $pdo->query("
    SELECT
        COALESCE(c.name, 'ไม่ระบุหมวดหมู่') AS category_name,
        COUNT(*) AS total_products,
        SUM(CASE WHEN COALESCE(sb.current_stock, 0) > 0 THEN 1 ELSE 0 END) AS ready_products
    FROM products p
    LEFT JOIN categories c ON c.id = p.category_id
    LEFT JOIN ({$stockSubQuery}) sb ON sb.product_id = p.id
    WHERE p.is_active = 1
    GROUP BY category_name
    ORDER BY ready_products DESC, total_products DESC, category_name ASC
    LIMIT 8
")->fetchAll();

$maxReadyInCategory = 0;
foreach ($categoryRows as $row) {
    $maxReadyInCategory = max($maxReadyInCategory, (int) $row['ready_products']);
}
foreach ($categoryRows as $index => $row) {
    $readyCount = (int) $row['ready_products'];
    $categoryRows[$index]['pct'] = $maxReadyInCategory > 0 ? ($readyCount / $maxReadyInCategory) * 100 : 0;
}

$featuredProducts = $pdo->query("
    SELECT
        p.id,
        p.sku,
        p.barcode,
        p.name,
        p.image_path,
        p.selling_price,
        p.unit,
        COALESCE(c.name, 'ไม่ระบุหมวดหมู่') AS category_name,
        COALESCE(sb.current_stock, 0) AS current_stock
    FROM products p
    LEFT JOIN categories c ON c.id = p.category_id
    LEFT JOIN ({$stockSubQuery}) sb ON sb.product_id = p.id
    WHERE p.is_active = 1
      AND COALESCE(sb.current_stock, 0) > 0
    ORDER BY p.updated_at DESC, p.name ASC
    LIMIT 10
")->fetchAll();

$currentUser = current_user();
$displayName = (string) ($currentUser['full_name'] ?? $currentUser['username'] ?? 'ลูกค้า');

$pageTitle = 'แดชบอร์ดลูกค้า';
require_once __DIR__ . '/templates/header.php';
?>
<section class="panel">
    <div class="panel-head wrap">
        <h1>แดชบอร์ดลูกค้า</h1>
        <div class="row gap-sm">
            <a class="btn btn-small" href="customer_products.php">ดูสินค้าทั้งหมด</a>
            <a class="btn btn-ghost btn-small" href="index2.php">เกี่ยวกับบริษัท</a>
        </div>
    </div>
    <p>ยินดีต้อนรับคุณ <?= h($displayName) ?> สามารถดูรายการสินค้า ตรวจสอบสถานะสต็อก และจัดการข้อมูลบัญชีของคุณได้จากเมนูด้านซ้าย</p>
</section>

<section class="grid-metrics">
    <article class="metric-card">
        <h2>สินค้าทั้งหมด</h2>
        <strong><?= number_format($totalProducts) ?></strong>
    </article>
    <article class="metric-card success">
        <h2>สินค้าพร้อมสั่งซื้อ</h2>
        <strong><?= number_format($readyProducts) ?></strong>
    </article>
    <article class="metric-card warning">
        <h2>สินค้าที่หมดสต็อก</h2>
        <strong><?= number_format($outOfStockProducts) ?></strong>
    </article>
    <article class="metric-card">
        <h2>จำนวนหมวดหมู่</h2>
        <strong><?= number_format($categoryCount) ?></strong>
    </article>
</section>

<section class="dashboard-grid">
    <article class="panel dashboard-card">
        <h2>สินค้าพร้อมขายตามหมวดหมู่</h2>
        <p class="small-muted">แสดงเฉพาะ 8 หมวดหมู่ที่มีสินค้าพร้อมขายมากที่สุด</p>
        <?php if (!$categoryRows): ?>
            <div class="hint">ยังไม่มีข้อมูลหมวดหมู่สินค้า</div>
        <?php else: ?>
            <div class="hbar-list">
                <?php foreach ($categoryRows as $row): ?>
                    <div class="hbar-row">
                        <div class="hbar-meta">
                            <span class="hbar-label"><?= h((string) $row['category_name']) ?></span>
                            <strong><?= number_format((int) $row['ready_products']) ?> / <?= number_format((int) $row['total_products']) ?></strong>
                        </div>
                        <div class="hbar-track">
                            <span class="hbar-fill mix" style="width: <?= round((float) $row['pct'], 2) ?>%"></span>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </article>

    <article class="panel dashboard-card">
        <h2>สินค้าแนะนำ (พร้อมสต็อก)</h2>
        <?php if (!$featuredProducts): ?>
            <div class="hint">ยังไม่มีสินค้าที่พร้อมขายในตอนนี้</div>
        <?php else: ?>
            <div class="table-wrap">
                <table>
                    <thead>
                    <tr>
                        <th>รูป</th>
                        <th>สินค้า</th>
                        <th>หมวดหมู่</th>
                        <th>ราคา</th>
                        <th>คงเหลือ</th>
                    </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($featuredProducts as $product): ?>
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
                            <td class="text-right"><?= number_format((float) $product['current_stock'], 2) ?> <?= h((string) $product['unit']) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </article>
</section>

<?php require_once __DIR__ . '/templates/footer.php';
