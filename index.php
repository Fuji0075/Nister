<?php


require_once __DIR__ . '/config.php';
require_once __DIR__ . '/lib/helpers.php';
require_once __DIR__ . '/lib/auth.php';
require_once __DIR__ . '/lib/db.php';

require_admin();
$pdo = db();
ensure_product_barcode_column($pdo);
ensure_stock_movement_extensions($pdo);

$stockExpr = "COALESCE(SUM(CASE WHEN sm.movement_type = 'IN' THEN sm.qty ELSE -sm.qty END), 0)";

$totalProducts = (int) $pdo->query('SELECT COUNT(*) FROM products WHERE is_active = 1')->fetchColumn();
$totalCategories = (int) $pdo->query('SELECT COUNT(*) FROM categories')->fetchColumn();

$lowStockSql = "
    SELECT COUNT(*)
    FROM (
        SELECT p.id
        FROM products p
        LEFT JOIN stock_movements sm ON sm.product_id = p.id
        WHERE p.is_active = 1
        GROUP BY p.id, p.reorder_level
        HAVING {$stockExpr} <= p.reorder_level
    ) AS low_stock
";
$lowStockCount = (int) $pdo->query($lowStockSql)->fetchColumn();

$stockInMonth = (float) $pdo->query("
    SELECT COALESCE(SUM(qty), 0)
    FROM stock_movements
    WHERE movement_type = 'IN'
      AND loan_slip_id IS NULL
      AND COALESCE(reference_no, '') NOT LIKE 'RET-%'
      AND COALESCE(reference_no, '') NOT LIKE 'RPR-%'
      AND DATE_FORMAT(movement_date, '%Y-%m') = DATE_FORMAT(CURRENT_DATE, '%Y-%m')
")->fetchColumn();
$stockOutMonth = (float) $pdo->query("
    SELECT COALESCE(SUM(qty), 0)
    FROM stock_movements
    WHERE movement_type = 'OUT'
      AND COALESCE(is_returnable, 0) = 0
      AND loan_slip_id IS NULL
      AND DATE_FORMAT(movement_date, '%Y-%m') = DATE_FORMAT(CURRENT_DATE, '%Y-%m')
")->fetchColumn();
$stockBalanceMonth = $stockInMonth - $stockOutMonth;

$monthlyFlowRows = $pdo->query("
    SELECT
        DATE_FORMAT(movement_date, '%Y-%m') AS ym,
        COALESCE(SUM(CASE
            WHEN movement_type = 'IN'
              AND loan_slip_id IS NULL
              AND COALESCE(reference_no, '') NOT LIKE 'RET-%'
              AND COALESCE(reference_no, '') NOT LIKE 'RPR-%'
            THEN qty ELSE 0 END), 0) AS qty_in,
        COALESCE(SUM(CASE
            WHEN movement_type = 'OUT' AND COALESCE(is_returnable, 0) = 0 AND loan_slip_id IS NULL
            THEN qty ELSE 0 END), 0) AS qty_out
    FROM stock_movements
    WHERE movement_date >= DATE_FORMAT(DATE_SUB(CURRENT_DATE, INTERVAL 5 MONTH), '%Y-%m-01')
    GROUP BY ym
")->fetchAll();
$monthlyFlowMap = [];
foreach ($monthlyFlowRows as $row) {
    $monthlyFlowMap[(string) $row['ym']] = [
        'qty_in' => (float) $row['qty_in'],
        'qty_out' => (float) $row['qty_out'],
    ];
}
$monthlyFlow = [];
$flowMonthCursor = new DateTimeImmutable('first day of -5 months');
for ($i = 0; $i < 6; $i++) {
    $monthKey = $flowMonthCursor->format('Y-m');
    $monthIn = $monthlyFlowMap[$monthKey]['qty_in'] ?? 0.0;
    $monthOut = $monthlyFlowMap[$monthKey]['qty_out'] ?? 0.0;
    $monthlyFlow[] = [
        'label' => $flowMonthCursor->format('m/y'),
        'qty_in' => $monthIn,
        'qty_out' => $monthOut,
    ];
    $flowMonthCursor = $flowMonthCursor->modify('+1 month');
}
$maxMonthlyFlow = 0.0;
foreach ($monthlyFlow as $flow) {
    $maxMonthlyFlow = max($maxMonthlyFlow, (float) $flow['qty_in'], (float) $flow['qty_out']);
}
foreach ($monthlyFlow as $index => $flow) {
    $monthlyFlow[$index]['in_pct'] = $maxMonthlyFlow > 0 ? ((float) $flow['qty_in'] / $maxMonthlyFlow) * 100 : 0;
    $monthlyFlow[$index]['out_pct'] = $maxMonthlyFlow > 0 ? ((float) $flow['qty_out'] / $maxMonthlyFlow) * 100 : 0;
}

$categoryDistributionRows = $pdo->query("
    SELECT
        COALESCE(c.name, 'ไม่ระบุหมวดหมู่') AS category_name,
        COUNT(*) AS product_count
    FROM products p
    LEFT JOIN categories c ON c.id = p.category_id
    WHERE p.is_active = 1
    GROUP BY category_name
    ORDER BY product_count DESC, category_name ASC
    LIMIT 8
")->fetchAll();
$maxCategoryProductCount = 0;
foreach ($categoryDistributionRows as $row) {
    $maxCategoryProductCount = max($maxCategoryProductCount, (int) $row['product_count']);
}
foreach ($categoryDistributionRows as $index => $row) {
    $count = (int) $row['product_count'];
    $categoryDistributionRows[$index]['pct'] = $maxCategoryProductCount > 0 ? ($count / $maxCategoryProductCount) * 100 : 0;
}

$categoryStockValueRows = $pdo->query("
    SELECT
        COALESCE(c.name, 'ไม่ระบุหมวดหมู่') AS category_name,
        COALESCE(SUM(
            CASE
                WHEN stocks.current_stock > 0 THEN stocks.current_stock * p.cost_price
                ELSE 0
            END
        ), 0) AS stock_value
    FROM products p
    LEFT JOIN categories c ON c.id = p.category_id
    LEFT JOIN (
        SELECT
            product_id,
            COALESCE(SUM(CASE WHEN movement_type = 'IN' THEN qty ELSE -qty END), 0) AS current_stock
        FROM stock_movements
        GROUP BY product_id
    ) stocks ON stocks.product_id = p.id
    WHERE p.is_active = 1
    GROUP BY category_name
    ORDER BY stock_value DESC, category_name ASC
    LIMIT 8
")->fetchAll();
$maxCategoryStockValue = 0.0;
foreach ($categoryStockValueRows as $row) {
    $maxCategoryStockValue = max($maxCategoryStockValue, (float) $row['stock_value']);
}
foreach ($categoryStockValueRows as $index => $row) {
    $value = (float) $row['stock_value'];
    $categoryStockValueRows[$index]['pct'] = $maxCategoryStockValue > 0 ? ($value / $maxCategoryStockValue) * 100 : 0;
}

$lowStockCriticalRows = $pdo->query("
    SELECT
        risk.name,
        risk.barcode,
        risk.unit,
        risk.reorder_level,
        risk.current_stock
    FROM (
        SELECT
            p.name,
            COALESCE(NULLIF(p.barcode, ''), p.sku) AS barcode,
            p.unit,
            p.reorder_level,
            COALESCE(SUM(CASE WHEN sm.movement_type = 'IN' THEN sm.qty ELSE -sm.qty END), 0) AS current_stock
        FROM products p
        LEFT JOIN stock_movements sm ON sm.product_id = p.id
        WHERE p.is_active = 1
        GROUP BY p.id, p.name, p.barcode, p.sku, p.unit, p.reorder_level
        HAVING COALESCE(SUM(CASE WHEN sm.movement_type = 'IN' THEN sm.qty ELSE -sm.qty END), 0) <= p.reorder_level
    ) AS risk
    ORDER BY (risk.reorder_level - risk.current_stock) DESC, risk.name ASC
    LIMIT 8
")->fetchAll();
foreach ($lowStockCriticalRows as $index => $row) {
    $current = (float) $row['current_stock'];
    $reorder = (float) $row['reorder_level'];
    $ratioPct = $reorder > 0 ? ($current / $reorder) * 100 : 100;
    $ratioPct = min(100, max(0, $ratioPct));
    $statusClass = 'ok';
    if ($current <= 0) {
        $statusClass = 'critical';
    } elseif ($ratioPct < 50) {
        $statusClass = 'warning';
    }

    $lowStockCriticalRows[$index]['ratio_pct'] = $ratioPct;
    $lowStockCriticalRows[$index]['status_class'] = $statusClass;
}

$latestMovements = $pdo->query("
    SELECT sm.id, sm.movement_type, sm.qty, sm.qty_input, sm.unit_name, sm.movement_date, sm.reference_no,
           p.name AS product_name, p.sku, p.barcode, u.full_name
    FROM stock_movements sm
    INNER JOIN products p ON p.id = sm.product_id
    LEFT JOIN users u ON u.id = sm.created_by
    WHERE sm.loan_slip_id IS NULL
      AND COALESCE(sm.is_returnable, 0) = 0
      AND COALESCE(sm.reference_no, '') NOT LIKE 'RET-%'
      AND COALESCE(sm.reference_no, '') NOT LIKE 'RPR-%'
    ORDER BY sm.movement_date DESC, sm.id DESC
    LIMIT 10
")->fetchAll();

$pageTitle = 'แดชบอร์ดผู้ดูแลระบบ';
require_once __DIR__ . '/templates/header.php';
?>
<section class="grid-metrics">
    <article class="metric-card">
        <h2>สินค้าทั้งหมด</h2>
        <strong><?= number_format($totalProducts) ?></strong>
    </article>
    <article class="metric-card">
        <h2>หมวดหมู่ทั้งหมด</h2>
        <strong><?= number_format($totalCategories) ?></strong>
    </article>
    <article class="metric-card warning">
        <h2>สินค้าสต็อกต่ำ</h2>
        <strong><?= number_format($lowStockCount) ?></strong>
    </article>
    <article class="metric-card success">
        <h2>รับเข้าเดือนนี้</h2>
        <strong><?= number_format($stockInMonth, 2) ?></strong>
    </article>
    <article class="metric-card danger">
        <h2>เบิกออกเดือนนี้</h2>
        <strong><?= number_format($stockOutMonth, 2) ?></strong>
    </article>
    <article class="metric-card <?= $stockBalanceMonth >= 0 ? 'success' : 'danger' ?>">
        <h2>สุทธิเดือนนี้</h2>
        <strong><?= number_format($stockBalanceMonth, 2) ?></strong>
    </article>
</section>

<section class="dashboard-grid">
    <article class="panel dashboard-card dashboard-span-2">
        <div class="panel-head">
            <h2>ภาพรวมรับเข้า/เบิกออก (ย้อนหลัง 6 เดือน)</h2>
            <span class="small-muted">เดือนที่สูงสุด: <?= number_format($maxMonthlyFlow, 2) ?> หน่วย</span>
        </div>
        <div class="month-flow-chart">
            <?php foreach ($monthlyFlow as $item): ?>
                <div class="month-flow-col">
                    <div class="month-flow-bars">
                        <span class="month-flow-bar in" style="--bar-h: <?= number_format((float) $item['in_pct'], 2, '.', '') ?>%" title="รับเข้า: <?= number_format((float) $item['qty_in'], 2) ?>"></span>
                        <span class="month-flow-bar out" style="--bar-h: <?= number_format((float) $item['out_pct'], 2, '.', '') ?>%" title="เบิกออก: <?= number_format((float) $item['qty_out'], 2) ?>"></span>
                    </div>
                    <div class="month-flow-values">รับ <?= number_format((float) $item['qty_in'], 0) ?> / จ่าย <?= number_format((float) $item['qty_out'], 0) ?></div>
                    <div class="month-flow-label"><?= h((string) $item['label']) ?></div>
                </div>
            <?php endforeach; ?>
        </div>
        <div class="chart-legend">
            <span><i class="legend-dot in"></i>รับเข้า</span>
            <span><i class="legend-dot out"></i>เบิกออก</span>
        </div>
    </article>

    <article class="panel dashboard-card">
        <div class="panel-head">
            <h2>สัดส่วนหมวดหมู่</h2>
            <span class="small-muted">นับตามจำนวนสินค้า</span>
        </div>
        <div class="hbar-list">
            <?php if (!$categoryDistributionRows): ?>
                <div class="hint">ยังไม่มีข้อมูลหมวดหมู่</div>
            <?php else: ?>
                <?php foreach ($categoryDistributionRows as $row): ?>
                    <div class="hbar-row">
                        <div class="hbar-meta">
                            <span class="hbar-label"><?= h((string) $row['category_name']) ?></span>
                            <b><?= number_format((int) $row['product_count']) ?></b>
                        </div>
                        <div class="hbar-track">
                            <span class="hbar-fill mix" style="width: <?= number_format((float) $row['pct'], 2, '.', '') ?>%"></span>
                        </div>
                    </div>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>
    </article>

    <article class="panel dashboard-card">
        <div class="panel-head">
            <h2>มูลค่าสต็อก</h2>
            <span class="small-muted">ประเมินจากราคาทุน</span>
        </div>
        <div class="hbar-list">
            <?php if (!$categoryStockValueRows): ?>
                <div class="hint">ยังไม่มีข้อมูลมูลค่า</div>
            <?php else: ?>
                <?php foreach ($categoryStockValueRows as $row): ?>
                    <div class="hbar-row">
                        <div class="hbar-meta">
                            <span class="hbar-label"><?= h((string) $row['category_name']) ?></span>
                            <b><?= number_format((float) $row['stock_value'], 2) ?></b>
                        </div>
                        <div class="hbar-track">
                            <span class="hbar-fill value" style="width: <?= number_format((float) $row['pct'], 2, '.', '') ?>%"></span>
                        </div>
                    </div>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>
    </article>

    <article class="panel dashboard-card dashboard-span-2">
        <div class="panel-head">
            <h2>ความเสี่ยงสต็อกต่ำ (สูงสุด 8 รายการ)</h2>
            <span class="small-muted">ใกล้หรือต่ำกว่าจุดสั่งซื้อ</span>
        </div>
        <div class="risk-list">
            <?php if (!$lowStockCriticalRows): ?>
                <div class="hint">ขณะนี้ไม่มีความเสี่ยงสต็อกต่ำ</div>
            <?php else: ?>
                <?php foreach ($lowStockCriticalRows as $row): ?>
                    <div class="risk-item">
                        <div class="risk-meta">
                            <div>
                                <strong><?= h((string) $row['name']) ?></strong>
                                <small><?= h((string) $row['barcode']) ?></small>
                            </div>
                            <span class="risk-values"><?= number_format((float) $row['current_stock'], 2) ?> / <?= number_format((float) $row['reorder_level'], 2) ?> <?= h((string) $row['unit']) ?></span>
                        </div>
                        <div class="risk-track">
                            <span class="risk-fill <?= h((string) $row['status_class']) ?>" style="width: <?= number_format((float) $row['ratio_pct'], 2, '.', '') ?>%"></span>
                        </div>
                    </div>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>
    </article>
</section>

<section class="panel">
    <div class="panel-head">
        <h2>รายการเคลื่อนไหวล่าสุด</h2>
        <a class="btn btn-small" href="stock_movements.php">รับเข้า/เบิกออก</a>
    </div>

    <div class="table-wrap">
        <table>
            <thead>
                <tr>
                    <th>วันที่</th>
                    <th>สินค้า</th>
                    <th>ประเภท</th>
                    <th class="text-right">จำนวน</th>
                    <th>เลขอ้างอิง</th>
                    <th>ผู้บันทึก</th>
                </tr>
            </thead>
            <tbody>
                <?php if (!$latestMovements): ?>
                    <tr><td colspan="6" class="text-center">ยังไม่มีข้อมูล</td></tr>
                <?php else: ?>
                    <?php foreach ($latestMovements as $row): ?>
                        <?php
                        $displayQty = $row['qty_input'] !== null ? (float) $row['qty_input'] : (float) $row['qty'];
                        $displayUnit = (string) ($row['unit_name'] ?? '');
                        ?>
                        <tr>
                            <td><?= h(date('d/m/Y H:i', strtotime($row['movement_date']))) ?></td>
                            <td><?= h($row['product_name']) ?> (<?= h((string) ($row['barcode'] ?: $row['sku'])) ?>)</td>
                            <td>
                                <span class="badge <?= $row['movement_type'] === 'IN' ? 'badge-in' : 'badge-out' ?>">
                                    <?= movement_type_label((string) $row['movement_type']) ?>
                                </span>
                            </td>
                            <td class="text-right"><?= number_format($displayQty, 2) ?> <?= h($displayUnit) ?></td>
                            <td><?= h((string) $row['reference_no']) ?></td>
                            <td><?= h($row['full_name'] ?? '-') ?></td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</section>
<?php require_once __DIR__ . '/templates/footer.php';
