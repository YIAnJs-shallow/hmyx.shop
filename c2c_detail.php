<?php
// 闲置详情 + 下单（担保交易：付款进担保、卖家冻结保证金）
require_once __DIR__.'/lib/c2c.php';
$itemId = (int)($_GET['id'] ?? 0);
$item = one('SELECT i.*, u.username FROM c2c_items i LEFT JOIN users u ON u.id=i.seller_id WHERE i.id=?', [$itemId]);
if (!$item) { page_start('闲置详情'); echo '<section class="card empty">商品不存在或已被删除，<a href="index.php">回集市看看</a></section>'; page_end(); exit; }
$me = (int)($_SESSION['user_id'] ?? 0);
$isOwner = $me > 0 && (int)$item['seller_id'] === $me;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string)($_POST['action'] ?? '');
    try {
        if ($action === 'order') {
            $buyerId = uid();
            $res = c2c_order_create($buyerId, $itemId, [
                'name' => $_POST['receiver_name'] ?? '',
                'phone' => $_POST['receiver_phone'] ?? '',
                'address' => $_POST['receiver_address'] ?? '',
            ]);
            redirect_to('c2c_trade.php', '已为你锁定商品 #'.$res['order_no'].'，请在 30 分钟内完成担保付款');
        }
        if ($action === 'off' || $action === 'on') {
            $me = uid();
            $target = $action === 'off' ? 'off_shelf' : 'on_sale';
            $from = $action === 'off' ? 'on_sale' : 'off_shelf';
            $stmt = query('UPDATE c2c_items SET status=? WHERE id=? AND seller_id=? AND status=?', [$target, $itemId, $me, $from]);
            if ($stmt->affected_rows !== 1) throw new DomainException('当前状态不能这样操作');
            redirect_to('c2c_detail.php?id='.$itemId, $action === 'off' ? '已下架' : '已重新上架');
        }
    } catch (DomainException $e) {
        $_SESSION['notice'] = $e->getMessage();
        $item = one('SELECT i.*, u.username FROM c2c_items i LEFT JOIN users u ON u.id=i.seller_id WHERE i.id=?', [$itemId]);
    }
}
$priceCents = (int)$item['price_cents'];
$dep = c2c_deposit_for($priceCents, (string)$item['category_tier']);
$fee = c2c_bp($priceCents, (int)$item['commission_bp']);
$meetFee = c2c_commission_for($priceCents, (string)$item['category_tier'], 'meet');
$sellerBalance = c2c_balance((int)$item['seller_id']);
$sellerFrozen = c2c_frozen((int)$item['seller_id']);
$address = $me > 0 ? one('SELECT * FROM user_addresses WHERE user_id=? ORDER BY is_default DESC, id DESC LIMIT 1', [$me]) : null;
page_start('闲置详情');
?>
<section class="card row">
    <div class="c2c-gallery">
        <?php if ($item['image_path'] !== '' && file_exists($item['image_path'])): ?><img class="thumb" src="<?=h($item['image_path'])?>" alt="<?=h($item['title'])?>"><?php else: ?><span class="thumb c2c-thumb-ph lg">📦</span><?php endif; ?>
    </div>
    <div class="grow">
        <h2><?=h($item['title'])?></h2>
        <p class="price">¥ <?=h(money($priceCents))?></p>
        <p><span class="badge"><?=h(c2c_tier_label($item['category_tier']))?></span> <?=h($item['condition_level']==='new'?'全新':($item['condition_level']==='like_new'?'几乎全新':'有使用痕迹'))?> · 卖家 <?=h($item['username'] ?: '匿名')?></p>
        <p class="muted">卖家保证金余额 ¥<?=h(money($sellerBalance))?>（在途冻结 ¥<?=h(money($sellerFrozen))?>）· 本单需冻结 <?=$dep === 0 ? '¥0.00（50 元内低值免保证金）' : '¥'.h(money($dep))?></p>
        <p class="muted">平台佣金 ¥<?=h(money($fee))?>（<?=h(rtrim(rtrim(number_format($fee*100/$priceCents,2,'.',''),'0'),'.'))?>%），卖家实际到手 ¥<?=h(money($priceCents-$fee))?>；约当面交收佣金降到 ¥<?=h(money($meetFee['cents']))?></p>
        <?php if ($item['status'] !== 'on_sale'): ?><p class="notice">当前状态：<?=h($item['status']==='locked'?'已被拍下':($item['status']==='sold'?'已售出':'已下架'))?></p><?php endif; ?>
        <?php if ($isOwner): ?>
            <form method="post"><?=csrf_field()?><button name="action" value="<?=$item['status']==='on_sale'?'off':'on'?>"><?=$item['status']==='on_sale'?'下架这件闲置':'重新上架'?></button></form>
            <p class="muted c2c-small">这是你自己发布的商品，不能自买。</p>
        <?php endif; ?>
    </div>
</section>
<section class="card"><h3>描述</h3><p><?=nl2br(h($item['description']))?></p></section>
<?php if (!$isOwner && $item['status'] === 'on_sale'): ?>
<section class="card">
    <h3>担保下单</h3>
    <p class="muted">付款后钱由平台担保，你确认收货才打给卖家；没收到货可在发货后发起争议，卖家保证金优先赔你。</p>
    <form method="post"><?=csrf_field()?><input type="hidden" name="action" value="order">
        <div class="row">
            <p class="grow"><label>收货人<br><input name="receiver_name" required maxlength="50" value="<?=h($address['receiver_name'] ?? '')?>"></label></p>
            <p class="grow"><label>手机号<br><input name="receiver_phone" required maxlength="20" value="<?=h($address['receiver_phone'] ?? '')?>"></label></p>
        </div>
        <p><label>收货地址<br><input name="receiver_address" required maxlength="255" value="<?=h($address['receiver_address'] ?? '')?>"></label></p>
        <button class="button">立即拍下（¥<?=h(money($priceCents))?>）</button>
        <span class="muted c2c-small"><?=$dep === 0 ? '低值范围，卖家无需冻结保证金；' : '拍下即冻结卖家保证金 ¥'.h(money($dep)).'，'?>卖家保证金不足时无法下单。谈好价可以让卖家改单，或约当面交易（佣金只收 0.5%）。</span>
    </form>
</section>
<?php elseif (!$isOwner && $me === 0): ?>
<section class="card"><p>先 <a href="user_login.php?next=<?=h(urlencode('c2c_detail.php?id='.$itemId))?>">登录</a> 再拍下，担保交易需要可追溯的账号。</p></section>
<?php endif; ?>
<?php page_end();
