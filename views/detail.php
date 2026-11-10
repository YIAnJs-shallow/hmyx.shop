<?php
/**
 * @var int $id
 * @var array $p
 * @var array $reviews
 * @var array|null $detailShop
 * @var array $detailCerts
 * @var array $stats
 * @var array $followups
 * @var array $reviewImages
 * @var array $skus
 * @var int $buyable
 * @var array|null $gb
 * @var int|null $flash
 * @var array $gbStats
 * @var int $displayPriceCents
 * @var array $gallery
 * @var array|null $viewerLevel
 * @var array $detailCoupons
 * @var string $message
 * @var array $tagCounts
 * @var array $viewAlso
 */
?>
<section class="card row">
<?php if ($gallery): ?>
<div class="pd-gallery">
    <img class="hero" id="pd-main-img" src="<?= h($gallery[0]['image_url']) ?>" alt="<?= h($p['title']) ?>">
    <?php if (count($gallery) > 1): ?>
    <div class="pd-thumbs">
        <?php foreach ($gallery as $gi => $gimg): ?>
        <img class="pd-thumb <?= $gi === 0 ? 'pd-on' : '' ?>" src="<?= h($gimg['image_url']) ?>" data-full="<?= h($gimg['image_url']) ?>" alt="商品图<?= $gi + 1 ?>">
        <?php endforeach; ?>
    </div>
    <?php endif; ?>
</div>
<script>
(function () {
    var main = document.getElementById('pd-main-img');
    if (!main) return;
    document.querySelectorAll('.pd-thumb').forEach(function (t) {
        t.addEventListener('click', function () {
            main.src = t.getAttribute('data-full');
            document.querySelectorAll('.pd-thumb').forEach(function (x) { x.classList.remove('pd-on'); });
            t.classList.add('pd-on');
        });
    });
})();
</script>
<?php endif; ?><div class="grow"><?php if(!empty($p['shop_id'])): ?><a class="badge" style="text-decoration:none;" href="shop.php?id=<?=(int)$p['shop_id']?>" title="进入店铺主页">🏪 <?=h($p['shop_name'])?></a><?php else: ?><span class="badge">平台自营</span><?php endif; ?><?php foreach ($detailCerts as $ci): ?><span class="badge" style="background:#ecfdf5;color:#047857;">✅ <?= h($ci) ?></span><?php endforeach; ?><h2><?=h($p['title'])?></h2><?php if(!empty($_SESSION['user_id']) && $viewerLevel && (int)$viewerLevel['discount_percent']<100): ?><span class="badge" style="background:#fef9c3;color:#a16207;"><?=h($viewerLevel['name'])?>会员 <?=(int)$viewerLevel['discount_percent']?>折</span><?php endif; ?><p class="price">¥ <?=h($skus ? money(min(array_map('intval',array_column($skus,'price_cents')))) : money($displayPriceCents))?></p><?php if($flash!==null): ?><p><s class="muted">原价 ¥ <?=h($p['price'])?></s> · <strong style="color:#dc2626;">限时特价</strong> · 活动截止时间 <?=h($p['flash_end'])?></p><?php endif; ?><?php if($gb): ?><p><s class="muted">原价 ¥ <?=h($p['price'])?></s> · <strong style="color:#dc2626;">拼团价 ¥ <?=money((int)$gb['price_cents'])?></strong> · <?=(int)$gb['size']?> 人成团 · 已开 <?=(int)$gbStats[0]?> 团 / 已拼 <?=(int)$gbStats[1]?> 件 · 限购 1 件</p><?php endif; ?><?php if((int)($p['presale'] ?? 0)===1): ?><p><span class="badge" style="background:#fef3c7;color:#b45309;">预售</span> 定金 ¥ <?=h(money((int)($p['deposit_cents'] ?? 0)))?>（商品总价 ¥ <?=h($p['price'])?>）<?php if(!empty($p['presale_end_at'])): ?> · 定金支付截止 <?=h($p['presale_end_at'])?><?php endif; ?></p><?php endif; ?><p>库存 <?=(int)$buyable?> 件 · 评价 <?=(int)$stats['n']?> 条<?php if($stats['score']): ?> · <?=h($stats['score'])?> / 5 星<?php endif; ?></p><?php if($p['material']!==''): ?><p>材质：<?=h($p['material'])?></p><?php endif; ?>
<form method="post" action="cart.php"><?=csrf_field()?><input type="hidden" name="product_id" value="<?=$id?>"><input type="hidden" name="action" value="add"><?php if($skus): $noneChecked=true; ?><fieldset class="skus"><legend>选择规格</legend><?php foreach($skus as $sku): $sellable=(int)$sku['stock']>0; ?><label><input type="radio" name="sku_id" value="<?=(int)$sku['id']?>" data-image="<?=h($sku['image_url'] ?? '')?>" data-price="<?=money((int)$sku['price_cents'])?>" <?=$sellable?'':'disabled'?> <?=$sellable&&$noneChecked?'required checked':''?>><?=h($sku['sku_name'])?> · ¥ <?=money((int)$sku['price_cents'])?> · 库存 <?=(int)$sku['stock']?><?=$sellable?'':'（售罄）'?></label><?php if($sellable) $noneChecked=false; endforeach; ?></fieldset><?php endif; ?><label>购买数量 <input name="quantity" type="number" value="1" min="1" max="<?=min(999,max(1,(int)$buyable))?>" required></label><div class="actions"><?php if((int)($p['presale'] ?? 0)!==1): ?><button <?=$buyable<=0?'disabled':''?>>加入购物车</button><?php endif; ?><button formaction="checkout.php" <?=$buyable<=0?'disabled':''?>><?=((int)($p['presale'] ?? 0)===1?'立即购买（支付定金）':'立即购买')?></button></div></form>
<?php if($gb): ?><form method="post" action="checkout.php" class="inline"><?=csrf_field()?><input type="hidden" name="product_id" value="<?=$id?>"><input type="hidden" name="quantity" value="1"><input type="hidden" name="group_buy_id" value="<?=(int)$gb['id']?>"><button <?=$buyable<=0?'disabled':''?>>发起拼团 / 参与拼团</button></form><p class="muted">未登录将先跳转登录；系统自动匹配进行中的团，人满即成团发货。</p><?php endif; ?>
<form method="post" action="favorites.php" class="inline"><?=csrf_field()?><input type="hidden" name="product_id" value="<?=$id?>"><button name="action" value="add">收藏商品</button></form></div></section>
<section class="card" style="display:flex;gap:12px;flex-wrap:wrap;align-items:center;padding:10px 16px;">
    <span class="badge" style="background:#eff6ff;color:#1d4ed8;">🛡️ 七天无理由退货</span>
    <span class="badge" style="background:#eff6ff;color:#1d4ed8;">✅ 正品保障</span>
    <span class="badge" style="background:#eff6ff;color:#1d4ed8;">🚀 极速发货</span>
    <span class="badge" style="background:#eff6ff;color:#1d4ed8;">📦 48 小时演示物流签收</span>
    <span class="muted small">以上为演示环境保障口径，正式上线以平台规则为准</span>
</section>
<?php if($detailCoupons): ?>
<section class="card"><h2>领券</h2><?php if($message) echo '<p class="notice error" role="alert">'.h($message).'</p>'; ?><?php foreach($detailCoupons as $dc): ?><p><?=h($dc['title'])?> · 立减 ¥<?=money((int)$dc['discount_cents'])?><?=((int)$dc['min_spend_cents']>0?'，满 ¥'.money((int)$dc['min_spend_cents']).' 可用':'，无门槛')?><?=($dc['expire_at']?'，有效期至 '.h($dc['expire_at']):'')?><?=((int)$dc['valid_days']>0?'，领取后 '.(int)$dc['valid_days'].' 天内有效':'')?>
<?php if(!empty($_SESSION['user_id'])): ?><form class="inline" method="post"><?=csrf_field()?><input type="hidden" name="claim_coupon_id" value="<?=(int)$dc['id']?>"><button>领取</button></form>
<?php else: ?><a href="user_login.php?next=<?=rawurlencode('detail.php?id='.$id)?>">登录后领取</a><?php endif; ?></p>
<?php endforeach; ?></section>
<?php endif; ?>
<section class="card"><h2>购买者评价</h2><?php if($tagCounts): ?><p class="tag-pills"><?php foreach($tagCounts as $tc): ?><span class="tag-pill"><?=h($tc['tag'])?> <?=(int)$tc['count']?> 条</span><?php endforeach; ?></p><?php endif; ?><p class="muted"><?php if($stats['score']): ?>平均 <?=h($stats['score'])?> / 5 星 · <?php endif; ?>共 <?=(int)$stats['n']?> 条评价</p><?php if(!$reviews) echo '<p class="muted">暂无评价，确认收货后可分享购买体验。</p>'; foreach($reviews as $review): ?><article><strong><?=h(mb_substr($review['username'],0,1))?>*** · <?=(int)$review['rating']?> 星</strong><p class="product-copy"><?=h($review['content'])?></p><?php foreach($reviewImages[(int)$review['id']] ?? [] as $im): ?><img class="thumb" src="<?=h($im['image_url'])?>" alt="评价晒图"><?php endforeach; ?><?php if($review['reply_content']): ?><p class="notice">商家回复：<?=h($review['reply_content'])?> <small><?=h($review['replied_at'])?></small></p><?php endif; ?><?php foreach($followups[(int)$review['id']] ?? [] as $fu): ?><div style="margin-left:24px;border-left:3px solid #e2e8f0;padding-left:12px;"><strong>追评</strong><p class="product-copy"><?=h($fu['content'])?></p><small><?=h($fu['created_at'])?></small></div><?php endforeach; ?><small><?=h($review['created_at'])?></small><hr class="divider"></article><?php endforeach; if($stats['n']>30) echo '<p class="muted">当前展示最新 30 条评价。</p>'; ?></section><section class="card"><h2>商品介绍</h2><div class="product-copy"><?=h($p['detail'] ?: '暂无详细介绍')?></div></section>

<?php if($skus): ?><script>
(function () {
    var hero = document.querySelector('img.hero');
    var price = document.querySelector('p.price');
    function apply(radio) {
        if (!radio) return;
        var image = radio.getAttribute('data-image');
        if (hero && image) hero.src = image;
        if (price) {
            var value = radio.getAttribute('data-price');
            if (value) price.textContent = '¥ ' + value;
        }
    }
    document.querySelectorAll('input[name="sku_id"]').forEach(function (radio) {
        radio.addEventListener('change', function () { if (radio.checked) apply(radio); });
    });
    apply(document.querySelector('input[name="sku_id"]:checked'));
})();
</script>
<?php endif; ?>

<?php if ($viewAlso): ?>
<section class="card">
    <h3>👀 看了又看</h3>
    <div class="grid">
        <?php foreach ($viewAlso as $va): ?>
        <article class="card">
            <a href="detail.php?id=<?=(int)$va['id'] ?>">
                <?php if (!empty($va['image_url']) && file_exists($va['image_url'])): ?>
                    <img class="thumb" style="width:100%;height:130px;" loading="lazy" src="<?= h($va['image_url']) ?>" alt="<?= h($va['title']) ?>">
                <?php else: ?>
                    <span class="thumb" style="display:inline-flex;width:100%;height:130px;align-items:center;justify-content:center;font-size:2.2rem;">📦</span>
                <?php endif; ?>
            </a>
            <h3 style="margin-top:8px;font-size:.9rem;"><a href="detail.php?id=<?=(int)$va['id'] ?>"><?= h($va['title']) ?></a></h3>
            <div class="price">￥<?= h(number_format((float)$va['price'], 2)) ?></div>
        </article>
        <?php endforeach; ?>
    </div>
</section>
<?php endif; ?>
