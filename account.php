<?php

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/lib/helpers.php';
require_once __DIR__ . '/lib/auth.php';
require_once __DIR__ . '/lib/db.php';
require_once __DIR__ . '/lib/audit.php';

function profile_upload_dir(): string
{
    return __DIR__ . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'profiles';
}

function ensure_profile_upload_dir(): string
{
    $dir = profile_upload_dir();

    if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
        throw new RuntimeException('ไม่สามารถสร้างโฟลเดอร์อัปโหลดรูปโปรไฟล์ได้');
    }

    $indexFile = $dir . DIRECTORY_SEPARATOR . 'index.html';
    if (!is_file($indexFile)) {
        file_put_contents($indexFile, '');
    }

    return $dir;
}

function delete_profile_image(?string $relativePath): void
{
    if (!$relativePath) {
        return;
    }

    $normalized = str_replace('\\', '/', $relativePath);
    if (strpos($normalized, '../') !== false) {
        return;
    }
    if (strpos($normalized, 'uploads/profiles/') !== 0) {
        return;
    }

    $fullPath = __DIR__ . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $normalized);
    if (is_file($fullPath)) {
        @unlink($fullPath);
    }
}

function store_profile_image(array $file): string
{
    $allowedMime = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
        'image/gif' => 'gif',
    ];
    $maxBytes = 2 * 1024 * 1024;

    if (is_array($file['error'] ?? null)) {
        throw new RuntimeException('ข้อมูลไฟล์รูปโปรไฟล์ไม่ถูกต้อง');
    }

    $error = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($error !== UPLOAD_ERR_OK) {
        throw new RuntimeException('อัปโหลดรูปโปรไฟล์ไม่สำเร็จ');
    }

    $size = (int) ($file['size'] ?? 0);
    if ($size <= 0 || $size > $maxBytes) {
        throw new RuntimeException('รูปโปรไฟล์ต้องมีขนาดไม่เกิน 2 MB');
    }

    $tmpName = (string) ($file['tmp_name'] ?? '');
    if ($tmpName === '' || !is_uploaded_file($tmpName)) {
        throw new RuntimeException('แหล่งที่มาของไฟล์รูปโปรไฟล์ไม่ถูกต้อง');
    }

    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime = (string) $finfo->file($tmpName);
    if (!isset($allowedMime[$mime])) {
        throw new RuntimeException('ชนิดไฟล์รูปโปรไฟล์ไม่ถูกต้อง รองรับเฉพาะ JPG, PNG, WEBP หรือ GIF');
    }

    $uploadDir = ensure_profile_upload_dir();
    $fileName = 'profile_' . date('Ymd_His') . '_' . bin2hex(random_bytes(6)) . '.' . $allowedMime[$mime];
    $targetPath = $uploadDir . DIRECTORY_SEPARATOR . $fileName;

    if (!move_uploaded_file($tmpName, $targetPath)) {
        throw new RuntimeException('ไม่สามารถบันทึกรูปโปรไฟล์ได้');
    }

    return 'uploads/profiles/' . $fileName;
}

function sanitize_return_to(string $value): string
{
    $value = trim($value);
    if ($value === '') {
        return '';
    }

    if (strpos($value, "\n") !== false || strpos($value, "\r") !== false) {
        return '';
    }

    if (preg_match('/^https?:\\/\\//i', $value)) {
        return '';
    }

    if (strpos($value, '//') === 0) {
        return '';
    }

    if ($value[0] === '/') {
        return $value;
    }

    if (preg_match('/^[A-Za-z0-9._\\/-]+(?:\\?.*)?$/', $value)) {
        return $value;
    }

    return '';
}

require_login();
$pdo = db();
ensure_user_profile_image_column($pdo);
ensure_user_role_extensions($pdo);

$sessionUser = current_user();
$userId = (int) ($sessionUser['id'] ?? 0);
if ($userId <= 0) {
    logout_user();
    set_flash('error', 'ไม่พบข้อมูลบัญชีผู้ใช้');
    redirect('login.php');
}

$defaultRedirect = dashboard_path_for_role((string) ($sessionUser['role'] ?? null));
$returnTo = sanitize_return_to((string) ($_POST['return_to'] ?? ''));
$redirectTarget = $returnTo !== '' ? $returnTo : $defaultRedirect;

$userStmt = $pdo->prepare('
    SELECT id, username, password_hash, full_name, profile_image, role, is_active
    FROM users
    WHERE id = :id
    LIMIT 1
');
$userStmt->execute(['id' => $userId]);
$account = $userStmt->fetch();

if (!$account || (int) ($account['is_active'] ?? 0) !== 1) {
    logout_user();
    set_flash('error', 'บัญชีผู้ใช้ไม่สามารถใช้งานได้');
    redirect('login.php');
}

if (!request_method_is_post()) {
    redirect($defaultRedirect);
}

verify_csrf_or_die();
$action = (string) ($_POST['action'] ?? '');

try {
    if ($action === 'profile') {
        $username = trim((string) ($_POST['username'] ?? ''));
        $fullName = trim((string) ($_POST['full_name'] ?? ''));
        $fullNameLength = function_exists('mb_strlen') ? mb_strlen($fullName, 'UTF-8') : strlen($fullName);
        $removeProfileImage = isset($_POST['remove_profile_image']) && $_POST['remove_profile_image'] === '1';

        $oldImagePath = (string) ($account['profile_image'] ?? '');
        $uploadedImagePath = null;
        $profileImageForSave = $oldImagePath !== '' ? $oldImagePath : null;

        if ($username === '' || $fullName === '') {
            throw new RuntimeException('กรุณากรอกชื่อผู้ใช้และชื่อที่แสดง');
        }
        if (!preg_match('/^[A-Za-z0-9._-]{3,50}$/', $username)) {
            throw new RuntimeException('ชื่อผู้ใช้ต้องมี 3-50 ตัวอักษร และใช้ได้เฉพาะ a-z, A-Z, 0-9, จุด, ขีดล่าง, ขีดกลาง');
        }
        if ($fullNameLength > 100) {
            throw new RuntimeException('ชื่อที่แสดงต้องไม่เกิน 100 ตัวอักษร');
        }

        $dupStmt = $pdo->prepare('SELECT id FROM users WHERE username = :username AND id <> :id LIMIT 1');
        $dupStmt->execute([
            'username' => $username,
            'id' => $userId,
        ]);
        if ($dupStmt->fetch()) {
            throw new RuntimeException('ชื่อผู้ใช้นี้ถูกใช้งานแล้ว');
        }

        if ($removeProfileImage) {
            $profileImageForSave = null;
        }

        if (isset($_FILES['profile_image']) && (int) ($_FILES['profile_image']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            $uploadedImagePath = store_profile_image($_FILES['profile_image']);
            $profileImageForSave = $uploadedImagePath;
        }

        $updateStmt = $pdo->prepare('
            UPDATE users
            SET username = :username,
                full_name = :full_name,
                profile_image = :profile_image
            WHERE id = :id
        ');
        $updateStmt->execute([
            'id' => $userId,
            'username' => $username,
            'full_name' => $fullName,
            'profile_image' => $profileImageForSave,
        ]);

        if ($oldImagePath !== '' && $oldImagePath !== $profileImageForSave) {
            delete_profile_image($oldImagePath);
        }

        $_SESSION['user']['username'] = $username;
        $_SESSION['user']['full_name'] = $fullName;
        $_SESSION['user']['profile_image'] = $profileImageForSave;

        log_admin_action('user.account.profile_update', 'user', $userId, [
            'username' => $username,
            'full_name' => $fullName,
            'has_profile_image' => $profileImageForSave !== null,
        ]);

        set_flash('success', 'บันทึกข้อมูลบัญชีเรียบร้อย');
    } elseif ($action === 'password') {
        $currentPassword = (string) ($_POST['current_password'] ?? '');
        $newPassword = (string) ($_POST['new_password'] ?? '');
        $confirmPassword = (string) ($_POST['confirm_password'] ?? '');

        if ($currentPassword === '' || $newPassword === '' || $confirmPassword === '') {
            throw new RuntimeException('กรุณากรอกข้อมูลรหัสผ่านให้ครบ');
        }
        if (!password_verify($currentPassword, (string) $account['password_hash'])) {
            throw new RuntimeException('รหัสผ่านปัจจุบันไม่ถูกต้อง');
        }
        if (strlen($newPassword) < 8) {
            throw new RuntimeException('รหัสผ่านใหม่ต้องมีอย่างน้อย 8 ตัวอักษร');
        }
        if ($newPassword !== $confirmPassword) {
            throw new RuntimeException('ยืนยันรหัสผ่านใหม่ไม่ตรงกัน');
        }
        if (password_verify($newPassword, (string) $account['password_hash'])) {
            throw new RuntimeException('รหัสผ่านใหม่ต้องไม่ซ้ำกับรหัสผ่านเดิม');
        }

        $passwordStmt = $pdo->prepare('UPDATE users SET password_hash = :password_hash WHERE id = :id');
        $passwordStmt->execute([
            'id' => $userId,
            'password_hash' => password_hash($newPassword, PASSWORD_DEFAULT),
        ]);

        log_admin_action('user.account.password_change', 'user', $userId);
        set_flash('success', 'เปลี่ยนรหัสผ่านเรียบร้อย');
    } else {
        throw new RuntimeException('คำขอไม่ถูกต้อง');
    }
} catch (Throwable $e) {
    if ($action === 'profile' && isset($uploadedImagePath) && $uploadedImagePath !== null) {
        delete_profile_image($uploadedImagePath);
    }

    if ($e instanceof PDOException && ($e->errorInfo[0] ?? '') === '23000') {
        set_flash('error', 'ชื่อผู้ใช้นี้ถูกใช้งานแล้ว');
    } else {
        set_flash('error', $e->getMessage());
    }
}

redirect($redirectTarget);
