<?php
require_once __DIR__.'/lib/shop.php';
require_once __DIR__.'/lib/coupon.php';
require_once __DIR__.'/lib/view.php';
$id=(int)($_GET['id'] ?? $_GET['product_id'] ?? 0);
// 领券提交：登录用户一键领取（复用 coupon_claim，幂等+唯一键防重）；未登录跳登录页带回跳
$message='';
if ($_SERVER['REQUEST_METHOD']==='POST' && isset($_POST['claim_coupon_id'])) {
    if (empty($_SESSION['user_id'])) login_redirect(current_page_url());
    try {
        $_SESSION['notice']=coupon_claim((int)$_SESSION['user_id'],(int)$_POST['claim_coupon_id']);
        redirect_to('detail.php?id='.$id);
    } catch (Throwable $e) {
        if (!($e instanceof DomainException)) error_log($e);
        $message=$e instanceof DomainException?$e->getMessage():'领取失败，请稍后重试';
    }
}
$p=one("SELECT p.*,s.shop_name FROM products p LEFT JOIN shops s ON s.id=p.shop_id WHERE p.id=? AND p.status=1 AND p.audit_status='approved' AND (p.shop_id IS NULL OR s.status=1)",[$id]);
if(!$p) { http_response_code(404); page_start('商品不存在或已下架'); page_end(); return; }
// 浏览足迹：登录用户访问详情页成功时记录（未登录不写入）
record_browsing((int)($_SESSION['user_id'] ?? 0), $id);
$reviews=rows('SELECT r.*,u.username FROM reviews r JOIN users u ON u.id=r.user_id WHERE r.product_id=? AND r.parent_id IS NULL ORDER BY r.id DESC LIMIT 30',[$id]);
// ===== E-v2：客服入口与资质背书数据 =====
$detailShop = $p['shop_id'] ? one('SELECT * FROM shops WHERE id=? AND status=1', [(int)$p['shop_id']]) : null;
$detailCerts = $detailShop ? shop_cert_list($detailShop) : [];
// 客服入口已收敛到店铺主页（功能冻结），详情页不再计算会话未读
// 追评与晒图统计只针对当前展示的首评（评分均值不含 rating 固定为 0 的追评）
$stats=one('SELECT COUNT(*) AS n,ROUND(AVG(rating),1) AS score FROM reviews WHERE product_id=? AND parent_id IS NULL',[$id]);
$followups=[]; $reviewImages=[];
if($reviews) { $reviewIds=implode(',',array_map('intval',array_column($reviews,'id')));
    foreach(rows("SELECT * FROM reviews WHERE parent_id IN ($reviewIds) ORDER BY id") as $f) $followups[(int)$f['parent_id']][]=$f;
    foreach(rows("SELECT * FROM review_images WHERE review_id IN ($reviewIds) ORDER BY id") as $im) $reviewImages[(int)$im['review_id']][]=$im;
}
$skus=rows('SELECT * FROM product_skus WHERE product_id=? AND status=1 ORDER BY id',[$id]);
$buyable=$skus ? array_sum(array_column($skus,'stock')) : (int)$p['stock'];
// 限时特价：仅默认规格商品参与（SKU 价格以规格为准）；拼团活动同样仅无规格商品，团购价优先于特价展示（结算价同样以团购价覆盖）
$gb=$skus ? null : group_buy_active($id);
$flash=($skus || $gb) ? null : flash_price_cents($p);
$gbStats=$gb ? group_buy_stats((int)$gb['id']) : [0, 0];
$displayPriceCents=$gb ? (int)$gb['price_cents'] : ($flash!==null ? $flash : (int)round((float)$p['price']*100));
$gallery = array_merge(
    $p['image_url'] ? [['id' => 0, 'image_url' => $p['image_url']]] : [],
    product_images_list($id)
);
$viewerLevel = null;
if(!empty($_SESSION['user_id'])) {
    $viewerLevel=one('SELECT l.name,l.discount_percent FROM users u JOIN user_levels l ON l.id=u.level_id WHERE u.id=?',[(int)$_SESSION['user_id']]);
}
// 领券区块：展示本商品可用券（全场 + 指定本商品），不含其他商品的指定券与新人券（新人券注册时自动发放）
$detailCoupons=rows("SELECT c.* FROM coupons c
    WHERE c.active=1 AND c.is_newuser=0 AND (c.expire_at IS NULL OR c.expire_at>NOW())
      AND c.claimed_count<c.total_count
      AND (c.scope='all' OR (c.scope='product' AND c.product_id=?))
      AND NOT EXISTS (SELECT 1 FROM user_coupons uc WHERE uc.coupon_id=c.id AND uc.user_id=?)
    ORDER BY c.discount_cents DESC",[$id,(int)($_SESSION['user_id'] ?? 0)]);
$tagCounts=review_tag_counts($id);
$viewAlso = view_also_items($id, (int)$p['category_id'], (int)($_SESSION['user_id'] ?? 0));
page_start($p['title']);
echo view_render('detail', [
    'id' => $id,
    'p' => $p,
    'reviews' => $reviews,
    'detailShop' => $detailShop,
    'detailCerts' => $detailCerts,
    'stats' => $stats,
    'followups' => $followups,
    'reviewImages' => $reviewImages,
    'skus' => $skus,
    'buyable' => $buyable,
    'gb' => $gb,
    'flash' => $flash,
    'gbStats' => $gbStats,
    'displayPriceCents' => $displayPriceCents,
    'gallery' => $gallery,
    'viewerLevel' => $viewerLevel,
    'detailCoupons' => $detailCoupons,
    'message' => $message,
    'tagCounts' => $tagCounts,
    'viewAlso' => $viewAlso
]);
page_end();
