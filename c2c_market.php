<?php
// 闲置集市：C2C 商品列表（担保交易入口）
require_once __DIR__.'/lib/c2c.php';
$rules = c2c_rules();
$tier = (string)($_GET['tier'] ?? '');
$kw = trim((string)($_GET['kw'] ?? ''));
$sort = (string)($_GET['sort'] ?? 'new');
$where = "i.status='on_sale'";
$params = [];
if (isset($rules[$tier])) { $where .= ' AND i.category_tier=?'; $params[] = $tier; }
if ($kw !== '') { $where .= ' AND i.title LIKE ?'; $params[] = '%'.str_replace(['\\','%','_'], ['\\\\','\\%','\\_'], $kw).'%'; }
$orderBy = $sort === 'price_asc' ? 'i.price_cents ASC' : ($sort === 'price_desc' ? 'i.price_cents DESC' : 'i.id DESC');
$items = rows("SELECT i.*, u.username FROM c2c_items i LEFT JOIN users u ON u.id=i.seller_id WHERE $where ORDER BY $orderBy LIMIT 60", $params);
page_start('闲置集市');
?>
<section class="card">
    <p class="muted">买家付款先进入平台担保，确认收货后卖家才拿到钱；卖家下单即冻结保证金，出问题优先赔你。<a href="c2c_guide.php">担保交易怎么玩 →</a></p>
    <div class="row"><div class="grow">
        <form method="get" class="search-form c2c-market-search">
            <input class="search-input" type="search" name="kw" value="<?=h($kw)?>" placeholder="搜闲置：手机、吉他、球鞋…">
            <select class="search-select" name="tier"><option value="">全部品类</option><?php foreach ($rules as $code=>$r): ?><option value="<?=h($code)?>" <?=$tier===$code?'selected':''?>><?=h($r['label'])?></option><?php endforeach; ?></select>
            <select class="search-select" name="sort"><option value="new" <?=$sort==='new'?'selected':''?>>最新发布</option><option value="price_asc" <?=$sort==='price_asc'?'selected':''?>>价格从低到高</option><option value="price_desc" <?=$sort==='price_desc'?'selected':''?>>价格从高到低</option></select>
            <button class="search-btn">搜索</button>
        </form>
    </div><a class="button" href="c2c_publish.php">＋ 发布闲置</a></div>
</section>
<?php if (!$items): ?>
<section class="card empty">这一类还没有闲置上架，换个品类看看，或者自己发一件。</section>
<?php else: ?>
<section class="card"><div class="grid">
<?php foreach ($items as $item): $priceCents=(int)$item['price_cents']; $dep=c2c_bp($priceCents,(int)$item['deposit_bp']); $fee=c2c_bp($priceCents,(int)$item['commission_bp']); ?>
<article class="card c2c-card">
    <a href="c2c_detail.php?id=<?=(int)$item['id']?>">
        <?php if ($item['image_path'] !== '' && file_exists($item['image_path'])): ?>
            <img class="thumb" loading="lazy" src="<?=h($item['image_path'])?>" alt="<?=h($item['title'])?>">
        <?php else: ?>
            <span class="thumb c2c-thumb-ph">📦</span>
        <?php endif; ?>
    </a>
    <h3><a href="c2c_detail.php?id=<?=(int)$item['id']?>"><?=h($item['title'])?></a></h3>
    <p class="price">¥ <?=h(money($priceCents))?></p>
    <p class="c2c-meta"><span class="badge"><?=h(c2c_tier_label($item['category_tier']))?></span> <?=h($item['condition_level']==='new'?'全新':($item['condition_level']==='like_new'?'几乎全新':'有使用痕迹'))?> · <?=h($item['username'] ?: '匿名卖家')?></p>
    <p class="muted c2c-small">下单冻结卖家保证金 ¥<?=h(money($dep))?> · 平台佣金 ¥<?=h(money($fee))?></p>
</article>
<?php endforeach; ?>
</div></section>
<?php endif;
page_end();
