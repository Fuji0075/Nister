<?php

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/lib/helpers.php';
require_once __DIR__ . '/lib/db.php';
require_once __DIR__ . '/lib/auth.php';

ensure_installed_or_redirect();

if (is_logged_in()) {
    redirect(dashboard_path_for_role((string) (current_user()['role'] ?? null)));
}

$error = null;
$form = [
    'username' => '',
    'full_name' => '',
];

if (request_method_is_post()) {
    verify_csrf_or_die();

    $username = trim((string) ($_POST['username'] ?? ''));
    $fullName = trim((string) ($_POST['full_name'] ?? ''));
    $password = (string) ($_POST['password'] ?? '');
    $confirmPassword = (string) ($_POST['confirm_password'] ?? '');

    $form['username'] = $username;
    $form['full_name'] = $fullName;

    $fullNameLength = function_exists('mb_strlen') ? mb_strlen($fullName, 'UTF-8') : strlen($fullName);

    try {
        if ($username === '' || $fullName === '' || $password === '' || $confirmPassword === '') {
            throw new RuntimeException('กรุณากรอกข้อมูลให้ครบทุกช่อง');
        }

        if (!preg_match('/^[A-Za-z0-9._-]{3,50}$/', $username)) {
            throw new RuntimeException('ชื่อผู้ใช้ต้องมี 3-50 ตัวอักษร และใช้ได้เฉพาะ a-z, A-Z, 0-9, จุด, ขีดล่าง, ขีดกลาง');
        }

        if ($fullNameLength > 100) {
            throw new RuntimeException('ชื่อที่แสดงต้องไม่เกิน 100 ตัวอักษร');
        }

        if (strlen($password) < 8) {
            throw new RuntimeException('รหัสผ่านต้องมีอย่างน้อย 8 ตัวอักษร');
        }

        if ($password !== $confirmPassword) {
            throw new RuntimeException('ยืนยันรหัสผ่านไม่ตรงกัน');
        }

        $pdo = db();
        ensure_user_role_extensions($pdo);
        $checkStmt = $pdo->prepare('SELECT id FROM users WHERE username = :username LIMIT 1');
        $checkStmt->execute(['username' => $username]);
        if ($checkStmt->fetch()) {
            throw new RuntimeException('ชื่อผู้ใช้นี้ถูกใช้งานแล้ว');
        }

        $insertStmt = $pdo->prepare('
            INSERT INTO users (username, password_hash, full_name, role, is_active)
            VALUES (:username, :password_hash, :full_name, :role, 1)
        ');
        $insertStmt->execute([
            'username' => $username,
            'password_hash' => password_hash($password, PASSWORD_DEFAULT),
            'full_name' => $fullName,
            'role' => 'customer',
        ]);

        set_flash('success', 'สมัครสมาชิกสำเร็จ กรุณาเข้าสู่ระบบแบบลูกค้า');
        redirect('login.php');
    } catch (Throwable $e) {
        if ($e instanceof PDOException && ($e->errorInfo[0] ?? '') === '23000') {
            $error = 'ชื่อผู้ใช้นี้ถูกใช้งานแล้ว';
        } else {
            $error = $e->getMessage();
        }
    }
}

$pageTitle = 'สมัครสมาชิก';
require_once __DIR__ . '/templates/header.php';
?>
<section class="panel narrow">
    <h1>สมัครสมาชิกลูกค้า</h1>
    <p>สร้างบัญชีลูกค้าเพื่อใช้งานพอร์ทัลลูกค้า</p>

    <?php if ($error): ?>
        <div class="alert alert-error"><?= h($error) ?></div>
    <?php endif; ?>

    <form method="post" class="stack">
        <?= csrf_field() ?>

        <label>ชื่อผู้ใช้
            <input type="text" name="username" required maxlength="50" value="<?= h($form['username']) ?>" placeholder="เช่น staff01">
        </label>

        <label>ชื่อที่แสดง
            <input type="text" name="full_name" required maxlength="100" value="<?= h($form['full_name']) ?>" placeholder="ชื่อ-นามสกุล">
        </label>

        <label>รหัสผ่าน
            <input type="password" name="password" required minlength="8">
        </label>

        <label>ยืนยันรหัสผ่าน
            <input type="password" name="confirm_password" required minlength="8">
        </label>

        <button type="submit" class="btn">สมัครสมาชิก</button>
    </form>

    <div class="hint">ชื่อผู้ใช้รองรับเฉพาะ a-z, A-Z, 0-9, จุด, ขีดล่าง, ขีดกลาง</div>
    <div class="row gap-sm mt-sm">
        <span class="small-muted">มีบัญชีแล้ว?</span>
        <a class="btn btn-ghost btn-small" href="login.php">ไปหน้าเข้าสู่ระบบ</a>
    </div>
</section>
<?php require_once __DIR__ . '/templates/footer.php';
