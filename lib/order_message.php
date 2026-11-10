<?php
// 订单留言（自 lib/shop.php 拆出，逻辑逐字未改）


// ===== 订单留言：复用 change_order 的 $owner / $manager 判定思路 =====
function order_message_role($order, $actor) {
    if ($actor > 0) {
        if ((int)$order['user_id'] === $actor) return 'buyer';
        if (can_manage_order($order, $actor)) return 'merchant';
        return null;
    }
    // 管理员仅限后台上下文且具备订单查看权限
    if (defined('ADMIN_ORDER_CONTEXT') && ADMIN_ORDER_CONTEXT && function_exists('is_admin_logged_in') && is_admin_logged_in() && empty($_SESSION['admin']['must_change_password']) && admin_has_permission('order.view')) return 'admin';
    return null;
}


function order_message_read_column($role) {
    $columns = ['buyer'=>'read_by_buyer','merchant'=>'read_by_merchant','admin'=>'read_by_admin'];
    return $columns[$role] ?? null;
}


function send_order_message($id, $actor, $content) {
    $order = one('SELECT * FROM orders WHERE id=?', [$id]);
    if (!$order) throw new DomainException('订单不存在');
    $role = order_message_role($order, $actor);
    if ($role === null) throw new DomainException('无权在该订单留言');
    $content = trim((string)$content);
    $length = mb_strlen($content);
    if ($length < 2 || $length > 500) throw new DomainException('留言内容需为 2 至 500 个字符');
    $senderId = $actor > 0 ? $actor : (int)($_SESSION['admin']['id'] ?? 0);
    query('INSERT INTO order_messages(order_id,sender_role,sender_id,content) VALUES(?,?,?,?)', [$id, $role, $senderId, $content]);
    // 消息中心联动：买家留言通知商户，商户/管理员留言通知买家
    if ($role === 'buyer' && !empty($order['shop_id'])) {
        $shopOwner = one('SELECT user_id FROM shops WHERE id=?', [(int)$order['shop_id']]);
        if ($shopOwner) notify((int)$shopOwner['user_id'], 'message', '您收到一条新的订单留言', '订单 '.$order['order_no'].' 买家留言：'.$content, 'order_messages.php?order_id='.(int)$id);
    } elseif ($role === 'merchant' || $role === 'admin') {
        notify((int)$order['user_id'], 'message', $role === 'merchant' ? '商家回复了您的订单留言' : '平台回复了您的订单留言', '订单 '.$order['order_no'].' 回复：'.$content, 'order_messages.php?order_id='.(int)$id);
    }
    return (int)$GLOBALS['conn']->insert_id;
}


function order_message_unread_counts(array $orderIds, $role) {
    if (!$orderIds) return [];
    $column = order_message_read_column($role);
    if ($column === null) return [];
    $ids = implode(',', array_map('intval', $orderIds));
    $counts = [];
    foreach (rows("SELECT order_id, COUNT(*) AS n FROM order_messages WHERE order_id IN ($ids) AND sender_role<>? AND $column=0 GROUP BY order_id", [$role]) as $row) {
        $counts[(int)$row['order_id']] = (int)$row['n'];
    }
    return $counts;
}


function order_message_mark_read($id, $role) {
    $column = order_message_read_column($role);
    if ($column === null) return;
    query("UPDATE order_messages SET $column=1 WHERE order_id=? AND sender_role<>? AND $column=0", [$id, $role]);
}
