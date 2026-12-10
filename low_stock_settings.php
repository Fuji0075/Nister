<?php

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/lib/helpers.php';
require_once __DIR__ . '/lib/auth.php';
require_once __DIR__ . '/lib/db.php';
require_once __DIR__ . '/lib/audit.php';

require_internal_user();
$pdo = db();
ensure_product_image_column($pdo);

$searchValue = $_GET['q'] ?? $_POST['q'] ?? '';
$search = is_string($searchValue) ? trim($searchValue) : '';

if (request_method_is_post()) {
    verify_csrf_or_die();

    try {
        $levels = $_POST['reorder_level'] ?? null;
        if (!is_array($levels) || !$levels) {
            throw new RuntimeException('ไม่มีรายการจุดสั่งซื้อให้บันทึก');
        }

        $validatedLevels = [];
        foreach ($levels as $productId => $rawLevel) {
            $id = (string) $productId;
            if (
                !preg_match('/^[1-9][0-9]{0,9}$/D', $id)
                || (strlen($id) === 10 && strcmp($id, '4294967295') > 0)
                || !is_string($rawLevel)
            ) {
                throw new RuntimeException('ข้อมูลสินค้าไม่ถูกต้อง');
            }

            $rawLevel = trim($rawLevel);
            if (!preg_match('/^[0-9]{1,10}(?:\.[0-9]{1,2})?$/D', $rawLevel)) {
                throw new RuntimeException('จุดสั่งซื้อต้องเป็นจำนวนตั้งแต่ 0 ขึ้นไป และใส่ทศนิยมได้ไม่เกิน 2 ตำแหน่ง');
            }

            $validatedLevels[(int) $id] = $rawLevel;
        }

        $productIds = array_keys($validatedLevels);
        $idPlaceholders = implode(',', array_fill(0, count($productIds), '?'));
        $activeCountStmt = $pdo->prepare("SELECT COUNT(*) FROM products WHERE is_active = 1 AND id IN ({$idPlaceholders})");
        $activeCountStmt->execute($productIds);
        if ((int) $activeCountStmt->fetchColumn() !== count($validatedLevels)) {
            throw new RuntimeException('พบสินค้าที่ไม่มีอยู่หรือถูกปิดใช้งาน กรุณาโหลดหน้าใหม่');
        }

        $pdo->beginTransaction();
        $updateStmt = $pdo->prepare('
            UPDATE products
            SET reorder_level = :reorder_level
            WHERE id = :id AND is_active = 1
        ');
        foreach ($validatedLevels as $productId => $level) {
            $updateStmt->execute([
                'id' => $productId,
                'reorder_level' => $level,
            ]);
        }

        $pdo->commit();
        log_admin_action('product.reorder_level.bulk_update', 'product', null, [
            'updated_count' => count($validatedLevels),
            'search' => $search,
        ]);
        set_flash('success', 'บันทึกจุดสั่งซื้อ ' . number_format(count($validatedLevels)) . ' รายการเรียบร้อย');
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        set_flash('error', $e->getMessage());
    }

    redirect('low_stock_settings.php' . ($search !== '' ? '?q=' . rawurlencode($search) : ''));
}

$whereSql = '';
$params = [];
if ($search !== '') {
    $whereSql = 'AND (p.name LIKE :name OR p.sku LIKE :sku OR p.barcode LIKE :barcode)';
    $searchPattern = '%' . $search . '%';
    $params = [
        'name' => $searchPattern,
        'sku' => $searchPattern,
        'barcode' => $searchPattern,
    ];
}

$productsStmt = $pdo->prepare("
    SELECT
        p.id,
        p.sku,
        COALESCE(NULLIF(p.barcode, ''), p.sku) AS barcode,
        p.name,
        p.image_path,
        p.unit,
        p.reorder_level,
        COALESCE(SUM(CASE WHEN sm.movement_type = 'IN' THEN sm.qty ELSE -sm.qty END), 0) AS current_stock
    FROM products p
    LEFT JOIN stock_movements sm ON sm.product_id = p.id
    WHERE p.is_active = 1 {$whereSql}
    GROUP BY p.id, p.sku, p.barcode, p.name, p.image_path, p.unit, p.reorder_level
    ORDER BY p.name ASC
");
$productsStmt->execute($params);
$products = $productsStmt->fetchAll();

$pageTitle = 'ตั้งค่าจุดสั่งซื้อ';
require_once __DIR__ . '/templates/header.php';
?>
<section class="panel">
    <div class="panel-head wrap">
        <div>
            <h1>ตั้งค่าจุดสั่งซื้อสินค้า</h1>
            <p class="mt-sm">กำหนดจำนวนขั้นต่ำที่ต้องการให้แจ้งเตือน โดยใช้หน่วยหลักของสินค้า</p>
        </div>
        <?php if (is_admin_user()): ?>
            <a class="btn btn-ghost btn-small" href="alerts.php">ตั้งค่าช่องทางแจ้งเตือน</a>
        <?php endif; ?>
    </div>

    <form method="get" class="product-search-form category-search-form">
        <input
            class="product-search-input"
            type="search"
            name="q"
            value="<?= h($search) ?>"
            placeholder="ค้นหาชื่อสินค้า, SKU หรือบาร์โค้ด"
            aria-label="ค้นหาสินค้า"
        >
        <button class="btn btn-small" type="submit">ค้นหา</button>
        <?php if ($search !== ''): ?>
            <a class="btn btn-ghost btn-small" href="low_stock_settings.php">ล้าง</a>
        <?php endif; ?>
    </form>

    <div class="hint">ตัวอย่าง: หน่วยหลัก “อัน” และจุดสั่งซื้อ 5 ระบบจะแจ้งเตือนเมื่อเหลือ 5 อันหรือน้อยกว่า หากตั้งเป็น 0 จะแจ้งเตือนเมื่อสินค้าไม่มีคงเหลือ</div>

    <form method="post">
        <?= csrf_field() ?>
        <input type="hidden" name="q" value="<?= h($search) ?>">
        <div class="table-wrap">
            <table>
                <thead>
                    <tr>
                        <th>รูป</th>
                        <th>สินค้า</th>
                        <th>SKU / บาร์โค้ด</th>
                        <th class="text-right">คงเหลือ</th>
                        <th>หน่วยหลัก</th>
                        <th class="text-right">จุดสั่งซื้อ</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (!$products): ?>
                        <tr>
                            <td colspan="6" class="text-center">
                                <?= $search !== '' ? 'ไม่พบสินค้าที่ตรงกับคำค้น' : 'ยังไม่มีสินค้า' ?>
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($products as $product): ?>
                            <tr>
                                <td class="image-cell">
                                    <?php if (!empty($product['image_path'])): ?>
                                        <a class="product-image-link" href="<?= h((string) $product['image_path']) ?>" aria-label="ดูรูปสินค้า <?= h((string) $product['name']) ?>">
                                            <img
                                                class="product-thumb low-stock-product-image"
                                                src="<?= h((string) $product['image_path']) ?>"
                                                alt="<?= h((string) $product['name']) ?>"
                                                loading="lazy"
                                                decoding="async"
                                            >
                                        </a>
                                    <?php else: ?>
                                        <span class="low-stock-image-placeholder" aria-label="ไม่มีรูปสินค้า">รูปสินค้า</span>
                                    <?php endif; ?>
                                </td>
                                <td><strong><?= h((string) $product['name']) ?></strong></td>
                                <td>
                                    <div><?= h((string) $product['sku']) ?></div>
                                    <code><?= h((string) $product['barcode']) ?></code>
                                </td>
                                <td class="text-right"><?= number_format((float) $product['current_stock'], 2) ?></td>
                                <td><?= h((string) $product['unit']) ?></td>
                                <td class="text-right">
                                    <input
                                        class="reorder-level-input"
                                        type="number"
                                        name="reorder_level[<?= (int) $product['id'] ?>]"
                                        min="0"
                                        max="9999999999.99"
                                        step="0.01"
                                        inputmode="decimal"
                                        value="<?= h((string) $product['reorder_level']) ?>"
                                        aria-label="จุดสั่งซื้อ <?= h((string) $product['name']) ?> หน่วย <?= h((string) $product['unit']) ?>"
                                        required
                                    >
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>

        <?php if ($products): ?>
            <div class="row gap-sm mt-sm">
                <button class="btn" type="submit">บันทึกจุดสั่งซื้อ</button>
                <span class="small-muted">บันทึกเฉพาะสินค้าที่แสดงในรายการนี้</span>
            </div>
        <?php endif; ?>
    </form>
</section>
<?php require_once __DIR__ . '/templates/footer.php';
