<?php
require_once __DIR__ . '/../lib/returns.php';

$pageTitle = $pageTitle ?? APP_NAME;
$user = function_exists('current_user') ? current_user() : null;
$flash = function_exists('get_flash') ? get_flash() : null;
$currentFile = basename($_SERVER['PHP_SELF'] ?? '');
$useAppShell = $user !== null;
$profileModalReturnTo = (string) ($_SERVER['REQUEST_URI'] ?? '');
$profileModalParsed = parse_url($profileModalReturnTo);
$profileModalPath = (string) ($profileModalParsed['path'] ?? '');
$profileModalQuery = [];
if (!empty($profileModalParsed['query'])) {
    parse_str((string) $profileModalParsed['query'], $profileModalQuery);
    unset($profileModalQuery['modal']);
}
$profileModalReturnTo = $profileModalPath;
if ($profileModalQuery) {
    $profileModalReturnTo .= '?' . http_build_query($profileModalQuery);
}
$autoOpenProfileModal = ((string) ($_GET['modal'] ?? '')) === 'profile';

$displayUserName = '';
$displayUserInitial = '?';
$displayUserProfileImage = '';
if ($user) {
    $displayUserName = (string) ($user['full_name'] ?: $user['username']);
    $displayUserProfileImage = trim((string) ($user['profile_image'] ?? ''));
    if ($displayUserName !== '') {
        if (function_exists('mb_substr') && function_exists('mb_strtoupper')) {
            $displayUserInitial = mb_strtoupper(mb_substr($displayUserName, 0, 1, 'UTF-8'), 'UTF-8');
        } else {
            $displayUserInitial = strtoupper(substr($displayUserName, 0, 1));
        }
    }
}

$userRole = strtolower((string) ($user['role'] ?? ''));
$isAdminUser = function_exists('is_admin_user') ? is_admin_user($user) : ($userRole === 'admin');
$isInternalUser = function_exists('is_internal_user') ? is_internal_user($user) : in_array($userRole, ['admin', 'staff'], true);
$homePath = $useAppShell && function_exists('dashboard_path_for_role')
    ? dashboard_path_for_role((string) ($user['role'] ?? null))
    : 'index.php';

$navItems = [];
if ($isAdminUser) {
    $navItems = [
        'index.php' => 'แดชบอร์ดผู้ดูแล',
        'warehouse.php' => 'คลังสินค้า',
        'products.php' => 'สินค้า',
        'barcode_print.php' => 'พิมพ์บาร์โค้ด',
        'categories.php' => 'หมวดหมู่',
        'stock_movements.php' => 'รับเข้า/เบิกออก',
        'stock_batch.php' => 'รับเข้า/เบิกออกแบบชุด',
        'loans.php' => 'ยืมอุปกรณ์',
        'returns.php' => 'คืนอุปกรณ์',
        'loan_history.php' => 'ประวัติยืม/คืน',
        'repairs.php' => 'อุปกรณ์ส่งซ่อม',
        'reports.php' => 'รายงาน',
        'low_stock_settings.php' => 'ตั้งค่าจุดสั่งซื้อ',
        'alerts.php' => 'การแจ้งเตือน',
        'admin_logs.php' => 'บันทึกผู้ดูแล',
    ];
} elseif ($isInternalUser) {
    $navItems = [
        'warehouse.php' => 'คลังสินค้า',
        'products.php' => 'สินค้า',
        'barcode_print.php' => 'พิมพ์บาร์โค้ด',
        'categories.php' => 'หมวดหมู่',
        'stock_movements.php' => 'รับเข้า/เบิกออก',
        'stock_batch.php' => 'รับเข้า/เบิกออกแบบชุด',
        'loans.php' => 'ยืมอุปกรณ์',
        'returns.php' => 'คืนอุปกรณ์',
        'loan_history.php' => 'ประวัติยืม/คืน',
        'repairs.php' => 'อุปกรณ์ส่งซ่อม',
        'reports.php' => 'รายงาน',
        'low_stock_settings.php' => 'ตั้งค่าจุดสั่งซื้อ',
    ];
} elseif ($useAppShell) {
    $navItems = [
        'index2.php' => 'หน้าหลักลูกค้า',
        'customer_products.php' => 'รายการสินค้า',
    ];
}

$adminNotificationItems = [];
$adminNotificationCount = 0;
$pendingReturnCount = 0;
$pendingLoanSlipCount = 0;

if ($isInternalUser && function_exists('db')) {
    try {
        $pdo = db();
        if (function_exists('ensure_stock_movement_extensions')) {
            ensure_stock_movement_extensions($pdo);
        }
        if (function_exists('ensure_loan_slip_table')) {
            ensure_loan_slip_table($pdo);
        }
        $pendingLoanSlipCount = (int) $pdo->query("
            SELECT COUNT(*) FROM loan_slips WHERE status = 'pending_signature'
        ")->fetchColumn();
        if ($pendingLoanSlipCount > 0) {
            $adminNotificationItems[] = [
                'type' => 'warning',
                'title' => $pendingLoanSlipCount . ' ใบยืมรอตรวจลายเซ็น/ยืนยันจ่ายของ',
                'desc' => 'เปิดรายการยืม/คืนเพื่อตรวจใบกระดาษ',
                'link' => 'returns.php',
            ];
        }
        $pendingReturnCountStmt = $pdo->query("
            SELECT COUNT(*)
            FROM stock_movements sm
            LEFT JOIN loan_slips ls ON ls.id = sm.loan_slip_id
            WHERE sm.movement_type = 'OUT'
              AND sm.is_returnable = 1
              AND sm.qty > sm.returned_qty
              AND sm.return_due_date <= DATE_ADD(CURDATE(), INTERVAL 1 DAY)
              AND (sm.loan_slip_id IS NULL OR ls.status = 'active')
        ");
        $pendingReturnCount = (int) $pendingReturnCountStmt->fetchColumn();
        if ($pendingReturnCount > 0) {
            $adminNotificationItems[] = [
                'type' => 'warning',
                'title' => $pendingReturnCount . ' รายการใกล้ถึงกำหนดคืน/เกินกำหนด',
                'desc' => 'ตรวจสอบชื่อผู้เบิกและอุปกรณ์ที่ค้างคืน',
                'link' => 'returns.php',
            ];
        }

        if ($isAdminUser) {
        if (function_exists('ensure_alert_tables')) {
            ensure_alert_tables($pdo);
        }

        $lowStockCountSql = "
            SELECT COUNT(*)
            FROM (
                SELECT p.id
                FROM products p
                LEFT JOIN stock_movements sm ON sm.product_id = p.id
                WHERE p.is_active = 1
                GROUP BY p.id, p.reorder_level
                HAVING COALESCE(SUM(CASE WHEN sm.movement_type = 'IN' THEN sm.qty ELSE -sm.qty END), 0) <= p.reorder_level
            ) AS t
        ";
        $lowStockCount = (int) $pdo->query($lowStockCountSql)->fetchColumn();
        if ($lowStockCount > 0) {
            $adminNotificationItems[] = [
                'type' => 'danger',
                'title' => $lowStockCount . ' รายการสต็อกต่ำ',
                'desc' => 'ควรสั่งซื้อเพิ่มทันที',
                'link' => 'reports.php',
            ];
        }

        $expiringCountSql = "
            SELECT COUNT(*)
            FROM (
                SELECT sm.product_id, sm.lot_no, sm.expiry_date
                FROM stock_movements sm
                INNER JOIN products p ON p.id = sm.product_id
                WHERE p.is_active = 1
                  AND sm.lot_no IS NOT NULL
                  AND sm.lot_no <> ''
                  AND sm.expiry_date IS NOT NULL
                  AND sm.expiry_date >= CURDATE()
                  AND sm.expiry_date <= DATE_ADD(CURDATE(), INTERVAL 30 DAY)
                GROUP BY sm.product_id, sm.lot_no, sm.expiry_date
                HAVING COALESCE(SUM(CASE WHEN sm.movement_type = 'IN' THEN sm.qty ELSE -sm.qty END), 0) > 0
            ) AS t
        ";
        $expiringCount = (int) $pdo->query($expiringCountSql)->fetchColumn();
        if ($expiringCount > 0) {
            $adminNotificationItems[] = [
                'type' => 'warning',
                'title' => $expiringCount . ' ล็อตจะหมดอายุใน 30 วัน',
                'desc' => 'ตรวจสอบรายงานวันหมดอายุ',
                'link' => 'reports.php?expiry_days=30',
            ];
        }

        $alertEnabled = true;
        $hasAlertTable = (bool) $pdo->query("SHOW TABLES LIKE 'alert_settings'")->fetch();
        if ($hasAlertTable) {
            $settingsRow = $pdo->query('SELECT is_enabled FROM alert_settings WHERE id = 1 LIMIT 1')->fetch();
            $alertEnabled = $settingsRow ? ((int) $settingsRow['is_enabled'] === 1) : false;
        }
        if (!$alertEnabled) {
            $adminNotificationItems[] = [
                'type' => 'info',
                'title' => 'ปิดการแจ้งเตือนสต็อกต่ำอยู่',
                'desc' => 'เปิดได้ที่หน้าตั้งค่าการแจ้งเตือน',
                'link' => 'alerts.php',
            ];
        }

        $totalCounter = $pendingLoanSlipCount + $pendingReturnCount + $lowStockCount + $expiringCount + ($alertEnabled ? 0 : 1);
        $adminNotificationCount = min(99, max(0, $totalCounter));
        } else {
            $adminNotificationCount = min(99, $pendingLoanSlipCount + $pendingReturnCount);
        }
    } catch (Throwable $e) {
        $adminNotificationItems = [];
        $adminNotificationCount = 0;
        $pendingReturnCount = 0;
    }
}
?>
<!doctype html>
<html lang="th">
<head>
    <meta charset="utf-8">
    <meta http-equiv="Content-Type" content="text/html; charset=utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= h($pageTitle) ?> | <?= h(APP_NAME) ?></title>
    <script>
        if (localStorage.getItem('index2-theme') === 'dark') {
            document.documentElement.dataset.theme = 'dark';
        }
    </script>
    <link rel="stylesheet" href="assets/style.css">
</head>
<body class="<?= $useAppShell ? 'app-shell-body' : '' ?>">
<?php if ($useAppShell): ?>
<div class="app-shell" id="appShell">
    <aside class="side-nav" id="sideNav" aria-label="เมนูหลัก">
        <div class="side-brand-wrap">
            <a class="side-brand" href="<?= h($homePath) ?>"><?= h(APP_NAME) ?></a>
        </div>

        <nav class="side-nav-links">
            <?php foreach ($navItems as $path => $label): ?>
                <a class="side-link <?= $currentFile === $path ? 'active' : '' ?>" href="<?= h($path) ?>"><?= h($label) ?></a>
            <?php endforeach; ?>
        </nav>

        <div class="side-nav-footer">
            <button type="button" class="user-chip user-chip-side user-chip-with-avatar side-profile-btn" data-open-profile-modal="1">
                <?php if ($displayUserProfileImage !== ''): ?>
                    <img class="user-avatar" src="<?= h($displayUserProfileImage) ?>" alt="<?= h($displayUserName) ?>">
                <?php else: ?>
                    <span class="user-avatar user-avatar-fallback"><?= h($displayUserInitial) ?></span>
                <?php endif; ?>
                <span><?= h($displayUserName) ?></span>
            </button>
            <a class="btn btn-signout" href="logout.php">ออกจากระบบ</a>
        </div>
    </aside>

    <div class="side-overlay" id="sideOverlay"></div>

    <div class="app-main">
        <header class="app-topbar">
            <div class="app-topbar-left">
                <button class="icon-btn side-toggle" id="sideToggle" type="button" aria-label="เปิดหรือปิดเมนูหลัก" aria-controls="sideNav" aria-expanded="true">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 6h16M4 12h16M4 18h16"/></svg>
                </button>
                <div>
                    <div class="app-page-title"><?= h($pageTitle) ?></div>
                    <small class="small-muted"><?= h(APP_NAME) ?></small>
                </div>
            </div>

            <div class="app-topbar-right">
                <button class="theme-toggle" id="themeToggle" type="button" aria-label="เปลี่ยนเป็นธีมมืด">
                    <span class="theme-toggle-icon" id="themeToggleIcon" aria-hidden="true">☾</span>
                    <span class="theme-toggle-label" id="themeToggleLabel">ธีมมืด</span>
                </button>
                <?php if ($isInternalUser): ?>
                    <div class="notif-wrap" id="notifWrap">
                        <button class="icon-btn notif-btn" id="notifToggle" type="button" aria-label="การแจ้งเตือนผู้ดูแล" aria-haspopup="true" aria-expanded="false">
                            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 3a5 5 0 0 0-5 5v2.8c0 .7-.2 1.3-.6 1.9L5 15h14l-1.4-2.3a3.6 3.6 0 0 1-.6-1.9V8a5 5 0 0 0-5-5zm0 18a2.6 2.6 0 0 0 2.4-1.6H9.6A2.6 2.6 0 0 0 12 21z"/></svg>
                            <?php if ($adminNotificationCount > 0): ?>
                                <span class="notif-badge"><?= (int) $adminNotificationCount ?></span>
                            <?php endif; ?>
                        </button>

                        <div class="notif-menu" id="notifMenu" role="menu" aria-label="การแจ้งเตือนผู้ดูแล">
                            <div class="notif-head">
                                <strong>การแจ้งเตือนผู้ดูแล</strong>
                                <span><?= (int) $adminNotificationCount ?></span>
                            </div>
                            <?php if (!$adminNotificationItems): ?>
                                <div class="notif-empty">ไม่มีการแจ้งเตือนสำคัญ</div>
                            <?php else: ?>
                                <?php foreach ($adminNotificationItems as $item): ?>
                                    <a class="notif-item notif-<?= h($item['type']) ?>" href="<?= h($item['link']) ?>" role="menuitem">
                                        <strong><?= h($item['title']) ?></strong>
                                        <small><?= h($item['desc']) ?></small>
                                    </a>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </div>
                    </div>
                <?php endif; ?>

                <div class="user-menu-wrap" id="userMenuWrap">
                    <button class="user-menu-btn" id="userMenuToggle" type="button" aria-haspopup="true" aria-expanded="false" aria-label="เมนูผู้ใช้">
                        <?php if ($displayUserProfileImage !== ''): ?>
                            <img class="user-avatar" src="<?= h($displayUserProfileImage) ?>" alt="<?= h($displayUserName) ?>">
                        <?php else: ?>
                            <span class="user-avatar user-avatar-fallback"><?= h($displayUserInitial) ?></span>
                        <?php endif; ?>
                        <span class="user-menu-name"><?= h($displayUserName) ?></span>
                        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg>
                    </button>

                    <div class="user-menu-dropdown" id="userMenuDropdown" role="menu" aria-label="เมนูผู้ใช้">
                        <button type="button" data-open-profile-modal="1" role="menuitem">แก้ไขโปรไฟล์</button>
                        <a class="danger" href="logout.php" role="menuitem">ออกจากระบบ</a>
                    </div>
                </div>
            </div>
        </header>

        <main class="content">
            <div class="container">
                <?php if ($flash): ?>
                    <div class="alert alert-<?= h($flash['type']) ?>"><?= h($flash['message']) ?></div>
                <?php endif; ?>

                <div class="modal-backdrop profile-modal-backdrop <?= $autoOpenProfileModal ? 'open' : '' ?>" id="profileModal" data-auto-open="<?= $autoOpenProfileModal ? '1' : '0' ?>" aria-hidden="<?= $autoOpenProfileModal ? 'false' : 'true' ?>">
                    <div class="modal-dialog profile-modal-dialog" role="dialog" aria-modal="true" aria-labelledby="profileModalTitle">
                        <div class="modal-head">
                            <h2 id="profileModalTitle">แก้ไขโปรไฟล์</h2>
                            <button type="button" class="modal-close-btn" data-close-profile-modal="1" aria-label="ปิดหน้าต่าง">
                                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 6l12 12M18 6 6 18"/></svg>
                            </button>
                        </div>

                        <form method="post" action="account.php" class="stack" enctype="multipart/form-data">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="profile">
                            <input type="hidden" name="return_to" value="<?= h($profileModalReturnTo) ?>">

                            <div class="profile-modal-current">
                                <?php if ($displayUserProfileImage !== ''): ?>
                                    <img class="profile-modal-avatar" src="<?= h($displayUserProfileImage) ?>" alt="<?= h($displayUserName) ?>">
                                <?php else: ?>
                                    <span class="profile-modal-avatar profile-modal-avatar-fallback"><?= h($displayUserInitial) ?></span>
                                <?php endif; ?>
                                <div class="profile-modal-meta">
                                    <strong>รูปโปรไฟล์ปัจจุบัน</strong>
                                    <small><?= h($displayUserName) ?></small>
                                </div>
                            </div>

                            <div class="account-form-grid">
                                <label>ชื่อผู้ใช้
                                    <input type="text" name="username" required maxlength="50" value="<?= h((string) ($user['username'] ?? '')) ?>">
                                </label>

                                <label>ชื่อที่แสดง
                                    <input type="text" name="full_name" required maxlength="100" value="<?= h((string) ($user['full_name'] ?? '')) ?>">
                                </label>
                            </div>

                            <label>รูปโปรไฟล์
                                <input type="file" name="profile_image" accept=".jpg,.jpeg,.png,.webp,.gif">
                            </label>
                            <div class="hint">ขนาดไม่เกิน 2 MB รองรับ JPG, PNG, WEBP, GIF</div>

                            <?php if ($displayUserProfileImage !== ''): ?>
                                <label class="checkbox-inline">
                                    <input type="checkbox" name="remove_profile_image" value="1">
                                    ลบรูปโปรไฟล์ปัจจุบัน
                                </label>
                            <?php endif; ?>

                            <div class="row gap-sm">
                                <button type="submit" class="btn">บันทึกข้อมูล</button>
                                <button type="button" class="btn btn-ghost" data-close-profile-modal="1">ยกเลิก</button>
                            </div>
                        </form>

                        <hr>

                        <form method="post" action="account.php" class="stack">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="password">
                            <input type="hidden" name="return_to" value="<?= h($profileModalReturnTo) ?>">

                            <label>รหัสผ่านปัจจุบัน
                                <input type="password" name="current_password" required>
                            </label>

                            <label>รหัสผ่านใหม่
                                <input type="password" name="new_password" required minlength="8">
                            </label>

                            <label>ยืนยันรหัสผ่านใหม่
                                <input type="password" name="confirm_password" required minlength="8">
                            </label>

                            <button type="submit" class="btn">เปลี่ยนรหัสผ่าน</button>
                        </form>
                    </div>
                </div>
<?php else: ?>
<header class="topbar guest-topbar">
    <div class="container topbar-inner">
        <a class="brand" href="login.php"><?= h(APP_NAME) ?></a>
    </div>
</header>
<main class="container content">
    <?php if ($flash): ?>
        <div class="alert alert-<?= h($flash['type']) ?>"><?= h($flash['message']) ?></div>
    <?php endif; ?>
<?php endif; ?>

