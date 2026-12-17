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
    // 账号被平台禁用或已删除：当次请求即清登录态并跳登录页（后台 user_detail.php 可解禁）
    static $account_status = null;
    if ($account_status === null) {
        $row = one('SELECT status FROM users WHERE id=?', [(int)$_SESSION['user_id']]);
        $account_status = $row ? ($row['status'] ?? 'active') : 'deleted';
    }
    if ($account_status !== 'active') {
        $message = $account_status === 'deleted' ? '账号不存在，请重新登录' : '账号已被平台禁用，请联系客服';
        unset($_SESSION['user_id'], $_SESSION['username'], $_SESSION['role']);
        $_SESSION['notice'] = $message;
        login_redirect('user_login.php');
    }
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
    return ['pending'=>'待商家处理','approved'=>'商家已同意，请寄回商品','rejected'=>'商家已拒绝','received'=>'商家已收货，待支付渠道退款','refunding'=>'渠道退款处理中','refund_failed'=>'渠道退款失败，可重试','refunded'=>'退货退款已完成'][$status] ?? $status;
}


// ===== 模糊检索参数（2026-12-17 P2-2）=====
// 现状：全站检索走 LIKE '%关键词%'，前缀通配无法命中 B-tree 索引，等价于一次覆盖扫描
// （20 万行实测：单列 41ms / 双列 58ms；同样数据用前缀 LIKE 'x%' 走索引仅 0.9ms）。
// 当前商品量级（几十行）远未到瓶颈，故维持 LIKE 方案不改表结构，只做两件低成本收紧：
// 1) 统一转义 % _ \，避免用户输入单个 % 变成“全表命中”；2) 统一截断长度，避免超长串拖慢扫描。
if (!function_exists('like_keyword')) {
    function like_keyword($raw, $maxLength = 50) {
        $s = trim((string)$raw);
        if ($s === '') return '';
        return mb_substr($s, 0, $maxLength, 'UTF-8');
    }
}
// 生成 "%关键词%" 参数：通配符转义后交给 LIKE，用户输入的 % 只按字面匹配
if (!function_exists('like_contains')) {
    function like_contains($raw, $maxLength = 50) {
        $s = like_keyword($raw, $maxLength);
        return $s === '' ? '%' : '%' . addcslashes($s, "%_\\") . '%';
    }
}

// ===== 消息中心：站内通知写入（失败仅记日志，不影响主流程） =====
function notify($userId, $type, $title, $body, $link = '') {
    try {
        query('INSERT INTO user_notifications(user_id,type,title,body,link) VALUES(?,?,?,?,?)',
            [(int)$userId, $type, mb_substr($title, 0, 100), mb_substr($body, 0, 255), (string)$link]);
    } catch (Throwable $e) { error_log('notify failed: '.$e->getMessage()); }
}

// ===== 商户侧通知：按店铺归属推给店主（shop_id 为 0/空 = 平台自营，静默跳过） =====
function notify_shop_owner($shopId, $type, $title, $body, $link = '') {
    $shopId = (int)$shopId;
    if ($shopId <= 0) return false;
    try {
        $row = one('SELECT user_id FROM shops WHERE id=?', [$shopId]);
        if (!$row || (int)$row['user_id'] <= 0) return false;
        notify((int)$row['user_id'], $type, $title, $body, $link);
        return true;
    } catch (Throwable $e) { error_log('notify_shop_owner failed: '.$e->getMessage()); return false; }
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
