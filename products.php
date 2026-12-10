<?php


require_once __DIR__ . '/config.php';
require_once __DIR__ . '/lib/helpers.php';
require_once __DIR__ . '/lib/auth.php';
require_once __DIR__ . '/lib/db.php';
require_once __DIR__ . '/lib/audit.php';

require_internal_user();
$pdo = db();
ensure_product_image_column($pdo);
ensure_product_barcode_column($pdo);
ensure_product_default_lot_column($pdo);
ensure_product_units_table($pdo);

if (request_method_is_post()) {
    verify_csrf_or_die();

    $action = (string) ($_POST['action'] ?? '');
    if ($action === 'delete') { 
        $id = (int) ($_POST['id'] ?? 0);
        if ($id > 0) {
            $stmt = $pdo->prepare('UPDATE products SET is_active = 0 WHERE id = :id');
            $stmt->execute(['id' => $id]);
            log_admin_action('product.archive', 'product', $id);
            set_flash('success', 'เก็บสินค้านี้เข้าคลังข้อมูลแล้ว');
        } else {
            set_flash('error', 'รหัสสินค้าไม่ถูกต้อง');
        }
    }

    redirect('products.php');
}

$search = trim((string) ($_GET['q'] ?? ''));
$where = 'p.is_active = 1';
$params = [];

if ($search !== '') {
    $where .= ' AND (p.name LIKE :q OR p.sku LIKE :q OR p.barcode LIKE :q OR p.default_lot_no LIKE :q)';
    $params['q'] = '%' . $search . '%';
}

$sql = "
    SELECT
        p.id,
        p.sku,
        p.barcode,
        p.default_lot_no,
        p.name,
        p.image_path,
        p.unit,
        p.cost_price,
        p.selling_price,
        p.reorder_level,
        c.name AS category_name,
        COALESCE(SUM(CASE WHEN sm.movement_type = 'IN' THEN sm.qty ELSE -sm.qty END), 0) AS current_stock
    FROM products p
    LEFT JOIN categories c ON c.id = p.category_id
    LEFT JOIN stock_movements sm ON sm.product_id = p.id
    WHERE {$where}
    GROUP BY p.id, p.sku, p.barcode, p.default_lot_no, p.name, p.image_path, p.unit, p.cost_price, p.selling_price, p.reorder_level, c.name
    ORDER BY p.name ASC
";
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$products = $stmt->fetchAll();

$pageTitle = 'สินค้า';
require_once __DIR__ . '/templates/header.php';
?>
<section class="panel">
    <div class="panel-head wrap products-panel-head">
        <h1>สินค้า</h1>
        <div class="products-toolbar">
            <form method="get" class="product-search-form">
                <input class="product-search-input" type="text" name="q" value="<?= h($search) ?>" placeholder="ค้นหาบาร์โค้ด, SKU, ล็อตเริ่มต้น หรือชื่อสินค้า">
                <button type="submit" class="btn btn-small">ค้นหา</button>
                <?php if ($search !== ''): ?>
                    <a class="btn btn-ghost btn-small" href="products.php">ล้างค่า</a>
                <?php endif; ?>
            </form>
            <div class="row gap-sm products-action-row">
                <a class="btn btn-ghost" href="barcode_print.php">พิมพ์บาร์โค้ด</a>
                <a class="btn" href="product_form.php">+ เพิ่มสินค้า</a>
            </div>
        </div>
    </div>

    <div class="table-wrap">
        <table>
            <thead>
                <tr>
                    <th>รูปภาพ</th>
                    <th>รหัสสินค้า (SKU)</th>
                    <th>บาร์โค้ด</th>
                    <th>ล็อตเริ่มต้น</th>
                    <th>ชื่อสินค้า</th>
                    <th>หมวดหมู่</th>
                    <th class="text-right">คงเหลือ</th>
                    <th>หน่วย</th>
                    <th class="text-right">ทุน</th>
                    <th class="text-right">ราคาขาย</th>
                    <th class="text-right">จุดสั่งซื้อ</th>
                    <th>จัดการ</th>
                </tr>
            </thead>
            <tbody>
                <?php if (!$products): ?>
                    <tr><td colspan="12" class="text-center">ไม่พบสินค้า</td></tr>
                <?php else: ?>
                    <?php foreach ($products as $row): ?>
                        <?php $isLow = (float) $row['current_stock'] <= (float) $row['reorder_level']; ?>
                        <tr>
                            <td class="image-cell">
                                <?php if (!empty($row['image_path'])): ?>
                                    <img class="product-thumb" src="<?= h($row['image_path']) ?>" alt="<?= h($row['name']) ?>">
                                <?php else: ?>
                                    <span class="img-placeholder">ไม่มีรูป</span>
                                <?php endif; ?>
                            </td>
                            <td><?= h($row['sku']) ?></td>
                            <td><code><?= h((string) ($row['barcode'] ?: $row['sku'])) ?></code></td>
                            <td><code><?= h((string) ($row['default_lot_no'] ?: '-')) ?></code></td>
                            <td>
                                <?= h($row['name']) ?>
                                <?php if ($isLow): ?>
                                    <span class="badge badge-out">สต็อกต่ำ</span>
                                <?php endif; ?>
                            </td>
                            <td><?= h($row['category_name'] ?? '-') ?></td>
                            <td class="text-right"><?= number_format((float) $row['current_stock'], 2) ?></td>
                            <td><?= h($row['unit']) ?></td>
                            <td class="text-right"><?= number_format((float) $row['cost_price'], 2) ?></td>
                            <td class="text-right"><?= number_format((float) $row['selling_price'], 2) ?></td>
                            <td class="text-right"><?= number_format((float) $row['reorder_level'], 2) ?></td>
                            <td>
                                <div class="row gap-sm">
                                    <a class="btn btn-small" href="product_form.php?id=<?= (int) $row['id'] ?>">แก้ไข</a>
                                    <a class="btn btn-ghost btn-small" href="barcode_print.php?product_id=<?= (int) $row['id'] ?>&copies=1">บาร์โค้ด</a>
                                    <form method="post" onsubmit="return confirm('ต้องการเก็บสินค้านี้เข้าคลังข้อมูลหรือไม่?');">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="action" value="delete">
                                        <input type="hidden" name="id" value="<?= (int) $row['id'] ?>">
                                        <button type="submit" class="btn btn-danger btn-small">ลบ</button>
                                    </form>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</section>
<?php require_once __DIR__ . '/templates/footer.php';
