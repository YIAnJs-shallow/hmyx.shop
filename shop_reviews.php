<?php
// 商户评价管理（独立页）：列表 + 星级筛选 + 回复；每条首评仅可回复一次
require_once __DIR__.'/lib/shop.php';
$userId=uid();
if (($_SESSION['role'] ?? '')!=='merchant') { http_response_code(403); exit('仅商家可访问评价管理。'); }
$shop=one('SELECT id, shop_name FROM shops WHERE user_id=? AND status=1',[$userId]);
if(!$shop) { http_response_code(403); exit('未找到有效店铺。'); }
$shopId=(int)$shop['id'];
$filter=$_GET['filter'] ?? 'all'; if(!in_array($filter,['all','pending','replied'],true)) $filter='all';
$where='p.shop_id=? AND r.parent_id IS NULL'; $params=[$shopId];
if($filter==='pending') $where.=' AND r.reply_content IS NULL';
if($filter==='replied') $where.=" AND r.reply_content IS NOT NULL";
$page=max(1,(int)($_GET['page'] ?? 1)); $offset=($page-1)*10;
$count=(int)one('SELECT COUNT(*) AS n FROM reviews r JOIN products p ON p.id=r.product_id WHERE '.$where,$params)['n'];
$list=rows('SELECT r.id,r.rating,r.content,r.reply_content,r.replied_at,r.created_at,u.username,p.title,p.id AS product_id
    FROM reviews r JOIN products p ON p.id=r.product_id JOIN users u ON u.id=r.user_id
    WHERE '.$where.' ORDER BY (r.reply_content IS NULL) DESC, r.id DESC LIMIT 10 OFFSET '.$offset,$params);
$pending=(int)one('SELECT COUNT(*) AS n FROM reviews r JOIN products p ON p.id=r.product_id WHERE p.shop_id=? AND r.parent_id IS NULL AND r.reply_content IS NULL',[$shopId])['n'];
page_start('店铺评价管理');
?>
<p><a href="product_list.php">返回商品管理</a> · <a href="admin_orders.php">订单与售后</a> · <?=h($shop['shop_name'])?></p>
<nav class="tabs">
  <a class="<?=$filter==='all'?'active':''?>" href="?filter=all">全部</a>
  <a class="<?=$filter==='pending'?'active':''?>" href="?filter=pending">待回复（<?=(int)$pending?>）</a>
  <a class="<?=$filter==='replied'?'active':''?>" href="?filter=replied">已回复</a>
</nav>
<?php if(!$list): ?><section class="card empty">没有符合条件的评价<?=($filter==='pending'?'，暂时都回复完了':'')?>。</section><?php endif; ?>
<?php foreach($list as $r): ?>
<section class="card">
  <h2><a href="detail.php?id=<?=(int)$r['product_id']?>"><?=h($r['title'])?></a> · <?=(int)$r['rating']?> 星</h2>
  <p class="muted small"><?=h(mb_substr((string)$r['username'],0,1))?>*** · <?=h($r['created_at'])?></p>
  <p class="product-copy"><?=h($r['content'])?></p>
  <?php if($r['reply_content']): ?>
    <p class="notice">已回复：<?=h($r['reply_content'])?>（<?=h($r['replied_at'])?>）</p>
  <?php else: ?>
    <form method="post" action="review_reply.php" class="row"><?=csrf_field()?><input type="hidden" name="review_id" value="<?=(int)$r['id']?>"><label>回复（2 至 500 字）<input name="reply" minlength="2" maxlength="500" required></label><button>回复评价</button></form>
  <?php endif; ?>
</section>
<?php endforeach; ?>
<nav class="tabs"><?php if($page>1): ?><a href="?filter=<?=h($filter)?>&page=<?=$page-1?>">上一页</a><?php endif; ?><span>第 <?=$page?> 页 · 共 <?=(int)$count?> 条</span><?php if($page*10<$count): ?><a href="?filter=<?=h($filter)?>&page=<?=$page+1?>">下一页</a><?php endif; ?></nav>
<?php page_end(); ?>
