<?php


require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/db.php';

function current_user(): ?array
{
    static $refreshedUserIds = [];

    $user = $_SESSION['user'] ?? null;
    if (!is_array($user)) {
        return null;
    }

    $userId = (int) ($user['id'] ?? 0);
    if ($userId > 0 && !isset($refreshedUserIds[$userId])) {
        $stmt = db()->prepare('SELECT profile_image FROM users WHERE id = :id LIMIT 1');
        $stmt->execute(['id' => $userId]);
        $profileImage = $stmt->fetchColumn();
        if ($profileImage !== false) {
            $_SESSION['user']['profile_image'] = $profileImage;
            $user['profile_image'] = $profileImage;
        }
        $refreshedUserIds[$userId] = true;
    }

    return $user;
}

function is_logged_in(): bool
{
    return current_user() !== null;
}

function dashboard_path_for_role(?string $role): string
{
    $normalized = strtolower(trim((string) $role));
    if ($normalized === 'admin') {
        return 'index.php';
    }
    if ($normalized === 'staff') {
        return 'warehouse.php';
    }
    return 'index2.php';
}

function is_admin_user(?array $user = null): bool
{
    $user = $user ?? current_user();
    return is_array($user) && strtolower((string) ($user['role'] ?? '')) === 'admin';
}

function is_internal_user(?array $user = null): bool
{
    $user = $user ?? current_user();
    $role = strtolower((string) ($user['role'] ?? ''));
    return in_array($role, ['admin', 'staff'], true);
}

function is_customer_user(?array $user = null): bool
{
    $user = $user ?? current_user();
    $role = strtolower((string) ($user['role'] ?? ''));
    return $role === 'customer';
}

function require_login(): void
{
    ensure_installed_or_redirect();

    if (!is_logged_in()) {
        set_flash('error', 'กรุณาเข้าสู่ระบบก่อน');
        redirect('login.php');
    }
}

function require_admin(): void
{
    require_login();
    if (!is_admin_user()) {
        set_flash('error', 'เฉพาะผู้ดูแลระบบเท่านั้นที่เข้าหน้านี้ได้');
        redirect(dashboard_path_for_role((string) (current_user()['role'] ?? null)));
    }
}

function require_internal_user(): void
{
    require_login();
    if (!is_internal_user()) {
        set_flash('error', 'บัญชีลูกค้าไม่สามารถเข้าหน้าหลังบ้านได้');
        redirect(dashboard_path_for_role((string) (current_user()['role'] ?? null)));
    }
}

function require_customer_user(): void
{
    require_login();
    if (!is_customer_user()) {
        redirect(dashboard_path_for_role((string) (current_user()['role'] ?? null)));
    }
}

function attempt_login(string $username, string $password): bool
{
    $pdo = db();
    ensure_user_profile_image_column($pdo);
    ensure_user_role_extensions($pdo);

    $stmt = $pdo->prepare('SELECT id, username, password_hash, full_name, profile_image, role, is_active FROM users WHERE username = :username LIMIT 1');
    $stmt->execute(['username' => $username]);
    $user = $stmt->fetch();

    if (!$user || (int) $user['is_active'] !== 1) {
        return false;
    }

    if (!password_verify($password, $user['password_hash'])) {
        return false;
    }

    $_SESSION['user'] = [
        'id' => (int) $user['id'],
        'username' => $user['username'],
        'full_name' => $user['full_name'],
        'profile_image' => $user['profile_image'],
        'role' => $user['role'],
    ];

    return true;
}

function logout_user(): void
{
    $_SESSION = [];

    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        $path = isset($params['path']) ? (string) $params['path'] : '/';
        $domain = isset($params['domain']) ? (string) $params['domain'] : '';
        $secure = !empty($params['secure']);
        $httpOnly = !empty($params['httponly']);
        setcookie(session_name(), '', time() - 42000, $path, $domain, $secure, $httpOnly);
    }

    session_destroy();
}
