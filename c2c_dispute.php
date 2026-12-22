<?php
// 争议举证与裁决结果：买家发起 + 卖家 48h 申辩 + 平台裁决留痕
require_once __DIR__.'/lib/c2c.php';
$userId = uid();
$orderId = (int)($_GET['order_id'] ?? 0);
$order = c2c_order($orderId);
if (!$order || ((int)$order['buyer_id'] !== $userId && (int)$order['seller_id'] !== $userId)) {
    page_start('争议处理');
    echo '<section class="card empty">订单不存在或不属于你，<a href="c2c_trade.php">回我的交易</a></section>';
    page_end(); exit;
}
$isBuyer = (int)$order['buyer_id'] === $userId;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        $action = (string)($_POST['action'] ?? '');
        if ($action === 'open' && $isBuyer) {
            $evidence = c2c_collect_images('evidence');
            c2c_dispute_open($orderId, $userId, (string)($_POST['reason'] ?? 'other'), (string)($_POST['claim'] ?? ''), $evidence);
            redirect_to('c2c_dispute.php?order_id='.$orderId, '争议已提交，卖家 48 小时内可申辩，平台随后裁决');
        }
        if ($action === 'reply') {
            $evidence = c2c_collect_images('evidence');
            c2c_dispute_reply((int)($_POST['dispute_id'] ?? 0), $userId, (string)($_POST['reply'] ?? ''), $evidence);
            redirect_to('c2c_dispute.php?order_id='.$orderId, '申辩已提交，等平台裁决');
        }
    } catch (DomainException $e) { $_SESSION['notice'] = $e->getMessage(); }
    $order = c2c_order($orderId);
}
$d = one('SELECT * FROM c2c_disputes WHERE order_id=?', [$orderId]);
$buyerEvidence = $d && $d['buyer_evidence'] !== '' ? (json_decode($d['buyer_evidence'], true) ?: []) : [];
$sellerEvidence = $d && $d['seller_evidence'] !== '' ? (json_decode($d['seller_evidence'], true) ?: []) : [];
$reasons = ['not_received'=>'一直没收到货', 'not_as_described'=>'与描述不符', 'damaged'=>'运输中损坏', 'other'=>'其他问题'];
page_start('争议处理');
?>
<section class="card">
<p class="c2c-meta"><b><?=h($order['item_title'])?></b> <span class="badge"><?=h(c2c_status_text($order['status']))?></span></p>
<p class="muted c2c-small">订单号 <?=h($order['order_no'])?> · 成交 ¥<?=h(money((int)$order['total_cents']))?> · 冻结保证金 ¥<?=h(money((int)$order['deposit_cents']))?></p>
<p><a href="c2c_trade.php">← 回我的交易</a></p>
</section>
<?php if (!$d): ?>
    <?php if ($isBuyer && in_array($order['status'], ['paid_escrow','shipped'], true)): ?>
    <section class="card"><h3>发起争议</h3>
    <p class="muted">举证越清楚，裁决越快。付款记录、聊天记录、快递单、开箱视频截图都行（最多 3 张）。</p>
    <form method="post" enctype="multipart/form-data"><?=csrf_field()?><input type="hidden" name="action" value="open">
        <p><label>问题类型<br><select name="reason"><?php foreach ($reasons as $k=>$v): ?><option value="<?=h($k)?>"><?=h($v)?></option><?php endforeach; ?></select></label></p>
        <p><label>情况说明（至少 10 字）<br><textarea name="claim" rows="4" required></textarea></label></p>
        <p><label>证据图（可选，最多 3 张）<br><input type="file" name="evidence[]" accept="image/*" multiple></label></p>
        <button class="button">提交争议</button>
    </form></section>
    <?php else: ?>
    <section class="card empty">当前订单状态不能发起争议。未付款可直接取消；已完成的订单请走售后通道。</section>
    <?php endif; ?>
<?php else: ?>
<section class="card">
<h3>争议进度 · <?=h(c2c_dispute_status_text($d['status']))?></h3>
<p class="muted c2c-small">发起时间 <?=h($d['created_at'])?> · 卖家申辩截止 <?=h($d['seller_deadline_at'])?><?=($d['status']==='open' && strtotime($d['seller_deadline_at']) < time()) ? ' <b class="error">已超期，平台可直接裁决</b>' : ''?></p>
<p><b>买家主张（<?=h($reasons[$d['reason']] ?? $d['reason'])?>）</b><br><?=nl2br(h($d['buyer_claim']))?></p>
<?php if ($buyerEvidence): ?><div class="c2c-evidence"><?php foreach ($buyerEvidence as $img): ?><a href="<?=h($img)?>" target="_blank"><img src="<?=h($img)?>" alt="买家证据"></a><?php endforeach; ?></div><?php endif; ?>
<?php if ($d['seller_reply'] !== ''): ?>
    <p><b>卖家申辩（<?=h((string)$d['replied_at'])?>）</b><br><?=nl2br(h($d['seller_reply']))?></p>
    <?php if ($sellerEvidence): ?><div class="c2c-evidence"><?php foreach ($sellerEvidence as $img): ?><a href="<?=h($img)?>" target="_blank"><img src="<?=h($img)?>" alt="卖家证据"></a><?php endforeach; ?></div><?php endif; ?>
<?php endif; ?>
<?php if ($d['verdict'] !== null): ?>
    <p class="notice"><b>裁决：<?=h($d['verdict']==='buyer'?'支持买家':($d['verdict']==='seller'?'支持卖家':'部分赔付'))?></b>
    · 退款 ¥<?=h(money((int)$d['refund_cents']))?> · 罚没保证金 ¥<?=h(money((int)$d['forfeit_cents']))?><br><?=h($d['resolution_note'])?></p>
<?php endif; ?>
</section>
<?php if (!$isBuyer && in_array($d['status'], ['open','seller_replied'], true)): ?>
<section class="card"><h3>卖家申辩</h3>
<p class="muted">说清发货时间、快递单号、商品原状。裁决前都能改。</p>
<form method="post" enctype="multipart/form-data"><?=csrf_field()?><input type="hidden" name="action" value="reply"><input type="hidden" name="dispute_id" value="<?=(int)$d['id']?>">
    <p><label>申辩说明（至少 5 字）<br><textarea name="reply" rows="4" required><?=h($d['seller_reply'])?></textarea></label></p>
    <p><label>证据图（可选，最多 3 张）<br><input type="file" name="evidence[]" accept="image/*" multiple></label></p>
    <button class="button">提交申辩</button>
</form></section>
<?php endif; ?>
<?php endif; ?>
<?php page_end();
