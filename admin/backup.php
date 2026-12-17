<?php
// 数据备份：生成 / 下载 / 删除 / 恢复（仅超级管理员）
// 安全约束：
//   - 全页 require_super_admin()；
//   - 恢复必须同时满足：勾选确认文案「恢复」+ 输入当前管理员密码 + 系统自动先做一份 safety 备份；
//   - 备份文件只能经本页下载（storage/backups 目录已用 .htaccess 禁止直连）。
require __DIR__ . '/inc/auth.php';
require_once __DIR__ . '/inc/forms.php';
require_once __DIR__ . '/../lib/backup.php';
require_super_admin();
$page_title = '数据备份';

$error = '';
$dir = backup_dir();

// ---------- 下载（放在任何输出之前） ----------
if (isset($_GET['download'])) {
    $name = (string)$_GET['download'];
    if (!backup_safe_name($name) || !is_file($dir . '/' . $name)) {
        http_response_code(404);
        exit('备份文件不存在。');
    }
    audit_log('backup.download', 'backup', $name, [], 'success');
    header('Content-Type: application/sql; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . $name . '"');
    header('Content-Length: ' . filesize($dir . '/' . $name));
    readfile($dir . '/' . $name);
    exit;
}

// ---------- 操作 ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string)($_POST['action'] ?? '');
    try {
        if ($action === 'create') {
            $created = backup_create('backup');
            audit_log('backup.create', 'backup', $created['name'], ['size' => $created['size']], 'success', true);
            $_SESSION['admin_notice'] = '备份已生成：' . $created['name'] . '（' . backup_human_size($created['size']) . '）';
        } elseif ($action === 'delete') {
            $name = (string)($_POST['name'] ?? '');
            if (!backup_safe_name($name) || !is_file($dir . '/' . $name)) throw new DomainException('备份文件不存在');
            require_admin_confirm_password('backup.php', 'backup', $name);
            unlink($dir . '/' . $name);
            audit_log('backup.delete', 'backup', $name, [], 'success', true);
            $_SESSION['admin_notice'] = '已删除备份：' . $name;
        } elseif ($action === 'restore') {
            $name = (string)($_POST['name'] ?? '');
            if (!backup_safe_name($name) || !is_file($dir . '/' . $name)) throw new DomainException('备份文件不存在');
            if (trim((string)($_POST['confirm_text'] ?? '')) !== '恢复') throw new DomainException('请按要求输入「恢复」两个字再确认');
            require_admin_confirm_password('backup.php', 'backup', $name); // 密码错误会直接跳回本页
            $safety = backup_create('safety-before-restore');       // 先固化当前数据
            audit_log('backup.restore.start', 'backup', $name, ['safety' => $safety['name']], 'success', true);
            backup_restore($dir . '/' . $name);
            audit_log('backup.restore', 'backup', $name, ['safety' => $safety['name']], 'success', true);
            $_SESSION['admin_notice'] = '已用 ' . $name . ' 恢复数据库；恢复前快照：' . $safety['name'];
        }
        header('Location: backup.php', true, 303);
        exit;
    } catch (DomainException $e) {
        $error = $e->getMessage();
    } catch (Throwable $e) {
        error_log('backup page: ' . $e->getMessage());
        $error = $e->getMessage();
    }
}

// ---------- 页面数据 ----------
$files = backup_files();
$dbInfo = one('SELECT COUNT(*) AS tables_n, COALESCE(ROUND(SUM(data_length + index_length) / 1024 / 1024, 2), 0) AS size_mb
               FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()');
require __DIR__ . '/inc/header.php';
?>
<h1>数据备份</h1>
<p class="admin-page-sub">用 mysqldump 导出整库结构与数据；恢复前系统会自动留一份快照，误操作也能退回去。</p>

<?php if ($error !== ''): ?>
    <p class="notice" style="background:#7f1d1d;color:#fecaca;border-color:#b91c1c;"><?= h($error) ?></p>
<?php endif; ?>

<div class="card">
    <p style="margin:0 0 6px;">当前数据库：<strong><?= h(backup_connection_params()['db']) ?></strong>　
        表数量：<strong><?= (int)($dbInfo['tables_n'] ?? 0) ?></strong>　
        占用空间：<strong><?= h((string)($dbInfo['size_mb'] ?? '0')) ?> MB</strong></p>
    <form method="post" style="margin-top:10px;">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="create">
        <button type="submit">立即生成备份</button>
    </form>
    <p class="admin-page-sub" style="margin:8px 0 0;">备份文件保存在 <code>storage/backups/</code>，该目录已禁止浏览器直连访问。</p>
</div>

<h2>备份记录（<?= count($files) ?>）</h2>
<?php if (!$files): ?>
    <p class="empty-tip" style="background:rgba(15,22,38,0.7);border:1px solid rgba(255,255,255,0.1);color:#94a3b8;">还没有备份，点上面的「立即生成备份」创建第一份。</p>
<?php else: ?>
<table class="crud-table">
    <tr><th>文件名</th><th>大小</th><th>生成时间</th><th>操作</th></tr>
    <?php foreach ($files as $f): ?>
    <tr>
        <td><?= h($f['name']) ?></td>
        <td><?= h(backup_human_size($f['size'])) ?></td>
        <td><?= h($f['time']) ?></td>
        <td>
            <a href="backup.php?download=<?= h(rawurlencode($f['name'])) ?>">下载</a>
            <?php if ($f['restorable']): ?>
            <details style="margin-top:8px;">
                <summary style="cursor:pointer;color:#fbbf24;">恢复到这一份</summary>
                <form method="post" style="margin-top:8px;">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="restore">
                    <input type="hidden" name="name" value="<?= h($f['name']) ?>">
                    <input type="text" name="confirm_text" placeholder="输入「恢复」确认" required>
                    <input type="password" name="admin_confirm_password" placeholder="当前管理员密码" required autocomplete="current-password">
                    <button type="submit" style="background:#b45309;color:#fff;">确认恢复</button>
                </form>
            </details>
            <?php endif; ?>
            <form method="post" style="margin-top:8px;" onsubmit="return confirm('删除该备份文件？');">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="delete">
                <input type="hidden" name="name" value="<?= h($f['name']) ?>">
                <input type="password" name="admin_confirm_password" placeholder="当前管理员密码" required autocomplete="current-password">
                <button type="submit" style="background:#7f1d1d;color:#fecaca;">删除</button>
            </form>
        </td>
    </tr>
    <?php endforeach; ?>
</table>
<?php endif; ?>

<p class="admin-page-sub" style="margin-top:18px;">恢复会覆盖当前库的同名表，建议先在测试环境验证；safety-before-restore-*.sql 不提供恢复按钮，仅在需要时手动导入。</p>
<?php require __DIR__ . '/inc/footer.php'; ?>
