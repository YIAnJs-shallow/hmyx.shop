<?php
// 系统设置：站点基础信息与客服联系方式（键值表 site_settings，缺键回落代码默认值）
require __DIR__ . '/inc/auth.php';
require_once __DIR__ . '/inc/forms.php';
require_permission('setting.manage');
require_once __DIR__ . '/../lib/settings.php';
$page_title = '系统设置';

$error = '';
$fields = [
    'site_name'     => ['站点名称', 'text', '显示在浏览器标题栏、页脚等处'],
    'site_slogan'   => ['站点副标题', 'text', '首页主视觉下的一句话定位'],
    'footer_text'   => ['页脚文案', 'text', '全站页脚统一显示这一行'],
    'support_email' => ['客服邮箱', 'text', '前台页脚展示给用户'],
    'support_phone' => ['客服电话', 'text', '前台页脚展示给用户'],
    'service_hours' => ['客服工作时间', 'text', '例如：周一至周日 9:00-21:00'],
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        $pairs = [];
        foreach ($fields as $key => $meta) $pairs[$key] = $_POST[$key] ?? '';
        $pairs['site_name'] = trim($pairs['site_name']);
        if ($pairs['site_name'] === '') throw new DomainException('站点名称不能为空');
        if ($pairs['support_email'] !== '' && !filter_var($pairs['support_email'], FILTER_VALIDATE_EMAIL)) {
            throw new DomainException('客服邮箱格式不正确');
        }
        admin_transaction(function () use ($pairs) {
            setting_save($pairs);
            audit_log('setting.update', 'setting', 'site', $pairs, 'success', true);
        });
        header('Location: settings.php', true, 303);
        exit;
    } catch (DomainException $e) {
        $error = $e->getMessage();
    }
}

$values = settings_all();
require __DIR__ . '/inc/header.php';
?>
<h1>系统设置</h1>
<p class="admin-page-sub">站点名称、页脚文案与客服信息在前台实时生效，改完刷新前台即可看到。</p>

<?php if ($error !== ''): ?>
    <p class="notice" style="background:#7f1d1d;color:#fecaca;border-color:#b91c1c;"><?= h($error) ?></p>
<?php endif; ?>

<div class="card">
    <form method="post" style="display:block;">
        <?= csrf_field() ?>
        <?php foreach ($fields as $key => $meta): ?>
            <div style="margin-bottom:16px;">
                <label for="f-<?= h($key) ?>" style="display:block;margin-bottom:6px;"><?= h($meta[0]) ?></label>
                <input id="f-<?= h($key) ?>" type="text" name="<?= h($key) ?>" value="<?= h($values[$key] ?? '') ?>" style="width:100%;max-width:560px;">
                <div style="color:#94a3b8;font-size:12px;margin-top:4px;"><?= h($meta[2]) ?></div>
            </div>
        <?php endforeach; ?>
        <button type="submit">保存设置</button>
    </form>
</div>

<p class="admin-page-sub" style="margin-top:18px;">提示：数据库连接、支付密钥等敏感参数仍在 <code>config/</code> 与私有配置里维护，不放后台页面。</p>
<?php require __DIR__ . '/inc/footer.php'; ?>
