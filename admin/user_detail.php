<?php
// 用户详情：资料 / 消费与行为概览 / 最近订单 / 售后记录 + 身份变更与禁用解禁（全部写审计）
require __DIR__ . '/inc/auth.php';
require_permission('user.view');
require_once __DIR__ . '/inc/forms.php';
$page_title = '用户详情';

$id = (int)($_GET['id'] ?? $_POST['id'] ?? 0);
if ($id <= 0) { header('Location: users.php', true, 303); exit; }
$returnUrl = 'user_detail.php?id=' . $id;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_permission('user.manage');
    // 敏感操作（改身份 / 禁用 / 解禁）执行前需重新输入当前管理员密码
    require_admin_confirm_password($returnUrl, 'user', $id);
    $action = (string)($_POST['action'] ?? '');
    admin_transaction(function () use ($id, $action) {
        $user = one('SELECT id, username, role, status FROM users WHERE id=? FOR UPDATE', [$id]);
        if (!$user) throw new DomainException('用户不存在');
        if ($action === 'role') {
            $role = (string)($_POST['role'] ?? '');
            if (!in_array($role, ['user', 'merchant'], true)) throw new DomainException('只允许买家或商户身份');
            if ($role === $user['role']) throw new DomainException('身份没有变化');
            query('UPDATE users SET role=? WHERE id=?', [$role, $id]);
            audit_log('user.role.change', 'user', (string)$id, ['old' => $user['role'], 'new' => $role], 'success', true);
        } elseif ($action === 'disable' || $action === 'enable') {
            $target = $action === 'disable' ? 'disabled' : 'active';
            if ($user['status'] === $target) throw new DomainException($action === 'disable' ? '该账号已是禁用状态' : '该账号本来就是正常状态');
            query('UPDATE users SET status=? WHERE id=?', [$target, $id]);
            audit_log('user.status.' . $action, 'user', (string)$id, ['username' => $user['username'], 'status' => $target], 'success', true);
        } else {
            throw new DomainException('不支持的操作');
        }
    });
    header('Location: ' . $returnUrl, true, 303);
    exit;
}

$user = one('SELECT id, username, email, phone, role, status, avatar, points, level_id, total_spent_cents, created_at FROM users WHERE id=?', [$id]);
if (!$user) {
    require __DIR__ . '/inc/header.php';
    echo '<h1>用户详情</h1>';
    admin_empty_state('用户不存在', '编号 ' . $id . ' 可能已被删除，请返回用户列表重新选择。', 'users.php', '返回用户列表');
    require __DIR__ . '/inc/footer.php';
    exit;
}

$level = one('SELECT name FROM user_levels WHERE id=?', [(int)$user['level_id']]);
$shop = $user['role'] === 'merchant' ? one('SELECT id, shop_name, status, contact_phone, business_scope, created_at FROM shops WHERE user_id=?', [$id]) : null;

$orderStat = one("SELECT COUNT(*) AS total,
        SUM(o.status IN ('paid','shipped','completed')) AS paid_orders,
        COALESCE(SUM(CASE WHEN o.status IN ('paid','shipped','completed')
            THEN GREATEST(0, o.total_amount - o.discount_amount - o.points_discount_cents/100 - o.member_discount_cents/100)
            ELSE 0 END), 0) AS paid_amount,
        MAX(o.created_at) AS last_order_at
    FROM orders o WHERE o.user_id=?", [$id]);
$refundCount = (int)one("SELECT COUNT(*) AS n FROM refund_requests WHERE user_id=?", [$id])['n'];
$afterSaleCount = (int)one("SELECT COUNT(*) AS n FROM after_sale_requests WHERE user_id=?", [$id])['n'];
$addressCount = (int)one("SELECT COUNT(*) AS n FROM user_addresses WHERE user_id=?", [$id])['n'];
$reviewCount = (int)one("SELECT COUNT(*) AS n FROM reviews WHERE user_id=?", [$id])['n'];
$favoriteCount = (int)one("SELECT COUNT(*) AS n FROM favorites WHERE user_id=?", [$id])['n'];

$recentOrders = rows('SELECT id, order_no, status, paid_cents, total_amount, created_at FROM orders WHERE user_id=? ORDER BY id DESC LIMIT 8', [$id]);
$recentAfterSales = rows("SELECT '退款' AS kind, r.id, r.order_id, r.status, r.reason, r.created_at FROM refund_requests r WHERE r.user_id=?
    UNION ALL
    SELECT '售后' AS kind, a.id, a.order_id, a.status, a.reason, a.created_at FROM after_sale_requests a WHERE a.user_id=?
    ORDER BY created_at DESC LIMIT 8", [$id, $id]);
$addresses = rows('SELECT id, receiver_name, receiver_phone, receiver_address FROM user_addresses WHERE user_id=? ORDER BY is_default DESC, id DESC LIMIT 10', [$id]);

$roleLabels = ['user' => '买家', 'merchant' => '商户', 'admin' => '管理员'];
$statusLabels = ['pending' => '待支付', 'paid' => '已支付', 'shipped' => '已发货', 'completed' => '已完成', 'cancelled' => '已取消'];
$refundLabels = ['pending' => '待处理', 'approved' => '已通过', 'rejected' => '已驳回', 'received' => '已收货', 'refunded' => '已退款'];
$canManage = admin_has_permission('user.manage');
$disabled = $user['status'] === 'disabled';

require __DIR__ . '/inc/header.php';
?>
<style>
    .ud-head { display: flex; flex-wrap: wrap; align-items: center; gap: 14px; margin-bottom: 6px; }
    .ud-head h1 { margin: 0; }
    .ud-tag { border-radius: 999px; padding: 3px 12px; font-size: .78rem; font-weight: 600; }
    .ud-tag.ok { background: rgba(34,197,94,.16); color: #86efac; border: 1px solid rgba(34,197,94,.4); }
    .ud-tag.off { background: rgba(248,113,113,.16); color: #fca5a5; border: 1px solid rgba(248,113,113,.45); }
    .ud-tiles { display: flex; flex-wrap: wrap; gap: 14px; margin: 16px 0 6px; }
    .ud-tile { flex: 1; min-width: 160px; background: rgba(15,22,38,.9); border: 1px solid rgba(255,255,255,.12); border-radius: 8px; padding: 16px; }
    .ud-tile .k { color: #94a3b8; font-size: .82rem; }
    .ud-tile .v { color: #f1f5f9; font-size: 1.35rem; font-weight: 700; margin-top: 6px; }
    .ud-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(240px, 1fr)); gap: 10px 26px; }
    .ud-grid div { font-size: .9rem; color: #cbd5e1; }
    .ud-grid span { color: #94a3b8; margin-right: 6px; }
    .ud-actions form { margin: 0; }
    .ud-danger button { background: rgba(220,38,38,.85); color: #fff; border-color: rgba(248,113,113,.6); }
</style>

<div class="ud-head">
    <h1>用户详情 #<?= (int)$user['id'] ?></h1>
    <span class="ud-tag <?= $disabled ? 'off' : 'ok' ?>"><?= $disabled ? '已禁用' : '正常' ?></span>
    <span class="ud-tag ok" style="background:rgba(96,165,250,.16);color:#bfdbfe;border-color:rgba(96,165,250,.4);"><?= h($roleLabels[$user['role']] ?? $user['role']) ?></span>
</div>
<p class="admin-page-sub">
    <a href="users.php">← 返回用户列表</a>
    <?php if ($shop): ?> · <a href="../shop.php?id=<?= (int)$shop['id'] ?>" target="_blank">查看店铺主页 ↗</a><?php endif; ?>
</p>

<div class="ud-tiles">
    <div class="ud-tile"><div class="k">订单数（总计 / 有效）</div><div class="v"><?= (int)$orderStat['total'] ?> / <?= (int)$orderStat['paid_orders'] ?></div></div>
    <div class="ud-tile"><div class="k">累计实付（实付口径）</div><div class="v">¥<?= number_format((float)$orderStat['paid_amount'], 2) ?></div></div>
    <div class="ud-tile"><div class="k">积分余额</div><div class="v"><?= (int)$user['points'] ?></div></div>
    <div class="ud-tile"><div class="k">退款 / 售后单</div><div class="v"><?= $refundCount ?> / <?= $afterSaleCount ?></div></div>
</div>

<h2>基本资料</h2>
<div class="card">
    <div class="ud-grid">
        <div><span>用户名</span><?= h($user['username']) ?></div>
        <div><span>邮箱</span><?= $user['email'] !== null && $user['email'] !== '' ? h($user['email']) : '—' ?></div>
        <div><span>手机号</span><?= $user['phone'] !== null && $user['phone'] !== '' ? h($user['phone']) : '—' ?></div>
        <div><span>会员等级</span><?= h($level['name'] ?? ('Lv.' . (int)$user['level_id'])) ?></div>
        <div><span>注册时间</span><?= h((string)$user['created_at']) ?></div>
        <div><span>最近下单</span><?= $orderStat['last_order_at'] ? h((string)$orderStat['last_order_at']) : '无' ?></div>
        <div><span>收货地址</span><?= $addressCount ?> 个</div>
        <div><span>评价 / 收藏</span><?= $reviewCount ?> 条 / <?= $favoriteCount ?> 件</div>
    </div>
</div>

<?php if ($shop): ?>
<h2>店铺信息</h2>
<div class="card">
    <div class="ud-grid">
        <div><span>店铺名称</span><?= h($shop['shop_name']) ?></div>
        <div><span>店铺状态</span><?= (int)$shop['status'] === 1 ? '营业中' : '已关闭' ?></div>
        <div><span>联系电话</span><?= h((string)($shop['contact_phone'] ?: '—')) ?></div>
        <div><span>经营范围</span><?= h((string)($shop['business_scope'] ?: '—')) ?></div>
        <div><span>开店时间</span><?= h((string)$shop['created_at']) ?></div>
        <div><span>店铺编号</span>#<?= (int)$shop['id'] ?></div>
    </div>
</div>
<?php endif; ?>

<?php if ($canManage): ?>
<h2>账号处置</h2>
<div class="card ud-actions">
    <p style="color:#94a3b8;font-size:.88rem;margin:0 0 10px;">改身份、禁用与解禁都属于敏感操作，提交时需再次输入当前管理员密码，操作会写入审计日志。</p>
    <?= admin_form('role', $id, '更新身份', '<select name="role"><option value="user"' . ($user['role'] === 'user' ? ' selected' : '') . '>买家</option><option value="merchant"' . ($user['role'] === 'merchant' ? ' selected' : '') . '>商户</option></select><input type="password" name="admin_confirm_password" required autocomplete="current-password" placeholder="当前管理员密码">') ?>
    <?php if ($disabled): ?>
        <?= admin_form('enable', $id, '解禁账号', '<input type="password" name="admin_confirm_password" required autocomplete="current-password" placeholder="当前管理员密码">') ?>
    <?php else: ?>
        <span class="ud-danger"><?= admin_form('disable', $id, '禁用账号', '<input type="password" name="admin_confirm_password" required autocomplete="current-password" placeholder="当前管理员密码">') ?></span>
    <?php endif; ?>
</div>
<?php endif; ?>

<h2>最近订单</h2>
<?php if ($recentOrders): ?>
<table class="crud-table">
    <tr><th>订单号</th><th>状态</th><th>实付</th><th>下单时间</th><th>操作</th></tr>
    <?php foreach ($recentOrders as $o): ?>
    <tr>
        <td><?= h($o['order_no']) ?></td>
        <td><?= h($statusLabels[$o['status']] ?? $o['status']) ?></td>
        <td>¥<?= number_format((float)$o['paid_cents'], 2) ?></td>
        <td><?= h((string)$o['created_at']) ?></td>
        <td><a href="orders.php?kw=<?= h(rawurlencode($o['order_no'])) ?>">在订单页查看</a></td>
    </tr>
    <?php endforeach; ?>
</table>
<?php else: admin_empty_state('该用户还没有下过单', '账号注册后尚未产生任何订单记录。'); endif; ?>

<h2>退款与售后记录</h2>
<?php if ($recentAfterSales): ?>
<table class="crud-table">
    <tr><th>类型</th><th>订单</th><th>状态</th><th>申请原因</th><th>申请时间</th></tr>
    <?php foreach ($recentAfterSales as $r): ?>
    <tr>
        <td><?= h($r['kind']) ?></td>
        <td>#<?= (int)$r['order_id'] ?> · <a href="refunds.php?order_id=<?= (int)$r['order_id'] ?>">处理</a></td>
        <td><?= h($refundLabels[$r['status']] ?? $r['status']) ?></td>
        <td><?= h(mb_substr((string)$r['reason'], 0, 40)) ?></td>
        <td><?= h((string)$r['created_at']) ?></td>
    </tr>
    <?php endforeach; ?>
</table>
<?php else: admin_empty_state('没有退款或售后申请', '该账号目前没有进行中的售后流程。'); endif; ?>

<h2>收货地址</h2>
<?php if ($addresses): ?>
<table class="crud-table">
    <tr><th>收货人</th><th>电话</th><th>详细地址</th></tr>
    <?php foreach ($addresses as $a): ?>
    <tr><td><?= h($a['receiver_name']) ?></td><td><?= h((string)$a['receiver_phone']) ?></td><td><?= h((string)$a['receiver_address']) ?></td></tr>
    <?php endforeach; ?>
</table>
<?php else: admin_empty_state('该用户还没有填写收货地址', '买家下单时若填写地址，会在这里显示。'); endif; ?>

<?php require __DIR__ . '/inc/footer.php'; ?>
