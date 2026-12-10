<?php


require_once __DIR__ . '/config.php';
require_once __DIR__ . '/lib/helpers.php';
require_once __DIR__ . '/lib/auth.php';
require_once __DIR__ . '/lib/db.php';
require_once __DIR__ . '/lib/audit.php';

if (is_logged_in()) {
    log_admin_action('auth.logout', 'session');
    logout_user();
}

set_flash('success', 'ออกจากระบบแล้ว');
redirect('login.php');
