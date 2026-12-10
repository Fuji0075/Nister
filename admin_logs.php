<?php

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/lib/helpers.php';
require_once __DIR__ . '/lib/auth.php';
require_once __DIR__ . '/lib/db.php';
require_once __DIR__ . '/lib/audit.php';

require_admin();

$pdo = db();
ensure_admin_logs_table($pdo);

$dateFrom = (string) ($_GET['date_from'] ?? date('Y-m-01'));
$dateTo = (string) ($_GET['date_to'] ?? date('Y-m-d'));
$actionFilter = trim((string) ($_GET['action'] ?? ''));
$adminFilter = (int) ($_GET['admin_user_id'] ?? 0);

$where = ['1 = 1'];
$params = [];

if ($dateFrom !== '') {
    $where[] = 'al.created_at >= :date_from';
    $params['date_from'] = $dateFrom . ' 00:00:00';
}

if ($dateTo !== '') {
    $where[] = 'al.created_at <= :date_to';
    $params['date_to'] = $dateTo . ' 23:59:59';
}

if ($actionFilter !== '') {
    $where[] = 'al.action = :action';
    $params['action'] = $actionFilter;
}

if ($adminFilter > 0) {
    $where[] = 'al.admin_user_id = :admin_user_id';
    $params['admin_user_id'] = $adminFilter;
}

$actions = $pdo->query('SELECT DISTINCT action FROM admin_logs ORDER BY action ASC')->fetchAll();
$admins = $pdo->query('SELECT id, username, full_name FROM users WHERE role = "admin" AND is_active = 1 ORDER BY full_name ASC')->fetchAll();

$sql = '
    SELECT
        al.id,
        al.admin_user_id,
        al.action,
        al.target_type,
        al.target_id,
        al.details,
        al.ip_address,
        al.user_agent,
        al.created_at,
        u.username,
        u.full_name
    FROM admin_logs al
    LEFT JOIN users u ON u.id = al.admin_user_id
    WHERE ' . implode(' AND ', $where) . '
    ORDER BY al.created_at DESC, al.id DESC
    LIMIT 1000
';
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$logs = $stmt->fetchAll();

$pageTitle = 'บันทึกผู้ดูแล';
require_once __DIR__ . '/templates/header.php';
?>
<section class="panel">
    <div class="panel-head wrap">
        <h1>บันทึกผู้ดูแล</h1>
        <span class="hint">แสดงล่าสุด 1000 รายการ</span>
    </div>

    <form method="get" class="filter-grid">
        <label>จากวันที่
            <input type="date" name="date_from" value="<?= h($dateFrom) ?>">
        </label>

        <label>ถึงวันที่
            <input type="date" name="date_to" value="<?= h($dateTo) ?>">
        </label>

        <label>การกระทำ
            <select name="action">
                <option value="">ทั้งหมด</option>
                <?php foreach ($actions as $row): ?>
                    <?php $value = (string) $row['action']; ?>
                    <option value="<?= h($value) ?>" <?= $actionFilter === $value ? 'selected' : '' ?>>
                        <?= h($value) ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </label>

        <label>ผู้ดูแล
            <select name="admin_user_id">
                <option value="0">ทั้งหมด</option>
                <?php foreach ($admins as $admin): ?>
                    <option value="<?= (int) $admin['id'] ?>" <?= $adminFilter === (int) $admin['id'] ? 'selected' : '' ?>>
                        <?= h($admin['full_name']) ?> (<?= h($admin['username']) ?>)
                    </option>
                <?php endforeach; ?>
            </select>
        </label>

        <div class="row gap-sm align-end">
            <button class="btn btn-small" type="submit">กรอง</button>
            <a class="btn btn-ghost btn-small" href="admin_logs.php">ล้างค่า</a>
        </div>
    </form>

    <div class="table-wrap">
        <table>
            <thead>
                <tr>
                    <th>วันที่</th>
                    <th>ผู้ดูแล</th>
                    <th>การกระทำ</th>
                    <th>เป้าหมาย</th>
                    <th>รายละเอียด</th>
                    <th>ไอพี</th>
                    <th>ข้อมูลเบราว์เซอร์</th>
                </tr>
            </thead>
            <tbody>
                <?php if (!$logs): ?>
                    <tr><td colspan="7" class="text-center">ไม่พบบันทึก</td></tr>
                <?php else: ?>
                    <?php foreach ($logs as $log): ?>
                        <tr>
                            <td><?= h(date('d/m/Y H:i:s', strtotime($log['created_at']))) ?></td>
                            <td><?= h((string) ($log['full_name'] ?: $log['username'] ?: 'ไม่ทราบชื่อ')) ?></td>
                            <td><code><?= h($log['action']) ?></code></td>
                            <td>
                                <?= h((string) ($log['target_type'] ?? '-')) ?>
                                <?php if (!empty($log['target_id'])): ?>
                                    #<?= (int) $log['target_id'] ?>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?php
                                $details = (string) ($log['details'] ?? '');
                                if ($details !== '') {
                                    $decoded = json_decode($details, true);
                                    echo '<pre class="log-details">' . h($decoded ? json_encode($decoded, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : $details) . '</pre>';
                                } else {
                                    echo '-';
                                }
                                ?>
                            </td>
                            <td><?= h((string) $log['ip_address']) ?></td>
                            <td><div class="small-muted ua-wrap"><?= h((string) $log['user_agent']) ?></div></td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</section>
<?php require_once __DIR__ . '/templates/footer.php';
