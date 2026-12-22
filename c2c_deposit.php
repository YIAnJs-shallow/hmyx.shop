<?php
// 保证金账户：余额=流水求和，充值走沙箱模拟（真实接入时替换为支付宝资金授权冻结）
require_once __DIR__.'/lib/c2c.php';
$userId = uid();
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        if ((string)($_POST['action'] ?? '') === 'topup') {
            $amount = cents((string)($_POST['amount'] ?? ''));
            if ($amount < 100) throw new DomainException('单次充值不少于 1 元');
            if ($amount > 2000000) throw new DomainException('单次充值不超过 20000 元');
            c2c_ledger($userId, null, 'topup', $amount, '保证金充值（沙箱模拟）');
            redirect_to('c2c_deposit.php', '已充值 ¥'.money($amount).' 到保证金账户');
        }
    } catch (DomainException $e) { $_SESSION['notice'] = $e->getMessage(); }
}
$balance = c2c_balance($userId);
$frozen = c2c_frozen($userId);
$entries = rows('SELECT e.*, o.order_no FROM c2c_deposit_entries e LEFT JOIN c2c_orders o ON o.id=e.order_id WHERE e.user_id=? ORDER BY e.id DESC LIMIT 50', [$userId]);
$forfeited = (int)(one("SELECT COALESCE(SUM(forfeit_cents),0) AS n FROM c2c_disputes WHERE seller_id=? AND status='resolved_buyer'", [$userId])['n'] ?? 0);
$typeNames = ['topup'=>'充值','freeze'=>'冻结','unfreeze'=>'释放','forfeit'=>'罚没','refund_in'=>'退款到账','adjust'=>'平台调整'];
page_start('保证金账户');
?>
<section class="card row">
    <div class="grow"><p>可用余额 <b class="price">¥ <?=h(money($balance))?></b></p>
    <p class="muted">在途冻结 ¥<?=h(money($frozen))?> · 累计被罚没 ¥<?=h(money($forfeited))?> · <a href="c2c_trade.php">我的交易</a></p>
    <p class="muted c2c-small">保证金只用于赔付买家，不进平台口袋；平台收入只有成交佣金。买方退款由担保货款出，卖家违约才动保证金。</p></div>
    <form method="post"><?=csrf_field()?><input type="hidden" name="action" value="topup">
        <label>充值金额（元）<br><input name="amount" inputmode="decimal" required placeholder="100.00"></label>
        <button class="button">充值</button>
        <p class="muted c2c-small">沙箱模拟：不扣真实资金，仅记账，用于演示担保与赔付链路。</p>
    </form>
</section>
<section class="card">
<h3>流水（最近 50 条）</h3>
<?php if (!$entries): ?><p class="empty">还没有流水。发布商品被人拍下时，这里会出现冻结记录。</p><?php else: ?>
<table><thead><tr><th>时间</th><th>类型</th><th>金额</th><th>关联订单</th><th>说明</th></tr></thead><tbody>
<?php foreach ($entries as $e): ?><tr>
<td><?=h($e['created_at'])?></td><td><?=h($typeNames[$e['type']] ?? $e['type'])?></td>
<td class="<?=(int)$e['amount_cents']<0?'error':'price'?>"><?=((int)$e['amount_cents']<0?'-':'+').h(money(abs((int)$e['amount_cents'])))?></td>
<td><?=h($e['order_no'] ?: '—')?></td><td><?=h($e['note'])?></td></tr><?php endforeach; ?>
</tbody></table>
<?php endif; ?>
</section>
<?php page_end();
