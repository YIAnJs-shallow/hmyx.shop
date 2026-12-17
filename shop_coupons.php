<?php
// 商户优惠券管理：本店券的创建、停用与领取/核销统计。平台券仍由后台 admin/coupons.php 管理。
require_once __DIR__.'/lib/shop.php';
require_once __DIR__.'/lib/coupon.php';
$userId=uid();
if (($_SESSION['role'] ?? '')!=='merchant') { http_response_code(403); exit('仅商家可管理店铺优惠券。'); }
$shop=one('SELECT id, shop_name FROM shops WHERE user_id=? AND status=1',[$userId]);
if(!$shop) { http_response_code(403); exit('未找到有效店铺，无法管理优惠券。'); }
$shopId=(int)$shop['id'];
$error='';
if ($_SERVER['REQUEST_METHOD']==='POST') {
    csrf_check();
    try {
        $action=$_POST['action'] ?? '';
        if ($action==='create') {
            // datetime-local 提交格式 2026-12-31T23:59，转换成 admin_create_coupon 要求的 Y-m-d H:i:s
            $expire=trim((string)($_POST['expire_at'] ?? ''));
            if ($expire!=='') {
                $expire=str_replace('T',' ',$expire);
                if (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/D',$expire)) $expire.=':00';
            }
            if (!preg_match('/^\d{1,6}(?:\.\d{1,2})?$/D', (string)($_POST['discount_yuan'] ?? ''))) throw new DomainException('立减金额格式不正确（最多两位小数）');
            if (!preg_match('/^\d{1,6}(?:\.\d{1,2})?$/D', (string)($_POST['min_spend_yuan'] ?? ''))) throw new DomainException('最低消费格式不正确（最多两位小数）');
            admin_create_coupon(
                $_POST['title'] ?? '',
                cents((string)($_POST['discount_yuan'] ?? '0')),
                cents((string)($_POST['min_spend_yuan'] ?? '0')),
                (int)($_POST['total_count'] ?? 0),
                0,
                $expire,
                'all',
                0,
                trim((string)($_POST['valid_days'] ?? '')) === '' ? null : (int)$_POST['valid_days'],
                $shopId
            );
            redirect_to('shop_coupons.php','优惠券已创建，买家可在「我的优惠券」页领取');
        } elseif ($action==='toggle') {
            $id=(int)($_POST['id'] ?? 0);
            if (!one('SELECT id FROM coupons WHERE id=? AND shop_id=?',[$id,$shopId])) throw new DomainException('券不存在或不属于本店');
            query('UPDATE coupons SET active = 1 - active WHERE id=? AND shop_id=?',[$id,$shopId]);
            redirect_to('shop_coupons.php','优惠券状态已切换');
        } else {
            throw new DomainException('未知操作');
        }
    } catch (DomainException $e) { $error=$e->getMessage(); }
}
$coupons=rows("SELECT c.*,
        (SELECT COUNT(*) FROM user_coupons uc WHERE uc.coupon_id=c.id) AS claimed,
        (SELECT COUNT(*) FROM user_coupons uc WHERE uc.coupon_id=c.id AND uc.status='used') AS used_count
    FROM coupons c WHERE c.shop_id=? ORDER BY c.id DESC",[$shopId]);
page_start('店铺优惠券');
?>
<p><a href="product_list.php">返回商品管理</a> · <a href="shop_dashboard.php">经营看板</a> · <?=h($shop['shop_name'])?> 的自有优惠券</p>
<?php if ($error): ?><p class="notice error" role="alert"><?=h($error)?></p><?php endif; ?>
<section class="card"><h2>新建店铺券</h2>
<p class="muted">店铺券只能用于本店商品：单店下单时可用，多店合并结算时仅平台券可选。</p>
<form method="post" class="grid">
<?=csrf_field()?>
<input type="hidden" name="action" value="create">
<label>券标题 <input name="title" maxlength="100" required placeholder="如：外星仔加速器 满100减15"></label>
<label>立减（元） <input name="discount_yuan" type="number" step="0.01" min="0.01" max="999999" required></label>
<label>最低消费（元） <input name="min_spend_yuan" type="number" step="0.01" min="0" max="999999" value="0" required></label>
<label>发放总量 <input name="total_count" type="number" min="1" max="1000000" required value="100"></label>
<label>截止时间（可留空） <input name="expire_at" type="datetime-local"></label>
<label>领取后有效天数（可留空） <input name="valid_days" type="number" min="1" max="3650"></label>
<button name="submit" value="1">创建优惠券</button>
</form>
</section>
<section class="card"><h2>本店优惠券</h2>
<?php if (!$coupons): ?><p class="muted">还没有店铺券，先用上面的表单建一张试试。</p><?php else: ?>
<table>
<tr><th>标题</th><th>立减</th><th>门槛</th><th>已领/总量</th><th>已核销</th><th>截止</th><th>状态</th><th>操作</th></tr>
<?php foreach ($coupons as $c): ?>
<tr>
<td><?=h($c['title'])?></td>
<td>¥<?=money((int)$c['discount_cents'])?></td>
<td><?=((int)$c['min_spend_cents']>0?'满 ¥'.money((int)$c['min_spend_cents']):'无门槛')?></td>
<td><?=(int)$c['claimed']?> / <?=(int)$c['total_count']?></td>
<td><?=(int)$c['used_count']?></td>
<td><?=($c['expire_at']?h($c['expire_at']):'长期')?></td>
<td><?=((int)$c['active']===1?'发放中':'已停用')?></td>
<td><form method="post" class="inline"><?=csrf_field()?><input type="hidden" name="action" value="toggle"><input type="hidden" name="id" value="<?=(int)$c['id']?>"><button><?=((int)$c['active']===1?'停用':'恢复')?></button></form></td>
</tr>
<?php endforeach; ?>
</table>
<?php endif; ?>
</section>
<?php page_end(); ?>
