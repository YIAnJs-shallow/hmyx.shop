<?php
require __DIR__.'/inc/auth.php'; require_permission('order.view'); require __DIR__.'/inc/forms.php';
$page_title='订单与售后';
function backend_order_button($id,$action,$label) { if (!admin_has_permission('order.refund')) return ''; return '<form method="post" action="order_action.php" class="inline">'.csrf_field().'<input type="hidden" name="order_id" value="'.(int)$id.'"><button name="action" value="'.h($action).'">'.h($label).'</button></form>'; }
$status=$_GET['status'] ?? 'paid'; if($status==='unshipped') $status='paid';
$states=['all'=>'全部订单','pending'=>'待付款','paid'=>'待发货','shipped'=>'已发货','completed'=>'已完成','cancelled'=>'已取消']; if(!isset($states[$status])) $status='paid';
$where='1=1'; $params=[];
// 通知/审计深链：?order_id=N 只显示这一单
$focusOrderId=(int)($_GET['order_id'] ?? 0);
if($focusOrderId>0){$where.=' AND o.id=?'; $params[]=$focusOrderId; $status='all';}
if($status!=='all') {$where.=' AND o.status=?'; $params[]=$status;}
$page=max(1,(int)($_GET['page'] ?? 1)); $offset=($page-1)*15;
$count=one('SELECT COUNT(*) AS n FROM orders o WHERE '.$where,$params)['n'];
$orders=rows('SELECT o.*,r.status AS refund_status,r.reason,r.refund_channel,r.refund_ref,r.out_request_no,r.last_error,r.attempt_count,r.processed_at AS refund_processed_at,a.status AS after_sale_status,a.reason AS after_sale_reason,a.out_request_no AS as_out_request_no,a.last_error AS as_last_error,a.attempt_count AS as_attempt_count FROM orders o LEFT JOIN refund_requests r ON r.order_id=o.id LEFT JOIN after_sale_requests a ON a.order_id=o.id WHERE '.$where.' ORDER BY o.id DESC LIMIT 15 OFFSET '.$offset,$params);
$unreadMessages=order_message_unread_counts(array_column($orders,'id'),'admin');
require __DIR__.'/inc/header.php';
echo '<p><a href="index.php">返回后台首页</a></p><nav class="tabs">'; foreach($states as $key=>$label) echo '<a class="'.($status===$key?'active':'').'" href="?status='.$key.'">'.$label.'</a>'; echo '</nav>';
if (admin_has_permission('order.view')) echo '<p><a class="export-link" href="export.php?type=orders&status='.h($status).'">导出当前筛选为 CSV</a></p>';
if(!$orders) admin_empty_state('没有符合条件的订单', '换个状态筛选，或到"全部订单"看看；买家下单后会出现在这里。');
foreach($orders as $order): $id=(int)$order['id']; ?>
<section class="card"><h2><?=h($order['order_no'])?> <span class="badge"><?=h(status_name($order['status']))?></span></h2><p class="price">¥ <?=h($order['total_amount'])?></p>
<?php foreach(rows('SELECT i.*,COALESCE(i.product_title,p.title,\'历史商品\') AS title FROM order_items i LEFT JOIN products p ON p.id=i.product_id WHERE i.order_id=?',[$id]) as $item): ?><p><?=h($item['title'])?> × <?=(int)$item['quantity']?></p><?php endforeach; ?>
<p>收货人：<?=h($order['receiver_name'])?> · <?=h($order['receiver_phone'])?><br><?=h($order['receiver_address'])?></p>
<?php if($order['after_sale_status']==='pending'): ?><p class="notice">退货退款申请：<?=h($order['after_sale_reason'])?></p><?=backend_order_button($id,'after_sale_approve','同意退货')?><?=backend_order_button($id,'after_sale_reject','拒绝申请')?>
<?php elseif($order['after_sale_status']==='approved'): ?><p class="notice">退货退款：<?=h(after_sale_status_name($order['after_sale_status']))?> · <?=h($order['after_sale_reason'])?></p><?=backend_order_button($id,'after_sale_receive','确认收货并处理退款')?>
<?php elseif($order['after_sale_status']): ?><p class="notice">退货退款：<?=h(after_sale_status_name($order['after_sale_status']))?> · <?=h($order['after_sale_reason'])?></p>
<?php if($order['after_sale_status']==='refunding'): ?><p class="muted small">已提交支付渠道，幂等号 <?=h((string)($order['as_out_request_no'] ?? ''))?>，稍后刷新查看结果。</p>
<?php elseif($order['after_sale_status']==='refund_failed'): ?><p class="notice error">退货退款未成功：<?=h((string)($order['as_last_error'] ?? ''))?>（已尝试 <?=(int)($order['as_attempt_count'] ?? 0)?> 次）</p><?=backend_order_button($id,'after_sale_receive','重试渠道退款')?>
<?php elseif($order['after_sale_status']==='received'): ?><p class="muted small">历史单标记：货已收到，退款需人工核销。</p><?php endif; ?>
<?php endif; ?>
<?php if($order['refund_status']==='pending'): ?><p class="notice">退款原因：<?=h($order['reason'])?></p>
<?php if(($order['payment_method'] ?? 'demo')==='demo'): ?><?=backend_order_button($id,'refund_approve','批准演示退款')?>
<?php elseif(admin_has_permission('order.refund')): ?><?=backend_order_button($id,'refund_approve','发起渠道退款（支付宝）')?>
<details><summary>渠道退款失败？改为线下登记</summary><form class="row" method="post" action="order_action.php"><?=csrf_field()?><input type="hidden" name="order_id" value="<?=$id?>"><label>退款渠道 <input name="refund_channel" maxlength="50" placeholder="如：支付宝" required></label><label>退款流水号 <input name="refund_ref" maxlength="100" placeholder="渠道侧退款单号" required></label><button name="action" value="refund_offline">线下退款登记</button></form></details>
<?php endif; ?>
<?=backend_order_button($id,'refund_reject','拒绝退款')?>
<?php elseif($order['refund_status']==='refunding'): ?><p class="notice">渠道退款处理中：已提交支付渠道，幂等号 <?=h((string)($order['out_request_no'] ?? ''))?>，稍后刷新查看。</p>
<?php elseif($order['refund_status']==='refund_failed'): ?><p class="notice error">渠道退款未成功：<?=h((string)($order['last_error'] ?? ''))?>（已尝试 <?=(int)($order['attempt_count'] ?? 0)?> 次）</p><?=backend_order_button($id,'refund_approve','重试渠道退款')?>
<?php elseif($order['refund_status']==='approved' && ($order['refund_channel'] ?? '')!==''): ?><p class="notice">退款已办理：<?=h($order['refund_channel'])?> · 流水号 <?=h($order['refund_ref'])?><?=($order['refund_processed_at']?' · '.h($order['refund_processed_at']):'')?></p>
<?php elseif($order['status']==='paid' && admin_has_permission('order.ship')): ?><form class="row" method="post" action="order_action.php"><?=csrf_field()?><input type="hidden" name="order_id" value="<?=$id?>"><label>快递公司 <input name="express_company" maxlength="50" required></label><label>运单号 <input name="express_no" pattern="[A-Za-z0-9-]{5,100}" maxlength="100" required></label><button name="action" value="ship">确认发货</button></form><?php endif; ?>
<?php if($order['express_no']): ?><span><?=h($order['express_company'])?> <?=h($order['express_no'])?></span><?php endif; ?>
<p><a href="order_messages.php?order_id=<?=$id?>">订单留言<?php if(!empty($unreadMessages[$id])): ?>（<?=(int)$unreadMessages[$id]?> 条新留言）<?php endif; ?></a></p></section>
<?php endforeach; ?><nav class="tabs"><?php if($page>1): ?><a href="?status=<?=h($status)?>&page=<?=$page-1?>">上一页</a><?php endif; ?><span>第 <?=$page?> 页 · 共 <?=(int)$count?> 笔</span><?php if($page*15<$count): ?><a href="?status=<?=h($status)?>&page=<?=$page+1?>">下一页</a><?php endif; ?></nav><?php require __DIR__.'/inc/footer.php'; ?>
