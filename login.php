<?php

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/lib/helpers.php';
require_once __DIR__ . '/lib/db.php';
require_once __DIR__ . '/lib/auth.php';
require_once __DIR__ . '/lib/audit.php';

ensure_installed_or_redirect();

if (is_logged_in()) {
    redirect(dashboard_path_for_role((string) (current_user()['role'] ?? null)));
}

$error = null;

if (request_method_is_post()) {
    verify_csrf_or_die();

    $username = trim((string) ($_POST['username'] ?? ''));
    $password = (string) ($_POST['password'] ?? '');

    if ($username === '' || $password === '') {
        $error = 'กรุณากรอกชื่อผู้ใช้และรหัสผ่าน';
    } elseif (attempt_login($username, $password)) {
        $user = current_user();
        log_admin_action('auth.login', 'session', null, [
            'username' => $username,
            'role' => (string) ($user['role'] ?? ''),
        ]);
        set_flash('success', 'เข้าสู่ระบบสำเร็จ');
        redirect(dashboard_path_for_role((string) ($user['role'] ?? null)));
    } else {
        $error = 'ชื่อผู้ใช้หรือรหัสผ่านไม่ถูกต้อง';
    }
}

$pageTitle = 'เข้าสู่ระบบ';
require_once __DIR__ . '/templates/header.php';
?>
<section class="panel narrow">
    <h1>เข้าสู่ระบบ</h1>
    <p>กรอกชื่อผู้ใช้และรหัสผ่านเพื่อเข้าใช้งานระบบ</p>

    <?php if ($error): ?>
        <div class="alert alert-error"><?= h($error) ?></div>
    <?php endif; ?>

    <form method="post" class="stack">
        <?= csrf_field() ?>

        <label>ชื่อผู้ใช้
            <input type="text" name="username" required autofocus value="<?= h($_POST['username'] ?? '') ?>">
        </label>

        <label>รหัสผ่าน
            <input type="password" name="password" required>
        </label>

        <button type="submit" class="btn">เข้าสู่ระบบ</button>
    </form>

    <div class="row gap-sm mt-sm">
        <span class="small-muted">ยังไม่มีบัญชี?</span>
        <a class="btn btn-ghost btn-small" href="register.php">สมัครสมาชิก</a>
    </div>


</section>
<?php require_once __DIR__ . '/templates/footer.php';
    