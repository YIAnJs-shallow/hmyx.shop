<?php
// 我的交易：买到的 / 卖出的，含付款·发货·确认收货·取消
require_once __DIR__.'/lib/c2c.php';
$userId = uid();
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string)($_POST['action'] ?? '');
    $orderId = (int)($_POST['order_id'] ?? 0);
    try {
        if ($action === 'pay') { c2c_order_pay($orderId, $userId); redirect_to('c2c_trade.php', '付款成功，钱已进入平台担保，等卖家发货'); }
        if ($action === 'cancel') { c2c_order_cancel($orderId, $userId); redirect_to('c2c_trade.php', '订单已取消，卖家保证金已释放'); }
        if ($action === 'confirm') { c2c_order_confirm($orderId, $userId, $_POST['pickup_code'] ?? ''); redirect_to('c2c_trade.php', '已确认收货，交易完成，卖家保证金已释放'); }
        if ($action === 'reprice') {
            $newPrice = (int)round(((float)($_POST['new_price'] ?? 0)) * 100);
            $r = c2c_order_reprice($orderId, $userId, $newPrice);
            redirect_to('c2c_trade.php', '改价成功：现价 ¥'.money($r['total']).'，保证金 ¥'.money($r['deposit']).'，已通知买家确认');
        }
        if ($action === 'ship') {
            $code = c2c_order_ship($orderId, $userId, $_POST['delivery_mode'] ?? 'express', $_POST['express_company'] ?? '', $_POST['express_no'] ?? '');
            redirect_to('c2c_trade.php', $code !== '' ? '已选择面交，确认码 '.$code.'（买家当面验货后输码完成）' : '发货成功，买家 7 天未确认将自动确认收货');
        }
    } catch (DomainException $e) {
        $_SESSION['notice'] = $e->getMessage();
    }
}
$orders = rows('SELECT o.*, b.username AS buyer_name, s.username AS seller_name FROM c2c_orders o LEFT JOIN users b ON b.id=o.buyer_id LEFT JOIN users s ON s.id=o.seller_id WHERE o.buyer_id=? OR o.seller_id=? ORDER BY o.id DESC LIMIT 60', [$userId, $userId]);
$buying = array_values(array_filter($orders, function($o) use ($userId) { return (int)$o['buyer_id'] === $userId; }));
$selling = array_values(array_filter($orders, function($o) use ($userId) { return (int)$o['seller_id'] === $userId; }));
$disputes = [];
foreach (rows('SELECT * FROM c2c_disputes WHERE buyer_id=? OR seller_id=?', [$userId, $userId]) as $d) $disputes[(int)$d['order_id']] = $d;

function c2c_order_card($o, $role, $disputes) {
    $id = (int)$o['id'];
    $isBuyer = $role === 'buyer';
    echo '<section class="card c2c-order">';
    echo '<p class="c2c-meta"><b>'.h($o['item_title']).'</b> <span class="badge">'.h(c2c_status_text($o['status'])).'</span></p>';
    echo '<p class="muted c2c-small">订单号 '.h($o['order_no']).' · '.h($o['created_at']).($isBuyer ? ' · 卖家 '.h($o['seller_name'] ?: '匿名') : ' · 买家 '.h($o['buyer_name'] ?: '匿名')).'</p>';
    echo '<p>成交价 <b class="price">¥ '.h(money((int)$o['total_cents'])).'</b>'.((int)$o['original_total_cents'] > 0 ? ' <span class="muted">（卖家改价前 ¥'.h(money((int)$o['original_total_cents'])).'）</span>' : '').' · 冻结保证金 ¥'.h(money((int)$o['deposit_cents'])).((int)$o['deposit_cents'] === 0 ? '（低值免保证金）' : '').' · 平台佣金 ¥'.h(money((int)$o['commission_cents'])).' · 卖家到手 ¥'.h(money((int)$o['seller_income_cents'])).'</p>';
    if ($o['status'] !== 'pending_pay' && $o['status'] !== 'cancelled') {
        echo '<p class="muted c2c-small">收货：'.h($o['receiver_name']).' '.h($o['receiver_phone']).' '.h($o['receiver_address']).'</p>';
    }
    $modeText = ['express'=>'快递','local'=>'同城跑腿','meet'=>'面交'];
    if ($o['express_no'] !== '') echo '<p class="muted c2c-small">'.h($modeText[$o['delivery_mode']] ?? '快递').'：'.h($o['express_company']).' '.h($o['express_no']).'（'.h((string)$o['shipped_at']).' 发出，'.h((string)$o['auto_confirm_at']).' 自动确认）</p>';
    if ($o['status'] === 'shipped' && $o['delivery_mode'] === 'meet') {
        echo '<p class="notice">面交确认码：<b>'.h($o['pickup_code']).'</b>　买家当面验货无误后，把确认码填进「确认收货」即结算。</p>';
    }
    if (isset($disputes[$id])) echo '<p class="notice">争议：'.h(c2c_dispute_status_text($disputes[$id]['status'])).' · <a href="c2c_dispute.php?order_id='.$id.'">查看举证与裁决</a></p>';

    if ($isBuyer && $o['status'] === 'pending_pay') {
        if ((int)$o['original_total_cents'] > 0) echo '<p class="notice">卖家已改价：¥'.h(money((int)$o['original_total_cents'])).' → ¥'.h(money((int)$o['total_cents'])).'，同意就按新价付款。</p>';
        echo '<form method="post" class="inline">'.csrf_field().'<input type="hidden" name="order_id" value="'.$id.'"><button class="button" name="action" value="pay">担保付款 ¥'.h(money((int)$o['total_cents'])).'</button></form> ';
        echo '<form method="post" class="inline">'.csrf_field().'<input type="hidden" name="order_id" value="'.$id.'"><button name="action" value="cancel">取消订单</button></form>';
    }
    if ($isBuyer && $o['status'] === 'shipped') {
        if ($o['delivery_mode'] === 'meet') {
            echo '<form method="post" class="row">'.csrf_field().'<input type="hidden" name="order_id" value="'.$id.'"><input name="pickup_code" placeholder="面交确认码（卖家告知）" required maxlength="6" style="max-width:190px" inputmode="numeric"><button class="button" name="action" value="confirm">验货无误，确认收货</button></form>';
        } else {
            echo '<form method="post" class="inline">'.csrf_field().'<input type="hidden" name="order_id" value="'.$id.'"><button class="button" name="action" value="confirm">确认收货</button></form> ';
        }
        echo '<a class="button" href="c2c_dispute.php?order_id='.$id.'">没收到货／有问题</a>';
    }
    if ($isBuyer && $o['status'] === 'paid_escrow') {
        echo '<a class="button" href="c2c_dispute.php?order_id='.$id.'">卖家迟迟不发货，发起争议</a>';
    }
    if (!$isBuyer && $o['status'] === 'paid_escrow') {
        echo '<form method="post" class="row" style="gap:8px;flex-wrap:wrap">'.csrf_field().'<input type="hidden" name="order_id" value="'.$id.'">'
            .'<select name="delivery_mode" style="max-width:130px"><option value="express">快递</option><option value="local">同城跑腿</option><option value="meet">当面交易</option></select>'
            .'<input name="express_company" placeholder="快递/跑腿公司（面交可空）" maxlength="50" style="max-width:190px">'
            .'<input name="express_no" placeholder="单号（面交可空）" maxlength="100" style="max-width:160px">'
            .'<button class="button" name="action" value="ship">发货</button></form>';
        echo '<p class="muted c2c-small">选「当面交易」不用填单号，系统会生成 6 位确认码，买家见面验货后输码才算成交（佣金按面交低档收）。</p>';
    }
    if (!$isBuyer && $o['status'] === 'pending_pay') {
        if ((int)$o['reprice_count'] === 0) {
            echo '<form method="post" class="row" style="gap:8px;flex-wrap:wrap">'.csrf_field().'<input type="hidden" name="order_id" value="'.$id.'"><input name="new_price" type="number" step="0.01" min="1" placeholder="协商好的新价（元）" required style="max-width:180px"><button name="action" value="reprice">同意改价</button></form>';
            echo '<p class="muted c2c-small">买家还没付款，可以先谈价再改：改完金额、保证金、佣金、到手同步重算，只能改一次。买家已付款就只能取消重下单。</p>';
        } else {
            echo '<p class="muted c2c-small">本单已改过价（原 ¥'.h(money((int)$o['original_total_cents'])).'），不再支持二次修改。</p>';
        }
    }
    if (!$isBuyer && in_array($o['status'], ['disputed'], true)) {
        echo '<p class="muted c2c-small">买家已发起争议，请在 48 小时内到争议页提交申辩。</p>';
    }
    echo '</section>';
}
page_start('我的交易');
?>
<section class="card"><p class="muted">担保流程：买家付款 → 钱在平台 → 卖家发货 → 买家确认 → 平台释放保证金并结算货款（扣佣金）。<a href="c2c_deposit.php">保证金账户</a> · <a href="index.php">逛集市</a></p></section>
<h2>我买到的（<?=count($buying)?>）</h2>
<?php if (!$buying): ?><section class="card empty">还没买过闲置，<a href="index.php">去集市看看</a>。</section><?php else: foreach ($buying as $o) c2c_order_card($o, 'buyer', $disputes); endif; ?>
<h2>我卖出的（<?=count($selling)?>）</h2>
<?php if (!$selling): ?><section class="card empty">还没卖出过东西，<a href="c2c_publish.php">发布一件闲置</a>。</section><?php else: foreach ($selling as $o) c2c_order_card($o, 'seller', $disputes); endif; ?>
<?php page_end();
