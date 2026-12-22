<?php
// 后台争议裁决台：查看举证 → 支持买家 / 支持卖家 / 部分赔付，全程审计留痕
require __DIR__.'/inc/auth.php';
require_permission('order.view');
require __DIR__.'/inc/forms.php';
require_once __DIR__.'/../lib/c2c.php';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_permission('order.refund');
    try {
        $splitCents = 0;
        if ((string)($_POST['verdict'] ?? '') === 'split') $splitCents = cents((string)($_POST['split'] ?? '0'));
        $adminId = (int)($_SESSION['admin']['id'] ?? 0);
        $res = c2c_dispute_resolve((int)($_POST['dispute_id'] ?? 0), $adminId, (string)($_POST['verdict'] ?? ''), (string)($_POST['note'] ?? ''), $splitCents);
        audit_log('c2c.dispute_resolve', 'c2c_dispute', (string)($_POST['dispute_id'] ?? '0'), ['verdict'=>$res['verdict'], 'refund'=>$res['refund'], 'forfeit'=>$res['forfeit']], 'success', true);
        $_SESSION['admin_notice'] = '裁决已生效：'.$res['verdict'].'，退款 ¥'.money($res['refund']).'，罚没 ¥'.money($res['forfeit']);
    } catch (DomainException $e) {
        $_SESSION['admin_notice'] = '裁决失败：'.$e->getMessage();
    }
    header('Location: c2c_disputes.php', true, 303); exit;
}
$page_title = 'C2C 争议裁决';
$filter = (string)($_GET['status'] ?? 'open');
$where = $filter === 'resolved' ? "d.status LIKE 'resolved%'" : ($filter === 'all' ? '1=1' : "d.status IN ('open','seller_replied')");
$cases = rows("SELECT d.*, o.order_no, o.item_title, o.total_cents, o.deposit_cents, o.status AS order_status, o.express_company, o.express_no, b.username AS buyer_name, s.username AS seller_name FROM c2c_disputes d JOIN c2c_orders o ON o.id=d.order_id LEFT JOIN users b ON b.id=d.buyer_id LEFT JOIN users s ON s.id=d.seller_id WHERE $where ORDER BY d.status IN ('open','seller_replied') DESC, d.id DESC LIMIT 50");
$reasons = ['not_received'=>'一直没收到货', 'not_as_described'=>'与描述不符', 'damaged'=>'运输中损坏', 'other'=>'其他问题'];
require __DIR__.'/inc/header.php';
echo '<p><a href="index.php">返回后台首页</a></p><nav class="tabs">';
foreach (['open'=>'待处理','resolved'=>'已裁决','all'=>'全部'] as $key=>$label) echo '<a class="'.($filter===$key?'active':'').'" href="?status='.$key.'">'.$label.'</a>';
echo '</nav>';
if (!empty($_SESSION['admin_notice'])) { echo '<p class="notice">'.h($_SESSION['admin_notice']).'</p>'; unset($_SESSION['admin_notice']); }
if (!$cases) admin_empty_state('没有符合条件的争议', '待处理里只显示卖家已申辩或申辩超期的单子。');
foreach ($cases as $c):
    $id = (int)$c['id'];
    $buyerEvidence = $c['buyer_evidence'] !== '' ? (json_decode($c['buyer_evidence'], true) ?: []) : [];
    $sellerEvidence = $c['seller_evidence'] !== '' ? (json_decode($c['seller_evidence'], true) ?: []) : [];
    $expired = $c['status'] === 'open' && strtotime($c['seller_deadline_at']) < time();
?>
<section class="card">
    <h2>#<?=$id?> <?=h($c['item_title'])?> <span class="badge"><?=h(c2c_dispute_status_text($c['status']))?></span></h2>
    <p class="muted c2c-small">订单 <?=h($c['order_no'])?> · 成交 ¥<?=h(money((int)$c['total_cents']))?> · 冻结保证金 ¥<?=h(money((int)$c['deposit_cents']))?> · 订单状态 <?=h(c2c_status_text($c['order_status']))?></p>
    <p class="muted c2c-small">买家 <?=h($c['buyer_name'] ?: '—')?> · 卖家 <?=h($c['seller_name'] ?: '—')?> · 申辩截止 <?=h($c['seller_deadline_at'])?><?=$expired?' <b class="error">已超期</b>':''?><?=$c['express_no']!==''?' · 物流 '.h($c['express_company']).' '.h($c['express_no']):''?></p>
    <p><b>买家主张（<?=h($reasons[$c['reason']] ?? $c['reason'])?>，<?=h($c['created_at'])?>）</b><br><?=nl2br(h($c['buyer_claim']))?></p>
    <?php if ($buyerEvidence): ?><div class="c2c-evidence"><?php foreach ($buyerEvidence as $img): ?><a href="<?=h($img)?>" target="_blank"><img src="<?=h($img)?>" alt="买家证据"></a><?php endforeach; ?></div><?php endif; ?>
    <?php if ($c['seller_reply'] !== ''): ?>
        <p><b>卖家申辩（<?=h((string)$c['replied_at'])?>）</b><br><?=nl2br(h($c['seller_reply']))?></p>
        <?php if ($sellerEvidence): ?><div class="c2c-evidence"><?php foreach ($sellerEvidence as $img): ?><a href="<?=h($img)?>" target="_blank"><img src="<?=h($img)?>" alt="卖家证据"></a><?php endforeach; ?></div><?php endif; ?>
    <?php else: ?><p class="notice">卖家尚未申辩<?=$expired?'（已超期，可直接裁决）':'，可继续等待'?></p><?php endif; ?>
    <?php if ($c['verdict'] !== null): ?>
        <p class="notice">已裁决：<?=h($c['verdict'])?> · 退款 ¥<?=h(money((int)$c['refund_cents']))?> · 罚没 ¥<?=h(money((int)$c['forfeit_cents']))?><br><?=h($c['resolution_note'])?></p>
    <?php elseif (admin_has_permission('order.refund')): ?>
        <form method="post"><?=csrf_field()?><input type="hidden" name="dispute_id" value="<?=$id?>">
            <p><label>裁决<br><select name="verdict">
                <option value="buyer">支持买家：全额退款，罚没卖家冻结保证金</option>
                <option value="seller">支持卖家：正常结算，扣佣金并释放保证金</option>
                <option value="split">部分赔付：从保证金扣一笔给买家</option>
            </select></label></p>
            <p><label>部分赔付金额（元，仅“部分赔付”时填）<br><input name="split" inputmode="decimal" placeholder="例如 30.00" style="max-width:160px"></label></p>
            <p><label>裁决理由（必填，双方都会收到）<br><textarea name="note" rows="3" required></textarea></label></p>
            <button class="button">提交裁决</button>
        </form>
    <?php else: ?><p class="muted">你的角色只有查看权限，裁决需要退款权限。</p><?php endif; ?>
</section>
<?php endforeach; require __DIR__.'/inc/footer.php';
