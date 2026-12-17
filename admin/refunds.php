<?php
// 退款 / 售后工单独立列表：把 refund_requests 与 after_sale_requests 汇到一处处理
// 动作统一提交给 order_action.php（复用 lib/order.php 的事务与状态机），处理完回到本页
require __DIR__ . '/inc/auth.php';
require_permission('order.view');
require_once __DIR__ . '/inc/forms.php';
$page_title = '退款/售后';

$kind = (string)($_GET['kind'] ?? '');
$status = (string)($_GET['status'] ?? '');
$orderId = (int)($_GET['order_id'] ?? 0);
$kw = trim((string)($_GET['kw'] ?? ''));
$page = max(1, (int)($_GET['page'] ?? 1));
$offset = ($page - 1) * 20;

$refundWhere = ['1=1'];
$afterWhere = ['1=1'];
$refundParams = [];
$afterParams = [];
if ($status !== '' && in_array($status, ['pending', 'refunding', 'approved', 'refund_failed', 'rejected', 'received', 'refunded'], true)) {
    $refundWhere[] = 'r.status=?';
    $refundParams[] = $status;
    $afterWhere[] = 'a.status=?';
    $afterParams[] = $status;
}
if ($orderId > 0) {
    $refundWhere[] = 'r.order_id=?';
    $refundParams[] = $orderId;
    $afterWhere[] = 'a.order_id=?';
    $afterParams[] = $orderId;
}
if ($kw !== '') {
    $kwLike = like_contains($kw);
    $refundWhere[] = '(o.order_no LIKE ? OR u.username LIKE ?)';
    $refundParams[] = $kwLike;
    $refundParams[] = $kwLike;
    $afterWhere[] = '(o.order_no LIKE ? OR u.username LIKE ?)';
    $afterParams[] = $kwLike;
    $afterParams[] = $kwLike;
}

$refundSql = "SELECT 'refund' AS kind, r.id, r.order_id, r.reason, r.status, r.created_at, r.processed_at, r.last_error,
        NULL AS return_express_company, NULL AS return_express_no,
        o.order_no, o.status AS order_status, o.payment_method, o.paid_cents, u.username
    FROM refund_requests r JOIN orders o ON o.id=r.order_id LEFT JOIN users u ON u.id=r.user_id
    WHERE " . implode(' AND ', $refundWhere);
$afterSql = "SELECT 'after_sale' AS kind, a.id, a.order_id, a.reason, a.status, a.created_at, a.processed_at, a.last_error,
        a.return_express_company, a.return_express_no,
        o.order_no, o.status AS order_status, o.payment_method, o.paid_cents, u.username
    FROM after_sale_requests a JOIN orders o ON o.id=a.order_id LEFT JOIN users u ON u.id=a.user_id
    WHERE " . implode(' AND ', $afterWhere);

if ($kind === 'refund') {
    $countSql = 'SELECT COUNT(*) AS n FROM (' . $refundSql . ') t';
    $countParams = $refundParams;
    $listSql = $refundSql . ' ORDER BY created_at DESC LIMIT 20 OFFSET ' . $offset;
    $listParams = $refundParams;
} elseif ($kind === 'after_sale') {
    $countSql = 'SELECT COUNT(*) AS n FROM (' . $afterSql . ') t';
    $countParams = $afterParams;
    $listSql = $afterSql . ' ORDER BY created_at DESC LIMIT 20 OFFSET ' . $offset;
    $listParams = $afterParams;
} else {
    $countSql = 'SELECT COUNT(*) AS n FROM (' . $refundSql . ' UNION ALL ' . $afterSql . ') t';
    $countParams = array_merge($refundParams, $afterParams);
    $listSql = '(' . $refundSql . ') UNION ALL (' . $afterSql . ') ORDER BY created_at DESC LIMIT 20 OFFSET ' . $offset;
    $listParams = $countParams;
}

$count = (int)one($countSql, $countParams)['n'];
$tickets = rows($listSql, $listParams);
$pendingCount = (int)one("SELECT (SELECT COUNT(*) FROM refund_requests WHERE status='pending') + (SELECT COUNT(*) FROM after_sale_requests WHERE status='pending') AS n")['n'];

$statusLabels = ['pending' => '待处理', 'refunding' => '渠道处理中', 'approved' => '已同意/已退款', 'refund_failed' => '渠道退款失败', 'rejected' => '已驳回', 'received' => '已收货待退款', 'refunded' => '已退款'];
$kindLabels = ['refund' => '仅退款', 'after_sale' => '退货退款'];
$orderStatusLabels = ['pending' => '待支付', 'paid' => '已支付', 'shipped' => '已发货', 'completed' => '已完成', 'cancelled' => '已取消'];
$canHandle = admin_has_permission('order.refund');

/** 生成一个提交到 order_action.php 的动作表单（带上返回本页的标记） */
function refund_action_form($orderId, $action, $label, $confirm = '') {
    return '<form method="post" action="order_action.php" class="inline">' . csrf_field()
        . '<input type="hidden" name="order_id" value="' . (int)$orderId . '">'
        . '<input type="hidden" name="return" value="refunds">'
        . '<button name="action" value="' . h($action) . '"'
        . ($confirm !== '' ? ' onclick="return confirm(\'' . h($confirm) . '\')"' : '')
        . '>' . h($label) . '</button></form>';
}

require __DIR__ . '/inc/header.php';
?>
<style>
    .rf-tiles { display: flex; flex-wrap: wrap; gap: 14px; margin: 14px 0 6px; }
    .rf-tile { flex: 1; min-width: 170px; background: rgba(15,22,38,.9); border: 1px solid rgba(255,255,255,.12); border-radius: 8px; padding: 16px; }
    .rf-tile .k { color: #94a3b8; font-size: .82rem; }
    .rf-tile .v { color: #f1f5f9; font-size: 1.35rem; font-weight: 700; margin-top: 6px; }
    .rf-tag { display: inline-block; border-radius: 999px; padding: 2px 10px; font-size: .76rem; font-weight: 600; }
    .rf-tag.pending { background: rgba(245,158,11,.18); color: #fcd34d; border: 1px solid rgba(245,158,11,.45); }
    .rf-tag.approved { background: rgba(96,165,250,.18); color: #bfdbfe; border: 1px solid rgba(96,165,250,.45); }
    .rf-tag.rejected { background: rgba(248,113,113,.16); color: #fca5a5; border: 1px solid rgba(248,113,113,.42); }
    .rf-tag.received, .rf-tag.refunded { background: rgba(34,197,94,.16); color: #86efac; border: 1px solid rgba(34,197,94,.42); }
    .rf-reason { color: #cbd5e1; font-size: .88rem; }
    .rf-actions form { margin: 0 0 6px; }
</style>

<h1>退款 / 售后</h1>
<p class="admin-page-sub">仅退款（未发货前）与退货退款（已发货/已完成）两类工单都在这里处理。同意仅退款会关闭订单并回补库存；退货退款需先同意、等买家寄回、再确认收货完成退款。</p>

<div class="rf-tiles">
    <div class="rf-tile"><div class="k">待处理工单（全站）</div><div class="v"><?= $pendingCount ?></div></div>
    <div class="rf-tile"><div class="k">当前筛选结果</div><div class="v"><?= $count ?></div></div>
    <div class="rf-tile"><div class="k">处理权限</div><div class="v" style="font-size:1rem;"><?= $canHandle ? '可处理' : '仅查看' ?></div></div>
</div>

<form method="get">
    <select name="kind">
        <option value="">全部类型</option>
        <option value="refund"<?= $kind === 'refund' ? ' selected' : '' ?>>仅退款</option>
        <option value="after_sale"<?= $kind === 'after_sale' ? ' selected' : '' ?>>退货退款</option>
    </select>
    <select name="status">
        <option value="">全部状态</option>
        <?php foreach ($statusLabels as $k => $v): ?>
        <option value="<?= h($k) ?>"<?= $status === $k ? ' selected' : '' ?>><?= h($v) ?></option>
        <?php endforeach; ?>
    </select>
    <input name="kw" value="<?= h($kw) ?>" placeholder="订单号 / 用户名">
    <input name="order_id" value="<?= $orderId > 0 ? (int)$orderId : '' ?>" placeholder="订单ID" style="width:110px;">
    <button>筛选</button>
    <?php if ($kw !== '' || $status !== '' || $kind !== '' || $orderId > 0): ?><a href="refunds.php">清空条件</a><?php endif; ?>
</form>

<?php if ($tickets): ?>
<table class="crud-table">
    <tr><th>申请时间</th><th>类型</th><th>订单</th><th>用户</th><th>实付</th><th>申请原因</th><th>状态</th><th>处理</th></tr>
    <?php foreach ($tickets as $t): ?>
    <tr>
        <td><?= h((string)$t['created_at']) ?></td>
        <td><?= h($kindLabels[$t['kind']] ?? $t['kind']) ?></td>
        <td>
            <?= h($t['order_no']) ?><br>
            <span style="color:#94a3b8;font-size:.8rem;">#<?= (int)$t['order_id'] ?> · 订单<?= h($orderStatusLabels[$t['order_status']] ?? $t['order_status']) ?></span>
            <?php if ($t['return_express_no']): ?>
            <br><span style="color:#94a3b8;font-size:.8rem;">退回物流：<?= h((string)$t['return_express_company']) ?> <?= h((string)$t['return_express_no']) ?></span>
            <?php endif; ?>
        </td>
        <td><?= h((string)($t['username'] ?? '—')) ?></td>
        <td>¥<?= number_format((float)$t['paid_cents'], 2) ?></td>
        <td class="rf-reason"><?= h(mb_substr((string)$t['reason'], 0, 60)) ?></td>
        <td><span class="rf-tag <?= h($t['status']) ?>"><?= h($statusLabels[$t['status']] ?? $t['status']) ?></span></td>
        <td class="rf-actions">
            <?php if (!$canHandle): ?>
                <span style="color:#64748b;font-size:.82rem;">无处理权限</span>
            <?php elseif ($t['status'] === 'pending' && $t['kind'] === 'refund'): ?>
                <?= refund_action_form($t['order_id'], 'refund_approve', '同意退款', '同意后订单将关闭并回补库存，确认？') ?>
                <?= refund_action_form($t['order_id'], 'refund_reject', '驳回') ?>
            <?php elseif ($t['status'] === 'refunding'): ?>
                <span style="color:#94a3b8;font-size:.82rem;">渠道退款处理中，稍后刷新查看</span>
            <?php elseif ($t['status'] === 'refund_failed' && $t['kind'] === 'refund'): ?>
                <div style="color:#fca5a5;font-size:.82rem;margin-bottom:4px;"><?= h((string)($t['last_error'] ?? '渠道退款未成功')) ?></div>
                <?= refund_action_form($t['order_id'], 'refund_approve', '重试渠道退款') ?>
            <?php elseif ($t['status'] === 'refund_failed' && $t['kind'] === 'after_sale'): ?>
                <div style="color:#fca5a5;font-size:.82rem;margin-bottom:4px;"><?= h((string)($t['last_error'] ?? '退货退款未成功')) ?></div>
                <?= refund_action_form($t['order_id'], 'after_sale_receive', '重试渠道退款') ?>
            <?php elseif ($t['status'] === 'pending' && $t['kind'] === 'after_sale'): ?>
                <?= refund_action_form($t['order_id'], 'after_sale_approve', '同意退货') ?>
                <?= refund_action_form($t['order_id'], 'after_sale_reject', '驳回') ?>
            <?php elseif ($t['status'] === 'approved' && $t['kind'] === 'after_sale'): ?>
                <?= $t['return_express_no']
                    ? refund_action_form($t['order_id'], 'after_sale_receive', '确认收货并退款', '确认已收到退货并完成退款？')
                    : '<span style="color:#94a3b8;font-size:.82rem;">等买家填写退回物流</span>' ?>
            <?php else: ?>
                <span style="color:#64748b;font-size:.82rem;">已结束<?= $t['processed_at'] ? ' · ' . h((string)$t['processed_at']) : '' ?></span>
            <?php endif; ?>
        </td>
    </tr>
    <?php endforeach; ?>
</table>
<?php else: admin_empty_state(
        '没有符合条件的退款/售后工单',
        $kw !== '' || $status !== '' || $kind !== '' || $orderId > 0
            ? '换个状态或清空筛选条件再试；买家提交的申请会自动出现在这里。'
            : '当前全站没有待处理的退款与售后申请。',
        $kw !== '' || $status !== '' || $kind !== '' || $orderId > 0 ? 'refunds.php' : '',
        '清空筛选条件'
    ); endif; ?>

<?php admin_pagination($page, $count); ?>
<?php require __DIR__ . '/inc/footer.php'; ?>
