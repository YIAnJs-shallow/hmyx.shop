<?php
// 商户订单发货与售后页（前台登录态）
// 管理员订单管理已独立到 admin/orders.php（RBAC 权限体系）
require_once __DIR__.'/lib/shop.php';
$userId=uid();
if (($_SESSION['role'] ?? '')==='admin') { http_response_code(301); header('Location: admin/orders.php'); exit; }
if (($_SESSION['role'] ?? '')!=='merchant') { http_response_code(403); exit('仅商家可访问，管理员请使用后台'); }
$status=$_GET['status'] ?? 'paid'; if($status==='unshipped') $status='paid';
$states=['all'=>'全部订单','pending'=>'待付款','paid'=>'待发货','shipped'=>'已发货','completed'=>'已完成','cancelled'=>'已取消']; if(!isset($states[$status])) $status='paid';
$mcShop=one('SELECT id, shop_name FROM shops WHERE user_id=? AND status=1',[$userId]);
$mcShopId=(int)($mcShop['id'] ?? 0);
$mcToday=(int)one("SELECT COUNT(*) AS n FROM orders WHERE shop_id=? AND created_at>=CURDATE()",[$mcShopId])['n'];
$mcUnship=(int)one("SELECT COUNT(*) AS n FROM orders WHERE shop_id=? AND status='paid'",[$mcShopId])['n'];
$mcAfter=(int)one("SELECT COUNT(*) AS n FROM after_sale_requests a JOIN orders o ON o.id=a.order_id WHERE o.shop_id=? AND a.status='pending'",[$mcShopId])['n']
       +(int)one("SELECT COUNT(*) AS n FROM refund_requests r JOIN orders o ON o.id=r.order_id WHERE o.shop_id=? AND r.status='pending'",[$mcShopId])['n'];
$mcReply=(int)one("SELECT COUNT(*) AS n FROM reviews r JOIN products p ON p.id=r.product_id WHERE p.shop_id=? AND r.parent_id IS NULL AND r.reply_content IS NULL",[$mcShopId])['n'];
// 客服消息（E-v2）：未读总数 + 会话线程列表；POST 不在本页处理（回复统一在 chat.php 会话页）
$mcChat = shop_chat_unread_merchant($mcShopId);
$mcChatThreads = $mcChat ? shop_chat_threads_merchant($mcShopId) : [];
$where='EXISTS(SELECT 1 FROM shops s WHERE s.id=o.shop_id AND s.user_id=? AND s.status=1)'; $params=[$userId];
// 通知深链：?order_id=N 直接把列表收窄到这一单（仍受上面的店铺归属约束，不能跨店查看）
$focusOrderId=(int)($_GET['order_id'] ?? 0);
if($focusOrderId>0){$where.=' AND o.id=?'; $params[]=$focusOrderId; $status='all';}
if($status!=='all') {$where.=' AND o.status=?'; $params[]=$status;}
$page=max(1,(int)($_GET['page'] ?? 1)); $offset=($page-1)*15;
$count=one('SELECT COUNT(*) AS n FROM orders o WHERE '.$where,$params)['n'];
$orders=rows('SELECT o.*,r.status AS refund_status,r.reason,r.refund_channel,r.refund_ref,r.out_request_no,r.last_error,r.attempt_count,r.processed_at AS refund_processed_at,a.status AS after_sale_status,a.reason AS after_sale_reason,a.return_express_company,a.return_express_no,a.out_request_no AS as_out_request_no,a.last_error AS as_last_error,a.attempt_count AS as_attempt_count FROM orders o LEFT JOIN refund_requests r ON r.order_id=o.id LEFT JOIN after_sale_requests a ON a.order_id=o.id WHERE '.$where.' ORDER BY o.id DESC LIMIT 15 OFFSET '.$offset,$params);
$unreadMessages=order_message_unread_counts(array_column($orders,'id'),'merchant');
page_start('商家工作台 · 订单发货与售后');
?>
<div class="mc-head">
  <div class="mc-head-top">
    <strong class="mc-title">🏪 商家工作台</strong>
    <span class="mc-shop"><?=h($mcShop['shop_name'] ?? '我的店铺')?></span>
    <a class="mc-link" href="product_list.php">返回店铺管理 ›</a>
  </div>
  <div class="mc-stats">
    <div class="mc-stat"><b><?=(int)$mcToday?></b><span>今日新订单</span></div>
    <div class="mc-stat<?=(int)$mcUnship>0?' mc-hot':''?>"><b><?=(int)$mcUnship?></b><span>待发货</span></div>
    <div class="mc-stat<?=(int)$mcAfter>0?' mc-hot':''?>"><b><?=(int)$mcAfter?></b><span>处理中售后</span></div>
    <div class="mc-stat<?=(int)$mcReply>0?' mc-hot':''?>"><b><?=(int)$mcReply?></b><span>待回复评价</span></div>
    <div class="mc-stat<?=$mcChat>0?' mc-hot':''?>"><b><?=$mcChat?></b><span>客服消息</span></div>
  </div>
</div>
<?php if ($mcChatThreads): ?>
<section class="card">
  <h2>客服会话（点击进入回复）</h2>
  <?php foreach ($mcChatThreads as $t): ?>
  <div class="row">
    <div class="grow">
      <a href="chat.php?shop_id=<?= $mcShopId ?>&user_id=<?=(int)$t['user_id'] ?>"><strong><?= h($t['username']) ?></strong></a>
      <p class="muted small" style="margin:2px 0;"><?= h($t['last_at']) ?></p>
      <p style="margin:4px 0;"><?= h(mb_substr((string)$t['last_content'], 0, 40)) ?></p>
    </div>
    <a class="btn-buy-link" href="chat.php?shop_id=<?= $mcShopId ?>&user_id=<?=(int)$t['user_id'] ?>">回复（<?=(int)$t['unread'] ?>）</a>
  </div>
  <?php endforeach; ?>
</section>
<?php endif; ?>
<?php
echo '<nav class="tabs">'; foreach($states as $key=>$label) echo '<a class="'.($status===$key?'active':'').'" href="?status='.$key.'">'.$label.'</a>'; echo '</nav>';
if(!$orders) echo '<section class="card empty">暂无符合条件的订单</section>';
foreach($orders as $order): $id=(int)$order['id']; ?>
<section class="card"><h2><?=h($order['order_no'])?> <span class="badge"><?=h(status_name($order['status']))?></span></h2><p class="price">¥ <?=h($order['total_amount'])?></p>
<?php foreach(rows('SELECT i.*,COALESCE(i.product_title,p.title,\'历史商品\') AS title FROM order_items i LEFT JOIN products p ON p.id=i.product_id WHERE i.order_id=?',[$id]) as $item): ?><p><?=h($item['title'])?> × <?=(int)$item['quantity']?></p><?php endforeach; ?>
<p>收货人：<?=h($order['receiver_name'])?> · <?=h($order['receiver_phone'])?><br><?=h($order['receiver_address'])?></p>
<?php if($order['after_sale_status']==='pending'): ?><p class="notice">退货退款申请：<?=h($order['after_sale_reason'])?></p><?=action_button($id,'after_sale_approve','同意退货')?><?=action_button($id,'after_sale_reject','拒绝申请')?>
<?php elseif($order['after_sale_status']==='approved'): ?><p class="notice">退货退款：<?=h(after_sale_status_name($order['after_sale_status']))?> · <?=h($order['after_sale_reason'])?></p>
<?php if($order['return_express_no']): ?><p>退货物流：<?=h($order['return_express_company'])?> · <?=h($order['return_express_no'])?></p><?=action_button($id,'after_sale_receive','确认收货并处理退款')?><?php else: ?><p class="muted">等待买家寄回商品并填写退货物流</p><?php endif; ?>
<?php elseif($order['after_sale_status']): ?><p class="notice">退货退款：<?=h(after_sale_status_name($order['after_sale_status']))?> · <?=h($order['after_sale_reason'])?></p>
<?php if($order['after_sale_status']==='refunding'): ?><p class="muted small">已提交支付渠道，幂等号 <?=h((string)($order['as_out_request_no'] ?? ''))?>，稍后刷新查看结果。</p>
<?php elseif($order['after_sale_status']==='refund_failed'): ?><p class="notice error">退货退款未成功：<?=h((string)($order['as_last_error'] ?? ''))?>（已尝试 <?=(int)($order['as_attempt_count'] ?? 0)?> 次）</p><?=action_button($id,'after_sale_receive','重试渠道退款')?>
<?php elseif($order['after_sale_status']==='received'): ?><p class="muted small">历史单标记：货已收到，退款需人工核销。</p><?php endif; ?>
<?php endif; ?>
<?php if($order['refund_status']==='pending'): ?><p class="notice">退款原因：<?=h($order['reason'])?></p>
<?php if(($order['payment_method'] ?? 'demo')==='demo'): ?><?=action_button($id,'refund_approve','批准演示退款')?>
<?php else: ?><?=action_button($id,'refund_approve','发起渠道退款（支付宝）')?>
<details><summary>渠道退款失败？改为线下登记</summary><form class="row" method="post" action="order_action.php"><?=csrf_field()?><input type="hidden" name="order_id" value="<?=$id?>"><label>退款渠道 <input name="refund_channel" maxlength="50" placeholder="如：支付宝" required></label><label>退款流水号 <input name="refund_ref" maxlength="100" placeholder="渠道侧退款单号" required></label><button name="action" value="refund_offline">线下退款登记</button></form><p class="muted small">系统会先尝试渠道退款；失败时改在此登记，系统释放库存并通知买家。</p></details>
<?php endif; ?>
<?=action_button($id,'refund_reject','拒绝退款')?>
<?php elseif($order['refund_status']==='refunding'): ?><p class="notice">渠道退款处理中：系统已提交到支付渠道，稍后刷新查看结果（幂等号 <?=h((string)($order['out_request_no'] ?? ''))?>）。</p>
<?php elseif($order['refund_status']==='refund_failed'): ?><p class="notice error">渠道退款未成功：<?=h((string)($order['last_error'] ?? ''))?>（已尝试 <?=(int)($order['attempt_count'] ?? 0)?> 次）</p><?=action_button($id,'refund_approve','重试渠道退款')?>
<details><summary>或改为线下登记</summary><form class="row" method="post" action="order_action.php"><?=csrf_field()?><input type="hidden" name="order_id" value="<?=$id?>"><label>退款渠道 <input name="refund_channel" maxlength="50" required></label><label>退款流水号 <input name="refund_ref" maxlength="100" required></label><button name="action" value="refund_offline">线下退款登记</button></form></details>
<?php elseif($order['refund_status']==='approved' && ($order['refund_channel'] ?? '')!==''): ?><p class="notice">退款已办理：<?=h($order['refund_channel'])?> · 流水号 <?=h($order['refund_ref'])?><?=($order['refund_processed_at']?' · '.h($order['refund_processed_at']):'')?></p>
<?php elseif($order['status']==='paid'): ?><form class="row" method="post" action="order_action.php"><?=csrf_field()?><input type="hidden" name="order_id" value="<?=$id?>"><label>快递公司 <input name="express_company" maxlength="50" required></label><label>运单号 <input name="express_no" pattern="[A-Za-z0-9-]{5,100}" maxlength="100" required></label><button name="action" value="ship">确认发货</button></form><?php endif; ?>
<?php if($order['express_no']): ?><a href="express_detail.php?order_id=<?=$id?>"><?=h($order['express_company'])?> <?=h($order['express_no'])?></a><?php endif; ?>
<p><a href="order_messages.php?order_id=<?=$id?>">订单留言<?php if(!empty($unreadMessages[$id])): ?>（<?=(int)$unreadMessages[$id]?> 条新留言）<?php endif; ?></a></p></section>
<?php endforeach; ?><nav class="tabs"><?php if($page>1): ?><a href="?status=<?=h($status)?>&page=<?=$page-1?>">上一页</a><?php endif; ?><span>第 <?=$page?> 页 · 共 <?=(int)$count?> 笔</span><?php if($page*15<$count): ?><a href="?status=<?=h($status)?>&page=<?=$page+1?>">下一页</a><?php endif; ?></nav>
<?php // 评价回复已迁到独立页 shop_reviews.php（带筛选与分页），这里只留入口 ?>
<p><a class="btn-buy-link" href="shop_reviews.php?filter=pending">评价管理 · 待回复 <?=(int)$mcReply?> 条 ›</a></p>
<?php page_end(); ?>
