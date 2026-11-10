<?php
// 通用工具（自 lib/shop.php 拆出，逻辑逐字未改）


// 店铺资质背书：商户自填串拆为徽章数组（顿号/逗号/分号分隔），空返回 []
function shop_cert_list($shopRow) {
    $raw = trim((string)($shopRow['certifications'] ?? ''));
    if ($raw === '') return [];
    $out = [];
    foreach (preg_split('/[、，,;；]+/u', $raw) as $c) {
        $c = trim($c);
        if ($c !== '' && mb_strlen($c) <= 60 && !in_array($c, $out, true)) $out[] = $c;
    }
    return array_slice($out, 0, 8);
}


function uid() {
    if (empty($_SESSION['user_id'])) login_redirect(current_page_url());
    return (int)$_SESSION['user_id'];
}


function redirect_to($url, $message = '') {
    if ($message !== '') $_SESSION['notice'] = $message;
    header('Location: '.$url, true, 303); exit;
}


function cents($value) {
    if (!preg_match('/^\d{1,8}(?:\.\d{1,2})?$/D', (string)$value)) throw new DomainException('商品价格无效');
    $parts = explode('.', (string)$value);
    return (int)$parts[0] * 100 + (int)str_pad($parts[1] ?? '', 2, '0');
}


function money($cents) { return sprintf('%d.%02d', intdiv($cents, 100), $cents % 100); }


function quantity($value) {
    $n = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 999]]);
    if ($n === false) throw new DomainException('购买数量必须为 1 至 999 的整数');
    return $n;
}


function status_name($status) {
    return ['pending'=>'待付款','paid'=>'待发货','shipped'=>'已发货','completed'=>'已完成','cancelled'=>'已取消'][$status] ?? $status;
}


function after_sale_status_name($status) {
    return ['pending'=>'待商家处理','approved'=>'商家已同意，请寄回商品','rejected'=>'商家已拒绝','received'=>'商家已收货，待支付渠道退款','refunded'=>'退货退款已完成'][$status] ?? $status;
}


// ===== 消息中心：站内通知写入（失败仅记日志，不影响主流程） =====
function notify($userId, $type, $title, $body, $link = '') {
    try {
        query('INSERT INTO user_notifications(user_id,type,title,body,link) VALUES(?,?,?,?,?)',
            [(int)$userId, $type, mb_substr($title, 0, 100), mb_substr($body, 0, 255), (string)$link]);
    } catch (Throwable $e) { error_log('notify failed: '.$e->getMessage()); }
}


// ===== 收藏商品降价提醒：改价后对收藏该商品的所有用户各发一条站内通知（须在改价事务内调用，一次降价一轮） =====
function notify_price_drop(array $product, $newPriceCents) {
    $oldCents = (int)round((float)$product['price'] * 100);
    $newCents = (int)$newPriceCents;
    if ($newCents <= 0 || $newCents >= $oldCents) return 0;
    $body = '你收藏的《'.$product['title'].'》降价了：原价 '.money($oldCents).' 元 → 现价 '.money($newCents).' 元';
    $link = 'detail.php?id='.(int)$product['id'];
    $count = 0;
    foreach (rows('SELECT user_id FROM favorites WHERE product_id=?', [(int)$product['id']]) as $f) {
        notify((int)$f['user_id'], 'price', '收藏商品降价', $body, $link);
        $count++;
    }
    return $count;
}
