<?php

require_once __DIR__ . '/lib/auth.php';

$user = current_user();
$isLoggedIn = is_logged_in();
$userRole = strtolower((string) ($user['role'] ?? ''));
$portalHome = $isLoggedIn ? dashboard_path_for_role($userRole) : 'login.php';
$displayName = trim((string) ($user['full_name'] ?? $user['username'] ?? ''));
$displayUserProfileImage = trim((string) ($user['profile_image'] ?? ''));
$displayUserInitial = '?';
if ($displayName !== '') {
    if (function_exists('mb_substr') && function_exists('mb_strtoupper')) {
        $displayUserInitial = mb_strtoupper(mb_substr($displayName, 0, 1, 'UTF-8'), 'UTF-8');
    } else {
        $displayUserInitial = strtoupper(substr($displayName, 0, 1));
    }
}
$profileModalReturnTo = (string) ($_SERVER['REQUEST_URI'] ?? 'index2.php');
$profileModalParsed = parse_url($profileModalReturnTo);
$profileModalPath = (string) ($profileModalParsed['path'] ?? 'index2.php');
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

$topNavLinks = [
    ['href' => '#about', 'label' => 'เกี่ยวกับเรา'],
    ['href' => '#services', 'label' => 'การจัดการสินค้า'],
    ['href' => '#capacity', 'label' => 'หมวดหมู่สินค้า'],
    ['href' => '#contact', 'label' => 'รายการสินค้า'],
];

if ($isLoggedIn) {
    if ($userRole !== 'customer') {
        $topNavLinks[] = ['href' => $portalHome, 'label' => 'แดชบอร์ด'];
    }
} else {
    $topNavLinks[] = ['href' => 'login.php', 'label' => 'เข้าสู่ระบบ'];
}
?>
<!doctype html>
<html lang="th">
<head>
    <meta charset="utf-8">
    <meta http-equiv="Content-Type" content="text/html; charset=utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= h(APP_NAME) ?> | Company Profile</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Kanit:wght@400;500;600;700;800&family=Sarabun:wght@400;600&display=swap" rel="stylesheet">
    <script>
        if (localStorage.getItem('index2-theme') === 'dark') {
            document.documentElement.dataset.theme = 'dark';
        }
    </script>
    <style>
        :root {
            --bg: #f3f7fc;
            --surface: #ffffff;
            --ink: #14213d;
            --muted: #64748b;
            --primary: #2563eb;
            --primary-strong: #1d4ed8;
            --accent: #22d3ee;
            --line: #dbe4f0;
            --ok: #15803d;
            --radius-lg: 22px;
            --radius-md: 14px;
            --shadow: 0 18px 40px rgba(15, 35, 75, 0.12);
        }

        :root[data-theme="dark"] {
            color-scheme: dark;
            --bg: #0f172a;
            --surface: #1e293b;
            --ink: #e2e8f0;
            --muted: #a3b2c7;
            --primary: #60a5fa;
            --primary-strong: #93c5fd;
            --line: #334155;
            --shadow: 0 18px 40px rgba(0, 0, 0, 0.3);
        }

        * {
            box-sizing: border-box;
        }

        html, body {
            margin: 0;
            padding: 0;
        }

        body {
            font-family: "Sarabun", "Kanit", sans-serif;
            color: var(--ink);
            background:
                radial-gradient(1300px 500px at -10% -20%, #dbeafe 0%, transparent 60%),
                radial-gradient(1000px 480px at 100% 0%, #cffafe 0%, transparent 62%),
                var(--bg);
            line-height: 1.6;
        }

        :root[data-theme="dark"] body {
            background:
                radial-gradient(1300px 500px at -10% -20%, rgba(37, 99, 235, 0.14) 0%, transparent 60%),
                radial-gradient(1000px 480px at 100% 0%, rgba(8, 145, 178, 0.12) 0%, transparent 62%),
                var(--bg);
        }

        body.modal-open {
            overflow: hidden;
        }

        .container {
            width: min(1140px, 92vw);
            margin: 0 auto;
        }

        .topbar {
            position: sticky;
            top: 0;
            z-index: 20;
            backdrop-filter: blur(10px);
            background: color-mix(in srgb, var(--surface) 88%, transparent);
            border-bottom: 1px solid var(--line);
        }

        .topbar-inner {
            min-height: 72px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
        }

        .brand {
            display: inline-flex;
            align-items: center;
            gap: 10px;
            text-decoration: none;
            color: var(--ink);
        }

        .brand-badge {
            width: 40px;
            height: 40px;
            border-radius: 12px;
            background: linear-gradient(140deg, var(--primary), var(--accent));
            color: #fff;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            font-family: "Kanit", sans-serif;
            font-weight: 700;
            letter-spacing: 0.4px;
        }

        .brand-name {
            font-family: "Kanit", sans-serif;
            font-weight: 700;
            letter-spacing: 0.2px;
        }

        .nav {
            display: flex;
            flex-wrap: wrap;
            gap: 8px;
        }

        .nav a {
            text-decoration: none;
            color: var(--ink);
            font-weight: 600;
            padding: 8px 12px;
            border-radius: 999px;
            border: 1px solid transparent;
            transition: all 0.2s ease;
        }

        .nav a:hover {
            border-color: var(--line);
            background: var(--surface);
        }

        .topbar-right {
            display: flex;
            align-items: center;
            gap: 10px;
            margin-left: auto;
        }

        .theme-toggle {
            min-height: 40px;
            border: 1px solid var(--line);
            border-radius: 999px;
            padding: 6px 12px;
            background: var(--surface);
            color: var(--ink);
            font-weight: 700;
            cursor: pointer;
            white-space: nowrap;
        }

        .theme-toggle:hover {
            border-color: var(--primary);
        }

        .theme-toggle-icon {
            margin-right: 4px;
        }

        .back-to-top {
            position: fixed;
            right: 22px;
            bottom: 22px;
            z-index: 50;
            width: 48px;
            height: 48px;
            border: 1px solid var(--line);
            border-radius: 50%;
            background: var(--surface);
            color: var(--ink);
            box-shadow: var(--shadow);
            font-size: 1.35rem;
            font-weight: 700;
            cursor: pointer;
            opacity: 0;
            visibility: hidden;
            transform: translateY(8px);
            transition: opacity 0.2s ease, transform 0.2s ease, visibility 0.2s ease;
        }

        .back-to-top.visible {
            opacity: 1;
            visibility: visible;
            transform: none;
        }

        .user-menu-wrap {
            position: relative;
        }

        .user-menu-btn {
            border: 1px solid var(--line);
            background: var(--surface);
            border-radius: 999px;
            min-height: 40px;
            padding: 4px 10px 4px 6px;
            display: inline-flex;
            align-items: center;
            gap: 8px;
            cursor: pointer;
            color: var(--ink);
            transition: box-shadow 0.2s ease, border-color 0.2s ease;
        }

        .user-menu-btn:hover {
            border-color: #aec2de;
            box-shadow: 0 8px 18px rgba(9, 30, 66, 0.1);
        }

        .user-avatar {
            width: 28px;
            height: 28px;
            border-radius: 999px;
            object-fit: cover;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            border: 1px solid var(--line);
            background: var(--bg);
            font-weight: 700;
            font-size: 0.8rem;
        }

        .user-menu-name {
            max-width: 150px;
            overflow: hidden;
            text-overflow: ellipsis;
            white-space: nowrap;
            font-weight: 700;
            font-size: 0.86rem;
        }

        .user-menu-dropdown {
            position: absolute;
            right: 0;
            top: calc(100% + 8px);
            width: 210px;
            background: var(--surface);
            border: 1px solid var(--line);
            border-radius: 12px;
            box-shadow: 0 20px 36px rgba(9, 30, 66, 0.16);
            overflow: hidden;
            display: none;
            z-index: 40;
        }

        .user-menu-dropdown.open {
            display: block;
        }

        .user-menu-dropdown button,
        .user-menu-dropdown a {
            width: 100%;
            text-align: left;
            border: 0;
            background: transparent;
            color: var(--ink);
            padding: 10px 12px;
            display: block;
            cursor: pointer;
            text-decoration: none;
            border-bottom: 1px solid var(--line);
            font-weight: 600;
        }

        .user-menu-dropdown button:hover,
        .user-menu-dropdown a:hover {
            background: var(--bg);
        }

        .user-menu-dropdown a:last-child {
            border-bottom: 0;
            color: #b91c1c;
        }

        .hero {
            padding: 78px 0 40px;
        }

        .hero-box {
            position: relative;
            border-radius: 28px;
            overflow: hidden;
            background:
                radial-gradient(600px 320px at 100% 0%, rgba(34, 211, 238, 0.24), transparent 70%),
                linear-gradient(130deg, #0b1226 0%, #12336c 58%, #1d4ed8 100%);
            color: #fff;
            box-shadow: var(--shadow);
            padding: 56px clamp(20px, 4vw, 56px);
        }

        .hero-box::before {
            content: "";
            position: absolute;
            width: 360px;
            height: 360px;
            border-radius: 40%;
            background: rgba(34, 211, 238, 0.18);
            right: -90px;
            top: -110px;
            transform: rotate(20deg);
        }

        .hero-grid {
            position: relative;
            z-index: 1;
            display: grid;
            grid-template-columns: 1.2fr 0.8fr;
            gap: 24px;
            align-items: center;
        }

        .tag {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            font-size: 0.86rem;
            padding: 8px 12px;
            border-radius: 999px;
            background: rgba(255, 255, 255, 0.18);
            border: 1px solid rgba(255, 255, 255, 0.28);
        }

        .hero h1 {
            margin: 14px 0 10px;
            font-family: "Kanit", sans-serif;
            font-size: clamp(1.9rem, 3.2vw, 3.2rem);
            line-height: 1.15;
            letter-spacing: 0.3px;
        }

        .hero p {
            margin: 0;
            color: rgba(255, 255, 255, 0.92);
            max-width: 720px;
        }

        .hero-actions {
            margin-top: 24px;
            display: flex;
            flex-wrap: wrap;
            gap: 10px;
        }

        .btn {
            border: 0;
            border-radius: 12px;
            padding: 10px 16px;
            font: inherit;
            font-weight: 700;
            text-decoration: none;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            cursor: pointer;
        }

        .btn-primary {
            background: var(--accent);
            color: #082f49;
            box-shadow: 0 8px 18px rgba(34, 211, 238, 0.22);
            transition: transform 0.18s ease, box-shadow 0.18s ease, filter 0.18s ease;
        }

        .btn-primary:hover {
            filter: brightness(1.05);
            transform: translateY(-1px);
            box-shadow: 0 12px 24px rgba(34, 211, 238, 0.28);
        }

        .btn-ghost {
            border: 1px solid rgba(255, 255, 255, 0.38);
            color: #fff;
            background: transparent;
        }

        .hero-stats {
            display: grid;
            gap: 10px;
        }

        .hero-stat {
            background: rgba(255, 255, 255, 0.14);
            border: 1px solid rgba(255, 255, 255, 0.22);
            border-radius: 14px;
            padding: 12px;
        }

        .hero-stat strong {
            display: block;
            font-family: "Kanit", sans-serif;
            font-size: 1.5rem;
            line-height: 1.1;
            margin-bottom: 2px;
        }

        .section {
            padding: 24px 0;
        }

        .section-head {
            margin-bottom: 14px;
        }

        .section-head h2 {
            margin: 0;
            font-family: "Kanit", sans-serif;
            font-size: clamp(1.4rem, 2.2vw, 2rem);
        }

        .section-head p {
            margin: 6px 0 0;
            color: var(--muted);
        }

        .about-grid {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 14px;
        }

        .card {
            background: var(--surface);
            border: 1px solid var(--line);
            border-radius: var(--radius-md);
            padding: 16px;
            box-shadow: 0 8px 24px rgba(9, 30, 66, 0.06);
        }

        .card h3 {
            margin: 0 0 6px;
            font-family: "Kanit", sans-serif;
        }

        .card p {
            margin: 0;
            color: var(--muted);
        }

        .service-grid {
            display: grid;
            grid-template-columns: repeat(3, 1fr);
            gap: 12px;
        }

        .service-icon {
            width: 42px;
            height: 42px;
            border-radius: 12px;
            background: linear-gradient(145deg, #dbeafe, #cffafe);
            color: var(--primary-strong);
            display: inline-flex;
            align-items: center;
            justify-content: center;
            font-size: 1.12rem;
            margin-bottom: 8px;
        }

        .highlight {
            border-left: 4px solid var(--primary);
            padding-left: 10px;
        }

        .timeline {
            display: grid;
            gap: 10px;
        }

        .timeline-item {
            background: var(--surface);
            border: 1px solid var(--line);
            border-radius: 12px;
            padding: 12px;
            display: grid;
            grid-template-columns: 110px 1fr;
            gap: 10px;
        }

        .timeline-year {
            font-family: "Kanit", sans-serif;
            font-weight: 700;
            color: var(--primary-strong);
            font-size: 1.05rem;
        }

        .kpi-row {
            display: grid;
            grid-template-columns: repeat(5, 1fr);
            gap: 10px;
        }

        .kpi {
            background: var(--surface);
            border: 1px solid var(--line);
            border-radius: 14px;
            padding: 14px;
        }

        .kpi b {
            display: block;
            font-family: "Kanit", sans-serif;
            font-size: clamp(1rem, 1.25vw, 1.35rem);
            color: var(--primary-strong);
            line-height: 1.1;
            margin-bottom: 2px;
        }

        .kpi span {
            color: var(--muted);
            font-size: 0.92rem;
        }

        .contact-box {
            border-radius: 18px;
            background: linear-gradient(145deg, #0b1226, #12336c 70%, #1d4ed8);
            color: #fff;
            padding: 20px;
            border: 1px solid rgba(255, 255, 255, 0.15);
        }

        .contact-grid {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 16px;
        }

        .contact-list {
            display: grid;
            gap: 6px;
            color: rgba(255, 255, 255, 0.92);
        }

        .contact-list strong {
            color: #fff;
            font-family: "Kanit", sans-serif;
        }

        .footer {
            padding: 30px 0 38px;
            color: var(--muted);
            font-size: 0.92rem;
        }

        .modal-backdrop {
            position: fixed;
            inset: 0;
            background: rgba(9, 30, 66, 0.46);
            backdrop-filter: blur(3px);
            display: none;
            align-items: center;
            justify-content: center;
            padding: 16px;
            z-index: 60;
        }

        .modal-backdrop.open {
            display: flex;
        }

        .modal-dialog {
            width: min(760px, 96vw);
            max-height: min(88vh, 900px);
            overflow: auto;
            border: 1px solid var(--line);
            border-radius: 18px;
            background: var(--surface);
            box-shadow: 0 28px 56px rgba(9, 30, 66, 0.24);
            padding: 16px;
        }

        .modal-head {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 10px;
            margin-bottom: 10px;
        }

        .modal-close-btn {
            width: 34px;
            height: 34px;
            border-radius: 10px;
            border: 1px solid var(--line);
            background: var(--surface);
            cursor: pointer;
            color: var(--ink);
            display: inline-flex;
            align-items: center;
            justify-content: center;
        }

        .modal-close-btn:hover {
            background: var(--bg);
        }

        .modal-close-btn svg {
            width: 16px;
            height: 16px;
            stroke: currentColor;
            stroke-width: 2;
            fill: none;
        }

        .modal-dialog hr {
            border: 0;
            border-top: 1px solid var(--line);
            margin: 8px 0;
        }

        .stack {
            display: grid;
            gap: 10px;
        }

        .account-form-grid {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 12px;
        }

        .profile-modal-current {
            display: flex;
            align-items: center;
            gap: 12px;
            padding: 10px 12px;
            border: 1px solid var(--line);
            border-radius: 12px;
            background: var(--bg);
        }

        .profile-modal-avatar {
            width: 56px;
            height: 56px;
            border-radius: 999px;
            object-fit: cover;
            border: 1px solid var(--line);
            background: var(--surface);
            display: inline-flex;
            align-items: center;
            justify-content: center;
            flex: 0 0 56px;
            font-weight: 700;
        }

        .profile-modal-avatar-fallback {
            color: #0f1a2a;
            background: #cbd5e1;
        }

        .profile-modal-meta {
            display: grid;
            gap: 2px;
            line-height: 1.3;
        }

        .profile-modal-meta strong {
            font-size: 0.9rem;
        }

        .profile-modal-meta small {
            color: var(--muted);
        }

        label {
            display: grid;
            gap: 6px;
            font-size: 0.92rem;
        }

        input,
        button {
            font: inherit;
        }

        input {
            width: 100%;
            border: 1px solid var(--line);
            border-radius: 10px;
            padding: 9px 10px;
            background: var(--surface);
            color: var(--ink);
        }

        .hint {
            color: var(--muted);
            font-size: 0.84rem;
        }

        .checkbox-inline {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            font-size: 0.92rem;
        }

        .checkbox-inline input {
            width: auto;
        }

        .reveal {
            opacity: 0;
            transform: translateY(16px);
            transition: opacity 0.55s ease, transform 0.55s ease;
        }

        .reveal.show {
            opacity: 1;
            transform: none;
        }

        @media (max-width: 980px) {
            .hero-grid,
            .about-grid,
            .contact-grid {
                grid-template-columns: 1fr;
            }

            .service-grid {
                grid-template-columns: repeat(2, 1fr);
            }

            .kpi-row {
                grid-template-columns: repeat(2, 1fr);
            }
        }

        @media (max-width: 640px) {
            .topbar-inner {
                min-height: 62px;
            }

            .nav {
                display: none;
            }

            .user-menu-name {
                display: none;
            }

            .theme-toggle {
                padding: 6px 10px;
            }

            .theme-toggle-label {
                display: none;
            }

            .hero {
                padding-top: 64px;
            }

            .hero-box {
                border-radius: 20px;
                padding: 24px 16px;
            }

            .service-grid,
            .kpi-row {
                grid-template-columns: 1fr;
            }

            .timeline-item {
                grid-template-columns: 1fr;
            }

            .account-form-grid {
                grid-template-columns: 1fr;
            }
        }
    </style>
</head>
<body>
    <header class="topbar">
        <div class="container topbar-inner">
            <a class="brand" href="#top">
                <span class="brand-badge">ND</span>
                <span class="brand-name"><?= h(APP_NAME) ?></span>
            </a>
            <div class="topbar-right">
                <button class="theme-toggle" id="themeToggle" type="button" aria-label="เปลี่ยนเป็นธีมมืด">
                    <span class="theme-toggle-icon" id="themeToggleIcon" aria-hidden="true">☾</span>
                    <span class="theme-toggle-label" id="themeToggleLabel">ธีมมืด</span>
                </button>
                <nav class="nav">
                    <?php foreach ($topNavLinks as $navLink): ?>
                        <a href="<?= h((string) $navLink['href']) ?>"><?= h((string) $navLink['label']) ?></a>
                    <?php endforeach; ?>
                </nav>

                <?php if ($isLoggedIn): ?>
                    <div class="user-menu-wrap" id="userMenuWrap">
                        <button class="user-menu-btn" id="userMenuToggle" type="button" aria-haspopup="true" aria-expanded="false" aria-label="เมนูผู้ใช้">
                            <?php if ($displayUserProfileImage !== ''): ?>
                                <img class="user-avatar" src="<?= h($displayUserProfileImage) ?>" alt="<?= h($displayName) ?>">
                            <?php else: ?>
                                <span class="user-avatar"><?= h($displayUserInitial) ?></span>
                            <?php endif; ?>
                            <span class="user-menu-name"><?= h($displayName !== '' ? $displayName : 'ผู้ใช้งาน') ?></span>
                        </button>
                        <div class="user-menu-dropdown" id="userMenuDropdown" role="menu" aria-label="เมนูผู้ใช้">
                            <button type="button" data-open-profile-modal="1" role="menuitem">แก้ไขโปรไฟล์</button>
                            <a href="logout.php" role="menuitem">ออกจากระบบ</a>
                        </div>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </header>

    <main id="top">
        <section class="hero">
            <div class="container">
                <div class="hero-box reveal">
                    <div class="hero-grid">
                        <div>
                            <span class="tag">Company Profile | Digital Signage</span>
                            <h1>จัดการสินค้า Digital Signage<br>อย่างเป็นระบบและตรวจสอบได้</h1>
                            <p>
                                <?= h(APP_NAME) ?> ใช้ระบบนี้จัดการสินค้าและยอดคงเหลือสำหรับอุปกรณ์ Digital Signage
                                ตั้งแต่จอแสดงผลไปจนถึงอุปกรณ์เชื่อมต่อและอะไหล่
                            </p>
                            <?php if ($displayName !== ''): ?>
                                <p style="margin-top:10px;">ยินดีต้อนรับคุณ <?= h($displayName) ?></p>
                            <?php endif; ?>
                            <div class="hero-actions">
                                <a class="btn btn-primary" href="#capacity">ดูหมวดหมู่สินค้า</a>
                                <?php if ($isLoggedIn): ?>
                                    <?php if ($userRole === 'customer'): ?>
                                        <button type="button" class="btn btn-ghost" data-open-profile-modal="1">แก้โปรไฟล์ของฉัน</button>
                                    <?php else: ?>
                                        <a class="btn btn-ghost" href="<?= h($portalHome) ?>">ไปหน้าแดชบอร์ด</a>
                                    <?php endif; ?>
                                <?php else: ?>
                                    <a class="btn btn-ghost" href="login.php">เข้าสู่ระบบคลังออนไลน์</a>
                                <?php endif; ?>
                            </div>
                        </div>
                        <div class="hero-stats">
                            <div class="hero-stat">
                                <strong>สินค้า</strong>
                                <span>จัดการข้อมูลสินค้าและรหัสสินค้า</span>
                            </div>
                            <div class="hero-stat">
                                <strong>สต็อก</strong>
                                <span>ติดตามการรับเข้าและจ่ายออก</span>
                            </div>
                            <div class="hero-stat">
                                <strong>รายงาน</strong>
                                <span>ตรวจสอบยอดคงเหลือและสต็อกต่ำ</span>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </section>

        <section class="section" id="about">
            <div class="container">
                <div class="section-head reveal">
                    <h2>เกี่ยวกับเรา</h2>
                    <p>ระบบจัดการสินค้าสำหรับธุรกิจอุปกรณ์ Digital Signage ช่วยให้ข้อมูลสต็อกตรวจสอบได้จากจุดเดียว</p>
                </div>
                <div class="about-grid">
                    <article class="card reveal">
                        <h3>วิสัยทัศน์</h3>
                        <p>จัดเก็บข้อมูลสินค้า รหัสสินค้า และหน่วยนับให้เป็นระเบียบ เพื่อค้นหาและตรวจสอบได้สะดวก</p>
                    </article>
                    <article class="card reveal">
                        <h3>พันธกิจ</h3>
                        <p>บันทึกการเคลื่อนไหวของสินค้าและติดตามระดับสต็อก เพื่อช่วยวางแผนการเติมสินค้า</p>
                    </article>
                </div>
            </div>
        </section>

        <section class="section" id="services">
            <div class="container">
                <div class="section-head reveal">
                    <h2>บริการหลัก</h2>
                    <p>จัดการขั้นตอนหลักของสต็อกอุปกรณ์และส่วนประกอบในระบบเดียว</p>
                </div>
                <div class="service-grid">
                    <article class="card reveal">
                        <div class="service-icon">01</div>
                        <h3>รับสินค้าเข้า</h3>
                        <p>บันทึกจำนวนสินค้าเข้า พร้อมรหัสสินค้า บาร์โค้ด และข้อมูลล็อตตามต้องการ</p>
                    </article>
                    <article class="card reveal">
                        <div class="service-icon">02</div>
                        <h3>ควบคุมสต็อก</h3>
                        <p>ตรวจสอบยอดคงเหลือ แยกตามรายการสินค้า และกำหนดจุดสั่งซื้อได้</p>
                    </article>
                    <article class="card reveal">
                        <div class="service-icon">03</div>
                        <h3>จ่ายสินค้า</h3>
                        <p>บันทึกการจ่ายออกและตรวจสอบประวัติการเคลื่อนไหวผ่านรายงานสต็อกการ์ด</p>
                    </article>
                </div>
            </div>
        </section>

        <section class="section" id="capacity">
            <div class="container">
                <div class="section-head reveal">
                    <h2>หมวดหมู่สินค้าหลัก</h2>
                    <p class="highlight">จัดกลุ่มสินค้าและส่วนประกอบ Digital Signage เพื่อให้ค้นหาและจัดการได้ง่าย</p>
                </div>
                <div class="kpi-row">
                    <div class="kpi reveal">
                        <b>จอแสดงผล</b>
                        <span>Displays</span>
                    </div>
                    <div class="kpi reveal">
                        <b>เครื่องเล่น</b>
                        <span>Players / Controllers</span>
                    </div>
                    <div class="kpi reveal">
                        <b>ขาตั้งและขายึด</b>
                        <span>Stands / Mounts</span>
                    </div>
                    <div class="kpi reveal">
                        <b>สายและอุปกรณ์เชื่อมต่อ</b>
                        <span>Cables / Accessories</span>
                    </div>
                    <div class="kpi reveal">
                        <b>อะไหล่</b>
                        <span>Spare parts</span>
                    </div>
                </div>
            </div>
        </section>

        <section class="section" id="contact">
            <div class="container">
                <div class="contact-box reveal">
                    <div class="section-head">
                        <h2>จัดการสินค้าในระบบ</h2>
                        <p>เข้าสู่ระบบเพื่อดูรายการสินค้าและข้อมูลสต็อกที่พร้อมใช้งาน</p>
                    </div>
                    <div class="contact-grid">
                        <div class="contact-list">
                            <div><strong>บริษัท:</strong> <?= h(APP_NAME) ?></div>
                            <div><strong>กลุ่มสินค้า:</strong> อุปกรณ์และส่วนประกอบ Digital Signage</div>
                        </div>
                        <div class="contact-list">
                            <div><strong>สินค้าในระบบ:</strong> จอแสดงผล, เครื่องเล่น/Controller, ขาตั้งและขายึด, สายและอุปกรณ์เชื่อมต่อ, อะไหล่</div>
                            <div>
                                <?php if ($isLoggedIn && $userRole === 'customer'): ?>
                                    <a class="btn btn-primary" href="customer_products.php">ดูรายการสินค้า</a>
                                <?php elseif ($isLoggedIn): ?>
                                    <a class="btn btn-primary" href="<?= h($portalHome) ?>">ไปหน้าแดชบอร์ด</a>
                                <?php else: ?>
                                    <a class="btn btn-primary" href="login.php">เข้าสู่ระบบ</a>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </section>
    </main>

    <?php if ($isLoggedIn): ?>
        <div class="modal-backdrop <?= $autoOpenProfileModal ? 'open' : '' ?>" id="profileModal" data-auto-open="<?= $autoOpenProfileModal ? '1' : '0' ?>" aria-hidden="<?= $autoOpenProfileModal ? 'false' : 'true' ?>">
            <div class="modal-dialog" role="dialog" aria-modal="true" aria-labelledby="profileModalTitle">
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
                            <img class="profile-modal-avatar" src="<?= h($displayUserProfileImage) ?>" alt="<?= h($displayName) ?>">
                        <?php else: ?>
                            <span class="profile-modal-avatar profile-modal-avatar-fallback"><?= h($displayUserInitial) ?></span>
                        <?php endif; ?>
                        <div class="profile-modal-meta">
                            <strong>รูปโปรไฟล์ปัจจุบัน</strong>
                            <small><?= h($displayName) ?></small>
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

                    <div class="hero-actions">
                        <button type="submit" class="btn btn-primary">บันทึกข้อมูล</button>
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

                    <button type="submit" class="btn btn-primary">เปลี่ยนรหัสผ่าน</button>
                </form>
            </div>
        </div>
    <?php endif; ?>

    <footer class="footer">
        <div class="container">
            © <?= date('Y') ?> <?= h(APP_NAME) ?> | Company Profile
        </div>
    </footer>

    <button class="back-to-top" id="backToTop" type="button" aria-label="กลับขึ้นด้านบน" title="กลับขึ้นด้านบน">↑</button>

    <script>
    (() => {
        const revealNodes = document.querySelectorAll('.reveal');
        if (!revealNodes.length || !('IntersectionObserver' in window)) {
            revealNodes.forEach((node) => node.classList.add('show'));
        } else {
            const observer = new IntersectionObserver((entries) => {
                entries.forEach((entry) => {
                    if (entry.isIntersecting) {
                        entry.target.classList.add('show');
                        observer.unobserve(entry.target);
                    }
                });
            }, { threshold: 0.18 });

            revealNodes.forEach((node, index) => {
                node.style.transitionDelay = `${Math.min(index * 0.06, 0.35)}s`;
                observer.observe(node);
            });
        }

        const themeToggle = document.getElementById('themeToggle');
        const themeToggleIcon = document.getElementById('themeToggleIcon');
        const themeToggleLabel = document.getElementById('themeToggleLabel');
        const backToTop = document.getElementById('backToTop');

        const updateThemeToggle = () => {
            const isDark = document.documentElement.dataset.theme === 'dark';
            themeToggleIcon.textContent = isDark ? '☀' : '☾';
            themeToggleLabel.textContent = isDark ? 'ธีมสว่าง' : 'ธีมมืด';
            themeToggle.setAttribute('aria-label', isDark ? 'เปลี่ยนเป็นธีมสว่าง' : 'เปลี่ยนเป็นธีมมืด');
        };

        updateThemeToggle();
        themeToggle.addEventListener('click', () => {
            const isDark = document.documentElement.dataset.theme !== 'dark';
            if (isDark) {
                document.documentElement.dataset.theme = 'dark';
                localStorage.setItem('index2-theme', 'dark');
            } else {
                delete document.documentElement.dataset.theme;
                localStorage.setItem('index2-theme', 'light');
            }
            updateThemeToggle();
        });

        const updateBackToTop = () => {
            backToTop.classList.toggle('visible', window.scrollY > 320);
        };
        window.addEventListener('scroll', updateBackToTop, { passive: true });
        backToTop.addEventListener('click', () => {
            window.scrollTo({ top: 0, behavior: 'smooth' });
        });
        updateBackToTop();

        const userMenuToggle = document.getElementById('userMenuToggle');
        const userMenuWrap = document.getElementById('userMenuWrap');
        const userMenuDropdown = document.getElementById('userMenuDropdown');
        const profileModal = document.getElementById('profileModal');
        const openProfileButtons = document.querySelectorAll('[data-open-profile-modal]');
        const closeProfileButtons = profileModal ? profileModal.querySelectorAll('[data-close-profile-modal]') : [];

        const closeUserMenu = () => {
            if (!userMenuDropdown || !userMenuToggle) {
                return;
            }
            userMenuDropdown.classList.remove('open');
            userMenuToggle.setAttribute('aria-expanded', 'false');
        };

        if (userMenuToggle) {
            userMenuToggle.addEventListener('click', (event) => {
                event.stopPropagation();
                const willOpen = !userMenuDropdown.classList.contains('open');
                userMenuDropdown.classList.toggle('open', willOpen);
                userMenuToggle.setAttribute('aria-expanded', willOpen ? 'true' : 'false');
            });
        }

        const openProfileModal = () => {
            if (!profileModal) {
                return;
            }
            closeUserMenu();
            profileModal.classList.add('open');
            profileModal.setAttribute('aria-hidden', 'false');
            document.body.classList.add('modal-open');
        };

        const closeProfileModal = () => {
            if (!profileModal) {
                return;
            }
            profileModal.classList.remove('open');
            profileModal.setAttribute('aria-hidden', 'true');
            document.body.classList.remove('modal-open');
        };

        openProfileButtons.forEach((button) => {
            button.addEventListener('click', (event) => {
                event.preventDefault();
                openProfileModal();
            });
        });

        closeProfileButtons.forEach((button) => {
            button.addEventListener('click', closeProfileModal);
        });

        if (profileModal) {
            profileModal.addEventListener('click', (event) => {
                if (event.target === profileModal) {
                    closeProfileModal();
                }
            });
            if (profileModal.dataset.autoOpen === '1') {
                document.body.classList.add('modal-open');
            }
        }

        document.addEventListener('click', (event) => {
            if (userMenuWrap && userMenuDropdown && !userMenuWrap.contains(event.target)) {
                closeUserMenu();
            }
        });

        document.addEventListener('keydown', (event) => {
            if (event.key === 'Escape') {
                closeUserMenu();
                closeProfileModal();
            }
        });
    })();
    </script>
</body>
</html>

