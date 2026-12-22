<?php
// 首页 = 闲置集市（2026-12-22 用户拍板：首页改成集市；B2C 商城整体搬到 mall.php）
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
$items = rows("SELECT i.*, u.username FROM c2c_items i LEFT JOIN users u ON u.id=i.seller_id WHERE $where ORDER BY $orderBy LIMIT 12", $params);
$onSaleCount = (int)one("SELECT COUNT(*) AS n FROM c2c_items WHERE status='on_sale'")['n'];
$doneCount = (int)one("SELECT COUNT(*) AS n FROM c2c_orders WHERE status='completed'")['n'];
$link = function($t, $k, $s) { $q = []; if ($t !== '') $q['tier'] = $t; if ($k !== '') $q['kw'] = $k; if ($s !== 'new') $q['sort'] = $s; return 'index.php'.($q ? '?'.http_build_query($q) : ''); };
page_start('闲置集市');
?>
<section class="card c2c-hero">
    <h2>闲置也能卖，交易有担保</h2>
    <p class="muted">买家付款先进平台担保，卖家保证金先行冻结；谁违约谁赔，平台只赚成交佣金。</p>
    <p class="c2c-hero-cta"><a class="button" href="c2c_publish.php">＋ 发布闲置</a> <a class="button" href="<?=h($link('', '', 'new'))?>#c2c-list">开始淘</a> <a class="button" href="mall.php">逛自营商城</a></p>
    <p class="c2c-trust"><span>🛡 担保付款</span><span>💰 保证金赔付</span><span>⚖️ 48 小时申辩</span><span>📦 7 天自动确认</span></p>
    <p class="muted c2c-small">在售 <?=$onSaleCount?> 件 · 已成交 <?=$doneCount?> 单 · <a href="c2c_guide.php">担保交易怎么玩 →</a></p>
</section>
<section class="card" id="c2c-list">
    <form method="get" class="search-form c2c-market-search">
        <input class="search-input" type="search" name="kw" value="<?=h($kw)?>" placeholder="搜闲置：手机、吉他、球鞋…">
        <select class="search-select" name="sort"><option value="new" <?=$sort==='new'?'selected':''?>>最新发布</option><option value="price_asc" <?=$sort==='price_asc'?'selected':''?>>价格从低到高</option><option value="price_desc" <?=$sort==='price_desc'?'selected':''?>>价格从高到低</option></select>
        <button class="search-btn">搜索</button>
    </form>
    <p class="tag-pills">
        <a class="tag-pill <?=$tier===''?'active':''?>" href="<?=h($link('', $kw, $sort))?>">全部</a>
        <?php foreach ($rules as $code=>$r): ?><a class="tag-pill <?=$tier===$code?'active':''?>" href="<?=h($link($code, $kw, $sort))?>"><?=h($r['label'])?></a><?php endforeach; ?>
    </p>
</section>
<?php if (!$items): ?>
<section class="card empty">还没有符合条件的闲置，<a href="c2c_publish.php">发一件试试</a>，或者换个品类看看。</section>
<?php else: ?>
<section class="grid">
<?php foreach ($items as $item): $priceCents=(int)$item['price_cents']; $dep=c2c_bp($priceCents,(int)$item['deposit_bp']); $fee=c2c_bp($priceCents,(int)$item['commission_bp']); ?>
<article class="card c2c-card">
    <a href="c2c_detail.php?id=<?=(int)$item['id']?>">
        <?php if ($item['image_path'] !== '' && file_exists($item['image_path'])): ?><img class="thumb" loading="lazy" src="<?=h($item['image_path'])?>" alt="<?=h($item['title'])?>"><?php else: ?><span class="thumb c2c-thumb-ph">📦</span><?php endif; ?>
    </a>
    <h3><a href="c2c_detail.php?id=<?=(int)$item['id']?>"><?=h($item['title'])?></a></h3>
    <p class="price">¥ <?=h(money($priceCents))?></p>
    <p class="c2c-meta"><span class="badge"><?=h(c2c_tier_label($item['category_tier']))?></span> <?=h($item['condition_level']==='new'?'全新':($item['condition_level']==='like_new'?'几乎全新':'有使用痕迹'))?> · <?=h($item['username'] ?: '匿名卖家')?></p>
    <p class="muted c2c-small">冻结保证金 ¥<?=h(money($dep))?> · 佣金 ¥<?=h(money($fee))?></p>
</article>
<?php endforeach; ?>
</section>
<?php endif; ?>
<section class="card">
    <h3>担保交易三步走</h3>
    <p><b>1. 付款进担保</b>　买家的钱不直接给卖家，先由平台代收冻结。</p>
    <p><b>2. 卖家发货</b>　下单时卖家保证金已冻结，不发货就跑不掉。</p>
    <p><b>3. 确认收货结算</b>　买家确认（或 7 天自动）后钱才到卖家，平台扣佣金、释放保证金。</p>
    <p class="muted c2c-small">有纠纷：买家举证 → 卖家 48 小时内申辩 → 平台裁决，支持买家则由担保货款退款、保证金赔付。</p>
</section>
<?php page_end();
