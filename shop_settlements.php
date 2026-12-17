<?php
// 商户结算单（只读）：看自己的结算期、佣金、应结与打款流水
require_once __DIR__.'/lib/shop.php';
$userId=uid();
if (($_SESSION['role'] ?? '')!=='merchant') { http_response_code(403); exit('仅商家可查看店铺结算。'); }
$shop=one('SELECT id, shop_name, commission_rate FROM shops WHERE user_id=? AND status=1',[$userId]);
if(!$shop) { http_response_code(403); exit('未找到有效店铺。'); }
$shopId=(int)$shop['id'];
$status=(string)($_GET['status'] ?? '');
$list=settlement_list($shopId, in_array($status,['pending','confirmed','paid'],true)?$status:null, 60);
$totals=settlement_totals($shopId);
$pending=settle_pending_totals($shopId);
page_start('店铺结算');
?>
<p><a href="product_list.php">返回商品管理</a> · <a href="shop_dashboard.php">经营看板</a> · <a href="shop_export.php?month=<?=h(date('Y-m',strtotime('-1 month')))?>">导出上月对账单</a></p>
<section class="card"><h2>结算概览</h2>
<div class="grid">
<div><h3>可结算</h3><p class="price">¥ <?=h(money($pending['net_cents']))?></p><small><?=(int)$pending['count']?> 单 · 确认收货满 7 天后可结</small></div>
<div><h3>待确认 / 待打款</h3><p class="stat">¥ <?=h(money($totals['pending']['total']+$totals['confirmed']['total']))?></p><small>待确认 <?=(int)$totals['pending']['n']?> 张 · 待打款 <?=(int)$totals['confirmed']['n']?> 张</small></div>
<div><h3>已打款</h3><p class="stat">¥ <?=h(money($totals['paid']['total']))?></p><small><?=(int)$totals['paid']['n']?> 张</small></div>
<div><h3>平台佣金费率</h3><p class="stat"><?=h((string)$shop['commission_rate'])?>%</p><small>按支付时的费率快照计算，改费率不影响历史单</small></div>
</div></section>

<nav class="tabs">
  <a class="<?=$status===''?'active':''?>" href="shop_settlements.php">全部</a>
  <?php foreach(['pending'=>'待确认','confirmed'=>'待打款','paid'=>'已打款'] as $k=>$v): ?>
  <a class="<?=$status===$k?'active':''?>" href="?status=<?=h($k)?>"><?=h($v)?></a>
  <?php endforeach; ?>
</nav>

<?php if(!$list): ?>
<section class="card empty">还没有结算单。结算单由平台按自然月生成，生成后会显示在这里。</section>
<?php else: ?>
<section class="card"><h2>结算单</h2>
<table>
<tr><th>结算期</th><th>毛额</th><th>本期退款</th><th>佣金</th><th>跨期调整</th><th>应结</th><th>状态</th><th>打款流水</th></tr>
<?php foreach($list as $s): ?>
<tr>
<td><?=h((string)$s['period_start'])?> ~ <?=h((string)$s['period_end'])?></td>
<td>¥<?=h(money((int)$s['gross_cents']))?></td>
<td>¥<?=h(money((int)$s['refund_cents']))?></td>
<td>¥<?=h(money((int)$s['commission_cents']))?></td>
<td><?=((int)$s['adjust_cents']<0?'-':'')?>¥<?=h(money(abs((int)$s['adjust_cents'])))?></td>
<td><strong>¥<?=h(money((int)$s['net_cents']))?></strong></td>
<td><?=h(settlement_status_name($s['status']))?></td>
<td><?=($s['pay_ref']!==''?h($s['pay_ref']).($s['paid_at']?' · '.h((string)$s['paid_at']):''):'—')?></td>
</tr>
<?php endforeach; ?>
</table>
<p class="muted">应结 = 毛额 − 佣金 + 跨期调整；本期退款为披露列（退款单不计入应结）。</p>
</section>
<?php endif; ?>
<?php page_end(); ?>
