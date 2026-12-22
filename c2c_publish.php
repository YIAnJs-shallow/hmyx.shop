<?php
// 发布闲置：写入 c2c_items，费率按品类规则快照（之后后台调价不影响已发布商品）
require_once __DIR__.'/lib/c2c.php';
$userId = uid();
$rules = c2c_rules();
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        $title = trim((string)($_POST['title'] ?? ''));
        $desc = trim((string)($_POST['description'] ?? ''));
        $tier = (string)($_POST['category_tier'] ?? 'daily');
        $cond = (string)($_POST['condition_level'] ?? 'used');
        if (mb_strlen($title) < 4 || mb_strlen($title) > 60) throw new DomainException('标题 4~60 个字，写清品牌型号更容易卖');
        if (mb_strlen($desc) < 10) throw new DomainException('描述至少 10 个字：成色、购买时间、瑕疵都写上');
        if (!isset($rules[$tier])) throw new DomainException('请选择商品品类');
        if (!in_array($cond, ['new','like_new','used'], true)) $cond = 'used';
        $priceCents = cents((string)($_POST['price'] ?? ''));
        if ($priceCents < 100) throw new DomainException('价格不能低于 1 元');
        if ($priceCents > 99999999) throw new DomainException('价格过高');
        $rule = $rules[$tier];
        $deposit = c2c_bp($priceCents, (int)$rule['deposit_bp']);
        $image = '';
        if (!empty($_FILES['image']) && ($_FILES['image']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            $image = save_image_upload($_FILES['image'], 'c2c');
        }
        query('INSERT INTO c2c_items(seller_id,title,description,category_tier,condition_level,price_cents,deposit_bp,commission_bp,image_path) VALUES(?,?,?,?,?,?,?,?,?)',
            [$userId, $title, $desc, $tier, $cond, $priceCents, (int)$rule['deposit_bp'], (int)$rule['commission_bp'], $image]);
        $need = c2c_deposit_for($priceCents, $tier);
        $msg = '发布成功，已上架闲置集市';
        if (c2c_balance($userId) < $need) $msg .= '；注意：你的保证金 ¥'.money(c2c_balance($userId)).' 低于本商品需冻结的 ¥'.money($need).'，补足前买家无法下单';
        redirect_to('index.php', $msg);
    } catch (DomainException $e) {
        $_SESSION['notice'] = $e->getMessage();
    }
}
page_start('发布闲置');
$balance = c2c_balance($userId);
?>
<section class="card">
<p class="muted">发布免费。下单时平台会从你的保证金里冻结 <b>商品价 × 品类比例</b>（<b>50 元以内的小东西免保证金</b>），确认收货后自动释放；买家付款也先进担保，双方都不吃亏。面交成交佣金只收 0.5%。</p>
<p>我的可用保证金：<b class="price">¥ <?=h(money($balance))?></b> · <a href="c2c_deposit.php">去充值 / 看流水</a></p>
<form method="post" enctype="multipart/form-data"><?=csrf_field()?>
    <p><label>标题<br><input name="title" maxlength="60" required value="<?=h($_POST['title'] ?? '')?>" placeholder="例如：iPad 9 代 64G 深空灰 电池 95%"></label></p>
    <p><label>描述<br><textarea name="description" rows="5" required placeholder="购买时间、使用情况、有无磕碰、配件是否齐全"><?=h($_POST['description'] ?? '')?></textarea></label></p>
    <div class="row">
        <p class="grow"><label>品类<br><select name="category_tier" id="c2c-tier">
            <?php foreach ($rules as $code=>$r): ?>
            <option value="<?=h($code)?>" data-dep="<?=(int)$r['deposit_bp']?>" data-fee="<?=(int)$r['commission_bp']?>" data-free="<?=(int)$r['deposit_free_below_cents']?>" data-meet="<?=(int)$r['commission_bp_meet']?>" <?=(($_POST['category_tier'] ?? 'daily')===$code)?'selected':''?>><?=h($r['label'])?>（佣金 <?=h(rtrim(rtrim(number_format($r['commission_bp']/100,2,'.',''),'0'),'.'))?>% · 保证金 <?=h(rtrim(rtrim(number_format($r['deposit_bp']/100,2,'.',''),'0'),'.'))?>%）</option>
            <?php endforeach; ?>
        </select></label></p>
        <p class="grow"><label>成色<br><select name="condition_level">
            <option value="new">全新未拆</option><option value="like_new">几乎全新</option><option value="used" selected>有使用痕迹</option>
        </select></label></p>
    </div>
    <div class="row">
        <p class="grow"><label>价格（元）<br><input name="price" id="c2c-price" required inputmode="decimal" value="<?=h($_POST['price'] ?? '')?>" placeholder="99.00"></label></p>
        <p class="grow"><label>主图（可选，5MB 内）<br><input type="file" name="image" accept="image/*"></label></p>
    </div>
    <p class="notice" id="c2c-preview">填写价格后这里显示：需冻结保证金 / 平台佣金 / 你到手多少</p>
    <p class="muted c2c-small">禁售：枪支弹药、管制刀具、药品、活体动物、证件票据、盗版制品、文物；违规直接下架并扣保证金。</p>
    <button class="button">发布上架</button>
</form>
</section>
<script>
(function(){
  var price=document.getElementById('c2c-price'), tier=document.getElementById('c2c-tier'), out=document.getElementById('c2c-preview');
  function fmt(n){ return (n/100).toFixed(2); }
  function calc(){
    var cents=Math.round(parseFloat(price.value||'0')*100);
    if(!cents||cents<=0){ out.textContent='填写价格后这里显示：需冻结保证金 / 平台佣金 / 你到手多少'; return; }
    var opt=tier.options[tier.selectedIndex], free=parseInt(opt.dataset.free||'5000',10);
    var dep=cents<=free?0:Math.round(cents*opt.dataset.dep/10000), fee=Math.round(cents*opt.dataset.fee/10000);
    var meet=Math.round(cents*parseInt(opt.dataset.meet||'50',10)/10000);
    out.textContent='需冻结保证金 '+(dep===0?'¥0.00（低值免保证金）':'¥'+fmt(dep))+' · 平台佣金 ¥'+fmt(fee)+'（面交成交只收 ¥'+fmt(meet)+'） · 你到手 ¥'+fmt(cents-fee);
  }
  price.addEventListener('input',calc); tier.addEventListener('change',calc); calc();
})();
</script>
<?php page_end();
