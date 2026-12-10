<?php


require_once __DIR__ . '/config.php';
require_once __DIR__ . '/lib/helpers.php';
require_once __DIR__ . '/lib/auth.php';
require_once __DIR__ . '/lib/db.php';
require_once __DIR__ . '/lib/audit.php';

require_internal_user();
$pdo = db();
ensure_digital_signage_categories($pdo);

if (request_method_is_post()) {
    verify_csrf_or_die();

    $action = (string) ($_POST['action'] ?? '');
    $name = trim((string) ($_POST['name'] ?? ''));

    try {
        if ($action === 'add') {
            if ($name === '') {
                throw new RuntimeException('กรุณากรอกชื่อหมวดหมู่');
            }
            $stmt = $pdo->prepare('INSERT INTO categories (name) VALUES (:name)');
            $stmt->execute(['name' => $name]);
            log_admin_action('category.create', 'category', (int) $pdo->lastInsertId(), [
                'name' => $name,
            ]);
            set_flash('success', 'เพิ่มหมวดหมู่เรียบร้อย');
        } elseif ($action === 'update') {
            $id = (int) ($_POST['id'] ?? 0);
            if ($id <= 0 || $name === '') {
                throw new RuntimeException('ข้อมูลสำหรับแก้ไขไม่ถูกต้อง');
            }
            $stmt = $pdo->prepare('UPDATE categories SET name = :name WHERE id = :id');
            $stmt->execute(['id' => $id, 'name' => $name]);
            log_admin_action('category.update', 'category', $id, [
                'name' => $name,
            ]);
            set_flash('success', 'แก้ไขหมวดหมู่เรียบร้อย');
        } elseif ($action === 'delete') {
            $id = (int) ($_POST['id'] ?? 0);
            if ($id <= 0) {
                throw new RuntimeException('รหัสหมวดหมู่ไม่ถูกต้อง');
            }

            $checkStmt = $pdo->prepare('SELECT COUNT(*) FROM products WHERE category_id = :id AND is_active = 1');
            $checkStmt->execute(['id' => $id]);
            $usedCount = (int) $checkStmt->fetchColumn();

            if ($usedCount > 0) {
                throw new RuntimeException('ไม่สามารถลบหมวดหมู่นี้ได้ เพราะยังมีสินค้าที่ใช้งานอยู่');
            }

            $stmt = $pdo->prepare('DELETE FROM categories WHERE id = :id');
            $stmt->execute(['id' => $id]);
            log_admin_action('category.delete', 'category', $id);
            set_flash('success', 'ลบหมวดหมู่เรียบร้อย');
        }
    } catch (Throwable $e) {
        if ($e instanceof PDOException && ($e->errorInfo[0] ?? '') === '23000') {
            set_flash('error', 'ชื่อหมวดหมู่นี้มีอยู่แล้ว');
        } else {
            set_flash('error', $e->getMessage());
        }
    }

    redirect('categories.php');
}

$search = trim((string) ($_GET['q'] ?? ''));
$categoriesStmt = $pdo->prepare('
    SELECT c.id, c.name, c.created_at, COUNT(p.id) AS product_count
    FROM categories c
    LEFT JOIN products p ON p.category_id = c.id AND p.is_active = 1
    WHERE c.name LIKE :search
    GROUP BY c.id, c.name, c.created_at
    ORDER BY c.name ASC
');
$categoriesStmt->execute(['search' => '%' . $search . '%']);
$categories = $categoriesStmt->fetchAll();

$pageTitle = 'หมวดหมู่';
require_once __DIR__ . '/templates/header.php';
?>
<section class="split-grid">
    <article class="panel">
        <h1>เพิ่มหมวดหมู่</h1>
        <form method="post" class="stack">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="add">
            <label>ชื่อหมวดหมู่
                <input type="text" name="name" required maxlength="100" placeholder="เช่น วัตถุดิบ">
            </label>
            <button type="submit" class="btn">บันทึก</button>
        </form>
    </article>

    <article class="panel">
        <h2>รายการหมวดหมู่</h2>
        <form method="get" class="product-search-form category-search-form">
            <input
                class="product-search-input"
                type="search"
                name="q"
                value="<?= h($search) ?>"
                placeholder="ค้นหาชื่อหมวดหมู่"
                aria-label="ค้นหาชื่อหมวดหมู่"
            >
            <button class="btn btn-small" type="submit">ค้นหา</button>
            <?php if ($search !== ''): ?>
                <a class="btn btn-ghost btn-small" href="categories.php">ล้าง</a>
            <?php endif; ?>
        </form>
        <div class="table-wrap">
            <table>
                <thead>
                    <tr>
                        <th>ชื่อหมวดหมู่</th>
                        <th class="text-right">จำนวนสินค้า</th>
                        <th>แก้ไข</th>
                        <th>ลบ</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (!$categories): ?>
                        <tr>
                            <td colspan="4" class="text-center">
                                <?= $search !== '' ? 'ไม่พบหมวดหมู่ที่ตรงกับคำค้น' : 'ยังไม่มีหมวดหมู่' ?>
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($categories as $category): ?>
                            <tr>
                                <td>
                                    <form method="post" class="inline-form">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="action" value="update">
                                        <input type="hidden" name="id" value="<?= (int) $category['id'] ?>">
                                        <input type="text" name="name" value="<?= h($category['name']) ?>" required maxlength="100">
                                        <button class="btn btn-small" type="submit">บันทึก</button>
                                    </form>
                                </td>
                                <td class="text-right"><?= number_format((int) $category['product_count']) ?></td>
                                <td>แก้ไขในตาราง</td>
                                <td>
                                    <form method="post" onsubmit="return confirm('ต้องการลบหมวดหมู่นี้หรือไม่?');">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="action" value="delete">
                                        <input type="hidden" name="id" value="<?= (int) $category['id'] ?>">
                                        <button class="btn btn-danger btn-small" type="submit">ลบ</button>
                                    </form>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </article>
</section>
<?php require_once __DIR__ . '/templates/footer.php';
