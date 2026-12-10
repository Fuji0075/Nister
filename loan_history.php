<?php

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/lib/helpers.php';
require_once __DIR__ . '/lib/auth.php';
require_once __DIR__ . '/lib/db.php';
require_once __DIR__ . '/lib/returns.php';

require_internal_user();
$pdo = db();
ensure_loan_slip_table($pdo);
ensure_return_slip_tables($pdo);

$searchValue = $_GET['name'] ?? '';
$searchName = is_scalar($searchValue) ? trim((string) $searchValue) : '';
$searchPattern = '%' . $searchName . '%';

$loanStmt = $pdo->prepare("
    SELECT ls.id, ls.slip_code, ls.borrower_name, ls.return_due_date, ls.status, ls.created_at,
           (SELECT COUNT(*)
            FROM stock_movements sm
            WHERE sm.loan_slip_id = ls.id AND sm.movement_type = 'OUT') AS item_count
    FROM loan_slips ls
    WHERE ls.borrower_name LIKE :borrower_name
       OR EXISTS (
           SELECT 1 FROM return_slips rs
           WHERE rs.loan_slip_id = ls.id AND rs.borrower_name LIKE :return_name
       )
    ORDER BY ls.created_at DESC
    LIMIT 200
");
$loanStmt->execute([
    'borrower_name' => $searchPattern,
    'return_name' => $searchPattern,
]);
$loans = $loanStmt->fetchAll();

$returnStmt = $pdo->prepare("
    SELECT rs.id, rs.return_code, rs.loan_slip_id, rs.borrower_name, rs.created_at,
           ls.slip_code AS loan_slip_code, ls.borrower_name AS loan_borrower_name,
           ls.return_due_date, ls.status AS loan_status, ls.created_at AS loan_created_at,
           (SELECT COUNT(*)
            FROM stock_movements sm
            WHERE sm.loan_slip_id = ls.id AND sm.movement_type = 'OUT') AS loan_item_count,
           COUNT(rsi.id) AS item_count,
           SUM(CASE WHEN rsi.disposition = 'repair' THEN 1 ELSE 0 END) AS repair_count
    FROM return_slips rs
    LEFT JOIN loan_slips ls ON ls.id = rs.loan_slip_id
    LEFT JOIN return_slip_items rsi ON rsi.return_slip_id = rs.id
    WHERE rs.borrower_name LIKE :return_name OR ls.borrower_name LIKE :loan_name
    GROUP BY rs.id, rs.return_code, rs.loan_slip_id, rs.borrower_name, rs.created_at,
             ls.id, ls.slip_code, ls.borrower_name, ls.return_due_date, ls.status, ls.created_at
    ORDER BY rs.created_at DESC
    LIMIT 500
");
$returnStmt->execute([
    'return_name' => $searchPattern,
    'loan_name' => $searchPattern,
]);
$returns = $returnStmt->fetchAll();

$groups = [];
foreach ($loans as $loan) {
    $loanStatus = 'ไม่ทราบสถานะ';
    if ($loan['status'] === 'pending_signature') {
        $loanStatus = 'รอตรวจลายเซ็น';
    } elseif ($loan['status'] === 'active') {
        $loanStatus = 'กำลังยืม';
    } elseif ($loan['status'] === 'returned') {
        $loanStatus = 'คืนครบแล้ว';
    }
    $groupKey = 'loan:' . (int) $loan['id'];
    $groups[$groupKey] = [
        'loan_slip_code' => (string) $loan['slip_code'],
        'code' => (string) $loan['slip_code'],
        'borrower_name' => (string) $loan['borrower_name'],
        'created_at' => (string) $loan['created_at'],
        'return_due_date' => (string) $loan['return_due_date'],
        'item_count' => (int) $loan['item_count'],
        'description' => $loanStatus,
        'loan_link' => 'loan_form.php?code=' . rawurlencode((string) $loan['slip_code']),
        'returns' => [],
    ];
}
foreach ($returns as $return) {
    $loanSlipId = $return['loan_slip_id'] !== null ? (int) $return['loan_slip_id'] : 0;
    $groupKey = $loanSlipId > 0 ? 'loan:' . $loanSlipId : 'return:' . (int) $return['id'];
    if (!isset($groups[$groupKey])) {
        $groups[$groupKey] = [
            'loan_slip_code' => (string) ($return['loan_slip_code'] ?? ''),
            'code' => (string) ($return['loan_slip_code'] ?: $return['return_code']),
            'borrower_name' => (string) ($return['loan_borrower_name'] ?: $return['borrower_name']),
            'created_at' => (string) ($return['loan_created_at'] ?: $return['created_at']),
            'return_due_date' => (string) ($return['return_due_date'] ?? ''),
            'item_count' => (int) ($return['loan_item_count'] ?? $return['item_count']),
            'description' => $return['loan_status'] === 'returned'
                ? 'คืนครบแล้ว'
                : 'มีรายการคืน',
            'loan_link' => !empty($return['loan_slip_code'])
                ? 'loan_form.php?code=' . rawurlencode((string) $return['loan_slip_code'])
                : '',
            'returns' => [],
        ];
    }
    $groups[$groupKey]['returns'][] = [
        'code' => (string) $return['return_code'],
        'created_at' => (string) $return['created_at'],
        'item_count' => (int) $return['item_count'],
        'description' => (int) $return['repair_count'] > 0 ? 'มีรายการส่งซ่อม' : 'รับคืนแล้ว',
        'link' => 'return_form.php?code=' . rawurlencode((string) $return['return_code']),
    ];
}
$history = array_values($groups);
foreach ($history as &$group) {
    usort($group['returns'], static fn(array $a, array $b): int => strcmp($b['created_at'], $a['created_at']));
}
unset($group);
usort($history, static fn(array $a, array $b): int => strcmp($b['created_at'], $a['created_at']));
$history = array_slice($history, 0, 300);

$pageTitle = 'ประวัติยืม/คืนอุปกรณ์';
require_once __DIR__ . '/templates/header.php';
?>
<section class="panel">
    <div class="panel-head wrap">
        <h1>ประวัติการยืม / คืนอุปกรณ์</h1>
        <div class="row gap-sm">
            <a class="btn btn-ghost btn-small" href="loans.php">สร้างใบยืม</a>
            <a class="btn btn-ghost btn-small" href="returns.php">รายการคืน</a>
        </div>
    </div>
    <form method="get" class="filter-grid">
        <label>ค้นหาชื่อผู้ยืม
            <input type="search" name="name" maxlength="120" value="<?= h($searchName) ?>" placeholder="พิมพ์ชื่อผู้ยืม">
        </label>
        <div class="row gap-sm">
            <button type="submit" class="btn">ค้นหา</button>
            <?php if ($searchName !== ''): ?><a class="btn btn-ghost" href="loan_history.php">ล้างคำค้น</a><?php endif; ?>
        </div>
    </form>

    <div class="table-wrap">
        <table>
            <thead>
                <tr><th>เลขที่ใบงาน</th><th>ชื่อผู้ยืม</th><th>วันที่ยืม</th><th>กำหนดคืน</th><th>อุปกรณ์</th><th>สถานะ</th><th>เอกสารในใบงาน</th></tr>
            </thead>
            <tbody>
                <?php if (!$history): ?>
                    <tr><td colspan="7" class="text-center">ไม่พบประวัติ<?= $searchName !== '' ? 'ของชื่อนี้' : '' ?></td></tr>
                <?php else: ?>
                    <?php foreach ($history as $entry): ?>
                        <tr>
                            <td><?= h($entry['code']) ?></td>
                            <td><?= h($entry['borrower_name']) ?></td>
                            <td><?= h(date('d/m/Y H:i', strtotime($entry['created_at']))) ?></td>
                            <td><?= $entry['return_due_date'] !== '' ? h(date('d/m/Y', strtotime($entry['return_due_date']))) : '-' ?></td>
                            <td><?= (int) $entry['item_count'] ?> รายการ</td>
                            <td><?= h($entry['description']) ?></td>
                            <td>
                                <?php if ($entry['loan_link'] !== ''): ?>
                                    <a class="btn btn-ghost btn-small" href="<?= h($entry['loan_link']) ?>">เปิดใบงาน</a>
                                    <?php if ($entry['returns']): ?>
                                        <div class="small-muted">ใบคืน <?= count($entry['returns']) ?> ครั้ง</div>
                                    <?php endif; ?>
                                <?php elseif ($entry['returns']): ?>
                                    <a class="btn btn-ghost btn-small" href="<?= h($entry['returns'][0]['link']) ?>">เปิดรายละเอียดใบคืน</a>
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
    <p class="small-muted">ใบยืมและใบคืนที่เชื่อมกันจะแสดงเป็นใบงานเดียว โดยเลขที่ใบยืมเป็นเลขใบงานหลัก</p>
</section>
<?php require_once __DIR__ . '/templates/footer.php';
