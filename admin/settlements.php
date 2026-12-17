<?php
// 商户结算：按月生成结算单、确认、登记线下打款（佣金口径见 lib/settlement.php 顶部注释）
require __DIR__ . '/inc/auth.php';
require_permission('order.view');
require_once __DIR__ . '/inc/forms.php';
$page_title = '商户结算';

$canHandle = admin_has_permission('order.refund');
$adminId = (int)($_SESSION['admin']['id'] ?? 0);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $act = (string)($_POST['act'] ?? '');
    $id = (int)($_POST['id'] ?? 0);
    try {
        if (!$canHandle) throw new DomainException('没有结算操作权限');
        if ($act === 'generate') {
            $shopId = (int)($_POST['shop_id'] ?? 0);
            $month = trim((string)($_POST['month'] ?? ''));
            if ($shopId <= 0) throw new DomainException('请选择商户');
            $res = settlement_generate($shopId, $month);
            $_SESSION['admin_notice'] = $res['existed'] ? '该商户本月结算单已存在（#' . $res['id'] . '），未重复生成' : '结算单已生成（#' . $res['id'] . '）';
        } elseif ($act === 'confirm') {
            settlement_confirm($id, $adminId);
            $_SESSION['admin_notice'] = '结算单已确认，可登记打款';
        } elseif ($act === 'paid') {
            settlement_mark_paid($id, (string)($_POST['pay_ref'] ?? ''), (string)($_POST['remark'] ?? ''));
            $_SESSION['admin_notice'] = '已登记打款流水';
        } else {
            throw new DomainException('未知操作');
        }
    } catch (Throwable $e) {
        if (!($e instanceof DomainException)) error_log($e);
        $_SESSION['admin_notice'] = $e instanceof DomainException ? $e->getMessage() : '操作未完成，请重试';
    }
    header('Location: settlements.php', true, 303);
    exit;
}

$shops = rows('SELECT id, shop_name FROM shops WHERE status=1 ORDER BY id');
$shopId = (int)($_GET['shop_id'] ?? 0);
$status = (string)($_GET['status'] ?? '');
$list = settlement_list($shopId > 0 ? $shopId : null, $status !== '' ? $status : null, 100);
$totals = settlement_totals($shopId > 0 ? $shopId : null);
require __DIR__ . '/inc/header.php';
?>
<style>
    .st-tiles { display: flex; flex-wrap: wrap; gap: 14px; margin: 14px 0 6px; }
    .st-tile { flex: 1; min-width: 170px; background: rgba(15,22,38,.9); border: 1px solid rgba(255,255,255,.12); border-radius: 8px; padding: 16px; }
    .st-tile .k { color: #94a3b8; font-size: .82rem; }
    .st-tile .v { color: #f1f5f9; font-size: 1.35rem; font-weight: 700; margin-top: 6px; }
    .st-tag { display: inline-block; border-radius: 999px; padding: 2px 10px; font-size: .76rem; font-weight: 600; }
    .st-tag.pending { background: rgba(245,158,11,.18); color: #fcd34d; border: 1px solid rgba(245,158,11,.45); }
    .st-tag.confirmed { background: rgba(96,165,250,.18); color: #bfdbfe; border: 1px solid rgba(96,165,250,.45); }
    .st-tag.paid { background: rgba(34,197,94,.16); color: #86efac; border: 1px solid rgba(34,197,94,.42); }
    .st-form { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; }
    .st-form input[name="pay_ref"] { width: 170px; }
</style>

<h1>商户结算</h1>
<p class="admin-page-sub">按自然月给商户生成结算单：只结算「已完成 + 确认收货满 7 天」且未退款的订单，佣金按支付时的费率快照扣除，跨期退款自动在下期调整。生成后先确认、线下打款后再登记流水。</p>

<div class="st-tiles">
    <div class="st-tile"><div class="k">待确认</div><div class="v">¥<?= number_format($totals['pending']['total'] / 100, 2) ?> <span style="font-size:.8rem;color:#94a3b8;">（<?= (int)$totals['pending']['n'] ?> 张）</span></div></div>
    <div class="st-tile"><div class="k">待打款</div><div class="v">¥<?= number_format($totals['confirmed']['total'] / 100, 2) ?> <span style="font-size:.8rem;color:#94a3b8;">（<?= (int)$totals['confirmed']['n'] ?> 张）</span></div></div>
    <div class="st-tile"><div class="k">已打款</div><div class="v">¥<?= number_format($totals['paid']['total'] / 100, 2) ?> <span style="font-size:.8rem;color:#94a3b8;">（<?= (int)$totals['paid']['n'] ?> 张）</span></div></div>
</div>

<?php if ($canHandle): ?>
<section class="card">
    <h2>生成结算单</h2>
    <form method="post" class="st-form">
        <?= csrf_field() ?>
        <input type="hidden" name="act" value="generate">
        <select name="shop_id" required>
            <option value="">选择商户</option>
            <?php foreach ($shops as $s): ?>
            <option value="<?= (int)$s['id'] ?>"><?= h($s['shop_name']) ?>（#<?= (int)$s['id'] ?>）</option>
            <?php endforeach; ?>
        </select>
        <input name="month" value="<?= h(date('Y-m', strtotime('-1 month'))) ?>" placeholder="2026-11" pattern="\d{4}-\d{2}" required style="width:110px;">
        <button>生成</button>
        <span style="color:#94a3b8;font-size:.82rem;">同一商户同一月份只会生成一张，重复点击不会重复记账</span>
    </form>
</section>
<?php endif; ?>

<form method="get">
    <select name="shop_id">
        <option value="0">全部商户</option>
        <?php foreach ($shops as $s): ?>
        <option value="<?= (int)$s['id'] ?>"<?= $shopId === (int)$s['id'] ? ' selected' : '' ?>><?= h($s['shop_name']) ?></option>
        <?php endforeach; ?>
    </select>
    <select name="status">
        <option value="">全部状态</option>
        <?php foreach (['pending' => '待确认', 'confirmed' => '待打款', 'paid' => '已打款'] as $k => $v): ?>
        <option value="<?= h($k) ?>"<?= $status === $k ? ' selected' : '' ?>><?= h($v) ?></option>
        <?php endforeach; ?>
    </select>
    <button>筛选</button>
</form>

<?php if ($list): ?>
<table class="crud-table">
    <tr><th>结算期</th><th>商户</th><th>毛额</th><th>本期退款</th><th>佣金</th><th>跨期调整</th><th>应结</th><th>状态</th><th>操作</th></tr>
    <?php foreach ($list as $s): ?>
    <tr>
        <td><?= h((string)$s['period_start']) ?> ~ <?= h((string)$s['period_end']) ?></td>
        <td><?= h((string)($s['shop_name'] ?? '#' . $s['shop_id'])) ?></td>
        <td>¥<?= number_format($s['gross_cents'] / 100, 2) ?></td>
        <td>¥<?= number_format($s['refund_cents'] / 100, 2) ?></td>
        <td>¥<?= number_format($s['commission_cents'] / 100, 2) ?></td>
        <td><?= $s['adjust_cents'] < 0 ? '-' : '' ?>¥<?= number_format(abs($s['adjust_cents']) / 100, 2) ?></td>
        <td><strong>¥<?= number_format($s['net_cents'] / 100, 2) ?></strong></td>
        <td><span class="st-tag <?= h($s['status']) ?>"><?= h(settlement_status_name($s['status'])) ?></span></td>
        <td>
            <?php if (!$canHandle): ?>
                <span style="color:#64748b;font-size:.82rem;">仅查看</span>
            <?php elseif ($s['status'] === 'pending'): ?>
                <form method="post" class="inline"><?= csrf_field() ?><input type="hidden" name="act" value="confirm"><input type="hidden" name="id" value="<?= (int)$s['id'] ?>"><button onclick="return confirm('确认这张结算单的金额无误？')">确认</button></form>
            <?php elseif ($s['status'] === 'confirmed'): ?>
                <form method="post" class="st-form"><?= csrf_field() ?><input type="hidden" name="act" value="paid"><input type="hidden" name="id" value="<?= (int)$s['id'] ?>">
                    <input name="pay_ref" placeholder="打款流水号" required>
                    <input name="remark" placeholder="备注（可选）">
                    <button onclick="return confirm('确认已向该商户打款？')">登记打款</button>
                </form>
            <?php else: ?>
                <span style="color:#86efac;font-size:.82rem;"><?= h((string)$s['pay_ref']) ?><?= $s['paid_at'] ? ' · ' . h((string)$s['paid_at']) : '' ?></span>
            <?php endif; ?>
        </td>
    </tr>
    <?php endforeach; ?>
</table>
<?php else: admin_empty_state('还没有结算单', '先用上面的表单按商户和月份生成；生成前请确认该月订单已确认收货满 7 天。'); endif; ?>

<?php require __DIR__ . '/inc/footer.php'; ?>
