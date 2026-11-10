<?php
/**
 * @var array $items
 * @var int $total
 * @var int $cartTotal
 * @var array|null $hint
 * @var int $userId
 */
if (!$items) echo '<div class="card empty">购物车还是空的，<a href="index.php">去选购商品</a></div>';
if ($hint): ?>
<section class="card coupon-hint">
<?php if ($hint['met']): ?>
    <p>已满足满减条件，结算时可省 <strong class="price">¥ <?=money($hint['save_cents'])?></strong>（<?=h($hint['coupon']['title'])?>）。</p>
<?php else: ?>
    <p>还差 <strong class="price">¥ <?=money($hint['gap_cents'])?></strong> 可用「<?=h($hint['coupon']['title'])?>」，结算时立减 ¥ <?=money((int)$hint['coupon']['discount_cents'])?>。</p>
<?php endif; ?>
    <div class="coupon-progress"><div class="coupon-progress-bar" style="width:<?=min(100,(int)$hint['progress'])?>%"></div></div>
    <p class="muted">满额进度：¥ <?=money($cartTotal)?> / ¥ <?=money($hint['threshold_cents'])?></p>
</section>
<?php endif; ?>
<?php foreach ($items as $item):
$stock=$item['sku_id']!==null && (int)$item['sku_id']>0 ? (int)($item['sku_stock'] ?? -1) : (int)$item['stock'];
$valid=$item['id'] && $item['status']==1 && $item['audit_status']==='approved' && $stock>=0 && $item['quantity']<=$stock;
$unit=$item['sku_id']!==null && (int)$item['sku_id']>0 ? (int)($item['sku_price_cents'] ?? 0) : ($item['price']!==null ? cents($item['price']) : 0);
$subtotal=$unit*(int)$item['quantity']; $total+=$subtotal;
?>
<section class="card row">
<?php if ($item['image_url']): ?><img class="thumb" src="<?=h($item['image_url'])?>" alt="<?=h($item['title'])?>"><?php endif; ?>
<div class="grow"><h2><a href="detail.php?id=<?=(int)$item['id']?>"><?=h($item['title'] ?? '商品已删除')?></a></h2><?= (int)$item['sku_id']>0 ? '<p>规格：'.h($item['sku_name'] ?? '已失效').'</p>' : '' ?><p>¥ <?=money($subtotal)?> · 库存 <?=(int)max($stock,0)?></p><?php if (!$valid): ?><p class="error">商品不可结算，请调整数量或移除。</p><?php endif; ?></div>
<form method="post"><?=csrf_field()?><input type="hidden" name="cart_id" value="<?=(int)$item['cart_id']?>"><label>数量 <input type="number" name="quantity" min="1" max="999" value="<?=(int)$item['quantity']?>"></label><button name="action" value="update">更新</button> <button name="action" value="delete" formnovalidate>移除</button></form>
</section>
<?php endforeach; if ($items): ?><section class="card row"><div class="grow">合计 <strong class="price">¥ <?=money($total)?></strong><p class="muted">提交时会再次核验价格和库存，不同店铺分别生成订单。</p></div><a class="button" href="checkout.php">选择地址并结算</a></section><?php endif; ?>
