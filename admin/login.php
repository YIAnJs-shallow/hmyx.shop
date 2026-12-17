<?php
require_once __DIR__ . '/../lib/security.php';
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../lib/admin_auth.php';
require_once __DIR__ . '/../lib/shop.php'; // query() 辅助函数

// L0 IP 白名单：非白名单 IP 返回 404（与不存在的页面一致）
admin_require_allowed_ip();

// 已登录直接进入后台
if (is_admin_logged_in()) { refresh_admin_session(); if (is_admin_logged_in()) { header('Location: index.php', true, 303); exit; } }

$message = '';
// 一次性提示（会话空闲超时由 lib/security.php 写入 admin_notice）
$flash_notice = (string)($_SESSION['admin_notice'] ?? '');
unset($_SESSION['admin_notice']);
$next = admin_safe_next_url($_POST['next'] ?? $_GET['next'] ?? '');
$username_input = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $username = trim($_POST['username'] ?? '');
    $password = $_POST['password'] ?? '';
    $captcha = strtolower(trim($_POST['captcha'] ?? ''));
    $username_input = $username;
    $ip = admin_client_ip();

    // 1. 验证码（失败不计数密码错误）
    $session_captcha = $_SESSION['captcha_admin'] ?? '';
    unset($_SESSION['captcha_admin']); // 用完即毁，一次性
    if ($captcha === '' || !hash_equals((string)$session_captcha, $captcha)) {
        $message = '验证码错误或已过期，请重试。';
    } else {
        // 2. 查账号（统一错误提示，不泄露账号是否存在）
        $stmt = $conn->prepare('SELECT * FROM admin_users WHERE username = ? LIMIT 1');
        $stmt->bind_param('s', $username);
        $stmt->execute();
        $admin = $stmt->get_result()->fetch_assoc();

        if (!$admin) {
            // 与密码错误路径耗时对齐：同样做一次哈希校验，不区分“账号不存在/密码错”
            password_verify($password, ADMIN_LOGIN_TIMING_HASH);
            query('INSERT INTO admin_login_attempts (username, ip, success) VALUES (?,?,0)', [$username, $ip]);
            audit_log('admin.login.failed', 'login', $username, ['reason' => 'no_such_user'], 'failure');
            $message = '用户名或密码错误。';
        } elseif (($lock = admin_lock_remaining($admin)) > 0) {
            // 3. 锁定期内一律拒绝（即使密码正确；提示不透露剩余时间/次数）
            query('INSERT INTO admin_login_attempts (username, ip, success) VALUES (?,?,0)', [$username, $ip]);
            audit_log('admin.login.locked', 'login', $username, ['remaining_seconds' => $lock], 'failure');
            $message = '账号已锁定，请稍后再试。';
        } elseif (!verify_account_password($password, $admin['password'])) {
            // 4. 密码错误：计数 +1，连续 3 次锁 24 小时（提示不透露剩余次数）
            $locked = admin_record_login_failure($admin);
            query('INSERT INTO admin_login_attempts (username, ip, success) VALUES (?,?,0)', [$username, $ip]);
            audit_log('admin.login.failed', 'login', $username, ['reason' => 'wrong_password', 'locked' => $locked], 'failure');
            $message = '用户名或密码错误。' . ($locked ? '失败次数过多，账号已锁定。' : '');
        } elseif ($admin['status'] !== 'active') {
            audit_log('admin.login.failed', 'login', $username, ['reason' => 'disabled'], 'failure');
            $message = '该账号已被禁用，请联系超级管理员。';
        } else {
            // 5. 登录成功：清计数、记录信息、审计、防 fixation
            query('UPDATE admin_users SET failed_attempts=0, locked_until=NULL, last_login_at=NOW(), last_login_ip=? WHERE id=?', [$ip, $admin['id']]);
            query('INSERT INTO admin_login_attempts (username, ip, success) VALUES (?,?,1)', [$username, $ip]);
            session_regenerate_id(true);
            $_SESSION['admin'] = [
                'id' => (int)$admin['id'],
                'username' => $admin['username'],
                'is_super' => (int)$admin['is_super'],
                'role_code' => '',
                'permissions' => [],
                'must_change_password' => (int)$admin['must_change_password'],
                'login_at' => time(),
            ];
            refresh_admin_session();
            audit_log('admin.login.success', 'login', $username, ['ip' => $ip]);
            if ((int)$admin['must_change_password'] === 1) {
                header('Location: password.php', true, 303);
            } else {
                header('Location: ' . ($next !== '' ? $next : 'index.php'), true, 303);
            }
            exit;
        }
    }
}
?>
<!DOCTYPE html>
<html lang="zh-CN" class="sky-root">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>管理后台登录 - 惠蒙优选</title>
    <link rel="stylesheet" href="../css/style.css">
    <link rel="stylesheet" href="../css/sky-theme.css?v=21">
    <style>
        body { display: flex; align-items: center; justify-content: center; min-height: 100vh;
               background: linear-gradient(135deg, #060a16 0%, #0d1b3a 55%, #1b1740 100%); }
        /* 玻璃拟态登录框：与前台登录页同一套口径（顶部天光高光 + 中段半透 + 底部压深） */
        .admin-login-box {
            position: relative;
            padding: 40px 36px; border-radius: 22px; width: 380px;
            background:
                radial-gradient(120% 82% at 50% -14%, rgba(255, 255, 255, 0.18), rgba(255, 255, 255, 0) 62%),
                linear-gradient(158deg, rgba(255, 255, 255, 0.12) 0%, rgba(17, 25, 40, 0.42) 44%, rgba(8, 13, 26, 0.58) 100%);
            backdrop-filter: blur(26px) saturate(150%);
            -webkit-backdrop-filter: blur(26px) saturate(150%);
            border: 1px solid rgba(255, 255, 255, 0.18);
            box-shadow:
                0 30px 70px -28px rgba(2, 6, 23, 0.85),
                inset 0 1px 0 rgba(255, 255, 255, 0.28),
                inset 0 -1px 0 rgba(255, 255, 255, 0.06);
            color: #e2e8f0;
        }
        @supports not ((backdrop-filter: blur(1px)) or (-webkit-backdrop-filter: blur(1px))) {
            .admin-login-box { background: rgba(11, 18, 34, 0.94); }
        }
        .admin-login-box h1 { font-size: 1.4rem; text-align: center; margin: 0 0 6px; color: #f8fafc; }
        .admin-login-box .sub { text-align: center; color: #94a3b8; font-size: 0.85rem; margin-bottom: 26px; }
        .field { margin-bottom: 16px; }
        .field label { display: block; font-size: 0.88rem; font-weight: 600; color: #cbd5e1; margin-bottom: 6px; }
        .field input { width: 100%; padding: 11px 13px; border: 1.5px solid rgba(255, 255, 255, 0.14); border-radius: 10px;
                       background: rgba(255, 255, 255, 0.06); color: #f1f5f9;
                       box-sizing: border-box; font-size: 0.95rem; outline: none; transition: border-color .2s, box-shadow .2s, background .2s; }
        .field input::placeholder { color: rgba(226, 232, 240, 0.45); }
        .field input:focus { border-color: #60a5fa; background: rgba(255, 255, 255, 0.1); box-shadow: 0 0 0 4px rgba(59, 130, 246, .22); }
        .captcha-row { display: flex; gap: 10px; align-items: center; }
        .captcha-row input { flex: 1; }
        .captcha-row img { height: 42px; border-radius: 8px; border: 1px solid rgba(255, 255, 255, 0.18); cursor: pointer; }
        .btn-login { width: 100%; padding: 12px; margin-top: 8px; border: none; border-radius: 10px;
                     background: var(--grad-brand); color: #fff; font-size: 1rem; font-weight: 700;
                     cursor: pointer; box-shadow: var(--shadow-brand); }
        .msg { background: rgba(239, 68, 68, .14); color: #fca5a5; border: 1px solid rgba(239, 68, 68, .35); padding: 10px 12px;
               border-radius: 10px; margin-bottom: 16px; font-size: 0.88rem; text-align: center; }
        .msg-info { background: rgba(59, 130, 246, .14); color: #93c5fd; border-color: rgba(59, 130, 246, .35); }
        .back-link { display: block; text-align: center; margin-top: 20px; font-size: 0.85rem; color: #94a3b8; text-decoration: none; }
        .back-link:hover { color: #e2e8f0; }
    </style>
</head>
<body class="sky-bg">
<canvas id="sky-canvas" data-density="low" aria-hidden="true"></canvas>
    <div class="admin-login-box">
        <h1>惠蒙优选 · 管理后台</h1>
        <div class="sub">仅限授权管理员访问</div>

        <?php if ($flash_notice !== ''): ?><div class="msg msg-info"><?php echo h($flash_notice); ?></div><?php endif; ?>
        <?php if (!empty($message)): ?><div class="msg"><?php echo h($message); ?></div><?php endif; ?>

        <form action="login.php" method="POST"><?php echo csrf_field(); ?>
            <input type="hidden" name="next" value="<?php echo h($next); ?>">
            <div class="field">
                <label>管理员账号</label>
                <input type="text" name="username" value="<?php echo h($username_input); ?>" required autocomplete="username" autofocus>
            </div>
            <div class="field">
                <label>密码</label>
                <input type="password" name="password" required autocomplete="current-password">
            </div>
            <div class="field">
                <label>验证码</label>
                <div class="captcha-row">
                    <input type="text" name="captcha" required autocomplete="off" placeholder="不区分大小写">
                    <img src="../captcha.php?scope=admin" onclick="this.src='../captcha.php?scope=admin&r='+Math.random()" title="点击刷新" alt="验证码">
                </div>
            </div>
            <button type="submit" class="btn-login">登 录</button>
        </form>

        <a class="back-link" href="../index.php">← 返回商城前台</a>
    </div>
<script src="../js/sky.js?v=10" defer></script>
</body>
</html>
