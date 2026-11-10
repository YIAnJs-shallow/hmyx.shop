<?php
// 店铺聊天（自 lib/shop.php 拆出，逻辑逐字未改）


// 会话消息列表（双方共用，$afterId 供轮询增量拉取）；表缺失降级为空数组
function shop_chat_list($shopId, $userId, $afterId = 0, $limit = 100) {
    try {
        return rows('SELECT sc.id, sc.sender_role, sc.product_id, sc.content, sc.created_at, p.title AS product_title
            FROM shop_chats sc LEFT JOIN products p ON p.id = sc.product_id
            WHERE sc.shop_id=? AND sc.user_id=? AND sc.id > ? ORDER BY sc.id LIMIT ' . (int)$limit, [(int)$shopId, (int)$userId, (int)$afterId]);
    } catch (Throwable $e) {
        error_log('shop chat degraded: ' . $e->getMessage());
        return [];
    }
}


// 发送消息：$threadUserId 恒为线程归属买家（thread=(shop_id,user_id)）；买家侧限流；商品上下文须真实存在
function shop_chat_send($shopId, $threadUserId, $role, $content, $productId = null) {
    $content = trim((string)$content);
    if (mb_strlen($content) < 2 || mb_strlen($content) > SHOP_CHAT_MAX) throw new DomainException('消息须为 2 至 500 字');
    if (!in_array($role, ['buyer', 'merchant'], true)) throw new DomainException('身份无效');
    if ((int)$threadUserId <= 0) throw new DomainException('会话对象无效');
    if ($role === 'buyer') {
        if (!rate_limit_ok('chat-id:' . (int)$threadUserId, SHOP_CHAT_BUYER_MAX, SHOP_CHAT_WINDOW)) throw new DomainException('发送太频繁，请稍后再试');
        if (!one('SELECT id FROM shops WHERE id=? AND status=1', [(int)$shopId])) throw new DomainException('店铺不存在或已关闭');
        rate_limit_hit('chat-id:' . (int)$threadUserId, SHOP_CHAT_BUYER_MAX, SHOP_CHAT_WINDOW);
    }
    if ($productId !== null && (int)$productId > 0) {
        if (!one('SELECT id FROM products WHERE id=?', [(int)$productId])) throw new DomainException('引用的商品不存在');
        $productId = (int)$productId;
    } else {
        $productId = null;
    }
    query("INSERT INTO shop_chats (shop_id, user_id, sender_role, product_id, content) VALUES (?,?,?,?,?)", [(int)$shopId, (int)$threadUserId, $role, $productId, $content]);
}


// 打开会话即标记对方消息为已读
function shop_chat_mark_read($shopId, $userId, $role) {
    try { return shop_chat_mark_read_unsafe($shopId, $userId, $role); } catch (Throwable $e) { error_log('shop chat mark read degraded: ' . $e->getMessage()); return; }
}


function shop_chat_mark_read_unsafe($shopId, $userId, $role) {
    if ($role === 'buyer') query('UPDATE shop_chats SET read_by_buyer=1 WHERE shop_id=? AND user_id=? AND sender_role="merchant" AND read_by_buyer=0', [(int)$shopId, (int)$userId]);
    else query('UPDATE shop_chats SET read_by_merchant=1 WHERE shop_id=? AND user_id=? AND sender_role="buyer" AND read_by_merchant=0', [(int)$shopId, (int)$userId]);
}


// 买家未读总数（跨全部会话，导航红点口径）；表缺失降级为 0
function shop_chat_unread_user($userId) {
    try {
        return (int)one('SELECT COUNT(*) AS c FROM shop_chats WHERE user_id=? AND sender_role="merchant" AND read_by_buyer=0', [(int)$userId])['c'];
    } catch (Throwable $e) { error_log('shop chat unread degraded: ' . $e->getMessage()); return 0; }
}


// 商户未读总数（本店全部买家会话）
function shop_chat_unread_merchant($shopId) {
    try {
        return (int)one('SELECT COUNT(*) AS c FROM shop_chats WHERE shop_id=? AND sender_role="buyer" AND read_by_merchant=0', [(int)$shopId])['c'];
    } catch (Throwable $e) { error_log('shop chat unread degraded: ' . $e->getMessage()); return 0; }
}


// 商户会话线程列表（含买家昵称、最后一条、未读数）
function shop_chat_threads_merchant($shopId, $limit = 30) {
    try {
        return rows('SELECT sc.user_id, u.username, MAX(sc.id) AS last_id, MAX(sc.created_at) AS last_at,
            (SELECT COUNT(*) FROM shop_chats x WHERE x.shop_id=sc.shop_id AND x.user_id=sc.user_id AND x.sender_role="buyer" AND x.read_by_merchant=0) AS unread,
            (SELECT content FROM shop_chats y WHERE y.shop_id=sc.shop_id AND y.user_id=sc.user_id ORDER BY y.id DESC LIMIT 1) AS last_content
            FROM shop_chats sc JOIN users u ON u.id = sc.user_id
            WHERE sc.shop_id=? GROUP BY sc.user_id, u.username ORDER BY last_id DESC LIMIT ' . (int)$limit, [(int)$shopId]);
    } catch (Throwable $e) { error_log('shop chat threads degraded: ' . $e->getMessage()); return []; }
}


// 会话线程未读数（详情页"联系客服"按钮"N 条未读"口径）
function shop_chat_thread_unread($shopId, $userId) {
    try {
        return (int)one('SELECT COUNT(*) AS c FROM shop_chats WHERE shop_id=? AND user_id=? AND sender_role="merchant" AND read_by_buyer=0', [(int)$shopId, (int)$userId])['c'];
    } catch (Throwable $e) { error_log('shop chat thread unread degraded: ' . $e->getMessage()); return 0; }
}
