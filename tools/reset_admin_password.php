<?php
/**
 * 后台管理员密码重置工具（仅命令行可用）
 *
 * 用途：忘记 admin_users 里管理员密码时，在项目根目录执行命令重置。
 * 用法：
 *   php tools/reset_admin_password.php                              # 列出全部后台账号（不显示密码）
 *   php tools/reset_admin_password.php <用户名> <新密码>             # 重置密码，并标记「首次登录强制改密」
 *   php tools/reset_admin_password.php <用户名> <新密码> --no-force  # 重置密码，但不强制改密
 *   解锁账号：会同时清空 failed_attempts / locked_until 与该账号近 1 小时的失败记录
 *
 * 安全约定：
 *   1) 仅 PHP_SAPI === 'cli' 可执行，通过浏览器访问一律 404，不暴露到 Web。
 *   2) 密码规则与 admin/password.php 完全一致：>=10 位、不含用户名、四类字符至少三类。
 *   3) 本文件不写入任何密码明文到日志。
 *
 * 例：php tools/reset_admin_password.php root Hm@2026Reset
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../config/db.php';

// 与后台 admin/password.php 保持一致的校验口径
function cli_validate_admin_password(string $password, string $username): string {
    if (strlen($password) < 10) return '密码至少需要 10 位';
    if ($username !== '' && stripos($password, $username) !== false) return '密码不能包含用户名';
    $classes = 0;
    if (preg_match('/[A-Z]/', $password)) $classes++;
    if (preg_match('/[a-z]/', $password)) $classes++;
    if (preg_match('/\d/', $password)) $classes++;
    if (preg_match('/[^A-Za-z0-9]/', $password)) $classes++;
    if ($classes < 3) return '密码需同时包含大写字母、小写字母、数字、特殊字符中的至少三类';
    return '';
}

$args = array_slice($argv, 1);
$flags = [];
$pos   = [];
foreach ($args as $a) {
    if (strpos($a, '--') === 0) { $flags[] = $a; } else { $pos[] = $a; }
}
$forceChange = !in_array('--no-force', $flags, true);

// —— 无参数：列出账号 ——
if (count($pos) < 2) {
    $rows = $conn->query("SELECT a.id, a.username, a.real_name, a.status, a.role_id, r.role_code, r.role_name,
                                 a.failed_attempts, a.locked_until, a.must_change_password, a.last_login_at
                          FROM admin_users a LEFT JOIN admin_roles r ON r.id = a.role_id
                          ORDER BY a.id")->fetch_all(MYSQLI_ASSOC);
    echo "后台管理员账号（共 " . count($rows) . " 个）\n";
    printf("%-4s %-14s %-12s %-8s %-16s %-10s %-6s %s\n", 'ID', '用户名', '角色', '状态', '角色编码', '失败次数', '锁定', '最近登录');
    foreach ($rows as $r) {
        printf(
            "%-4d %-14s %-12s %-8s %-16s %-10d %-6s %s\n",
            $r['id'], $r['username'], $r['real_name'] ?: '-', $r['status'],
            $r['role_code'] ?: ('role#' . $r['role_id']), (int)$r['failed_attempts'],
            $r['locked_until'] ?: '否', $r['last_login_at'] ?: '从未'
        );
    }
    echo "\n重置密码：php tools/reset_admin_password.php <用户名> <新密码>\n";
    exit(0);
}

$username    = (string)$pos[0];
$newPassword = (string)$pos[1];

$stmt = $conn->prepare('SELECT id, username FROM admin_users WHERE username = ? LIMIT 1');
$stmt->bind_param('s', $username);
$stmt->execute();
$admin = $stmt->get_result()->fetch_assoc();
if (!$admin) {
    fwrite(STDERR, "找不到用户名：{$username}\n");
    exit(1);
}

$error = cli_validate_admin_password($newPassword, $admin['username']);
if ($error !== '') {
    fwrite(STDERR, "密码不符合后台规则：{$error}\n");
    exit(1);
}

$hash = password_hash($newPassword, PASSWORD_DEFAULT);
$id   = (int)$admin['id'];

$conn->begin_transaction();
try {
    $upd = $conn->prepare('UPDATE admin_users
                              SET password = ?, must_change_password = ?, failed_attempts = 0, locked_until = NULL
                            WHERE id = ?');
    $must = $forceChange ? 1 : 0;
    $upd->bind_param('sii', $hash, $must, $id);
    $upd->execute();

    // 清掉近 1 小时的失败记录，避免 IP/账号维度限流继续拦人
    $del = $conn->prepare('DELETE FROM admin_login_attempts WHERE username = ? AND success = 0 AND created_at > (NOW() - INTERVAL 1 HOUR)');
    $del->bind_param('s', $admin['username']);
    $del->execute();
    $cleared = $del->affected_rows;

    $conn->commit();
} catch (Throwable $e) {
    $conn->rollback();
    fwrite(STDERR, '重置失败：' . $e->getMessage() . "\n");
    exit(1);
}

echo "已重置账号 {$admin['username']}（ID {$id}）的密码。\n";
echo $forceChange
    ? "该账号已标记「首次登录强制改密」：登录后台后会直接跳到修改密码页，请在那里设成你自己的密码。\n"
    : "未开启强制改密，请尽快在后台自行修改密码。\n";
echo "已清除失败计数与近 1 小时失败记录 {$cleared} 条。\n";
echo "登录地址：admin/login.php\n";
