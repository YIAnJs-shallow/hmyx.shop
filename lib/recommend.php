<?php
// 后台推荐位（自 lib/shop.php 拆出，逻辑逐字未改）


function admin_set_recommendation($slot, $productId) {
    if (!isset(home_recommend_slots()[$slot])) throw new DomainException('无效的推荐楼位');
    $product = one("SELECT id FROM products p WHERE p.id=? AND p.status=1 AND p.audit_status='approved' AND (p.shop_id IS NULL OR EXISTS (SELECT 1 FROM shops s WHERE s.id=p.shop_id AND s.status=1))", [(int)$productId]);
    if (!$product) throw new DomainException('仅可推荐在售且审核通过的商品');
    $exists = one('SELECT id FROM home_recommendations WHERE slot=? AND product_id=?', [$slot, (int)$productId]);
    if ($exists) throw new DomainException('该商品已在此楼位');
    $maxSort = one('SELECT COALESCE(MAX(sort), 0) AS m FROM home_recommendations WHERE slot=?', [$slot]);
    query('INSERT INTO home_recommendations(slot,product_id,sort) VALUES(?,?,?)', [$slot, (int)$productId, (int)$maxSort['m'] + 1]);
    return (int)$GLOBALS['conn']->insert_id;
}


function admin_remove_recommendation($id) {
    $stmt = query('DELETE FROM home_recommendations WHERE id=?', [(int)$id]);
    if ($stmt->affected_rows !== 1) throw new DomainException('该推荐不存在或已移除');
    return true;
}


// 上移/下移：与相邻行交换 sort（同楼位内），已是边界时抛出提示
function admin_move_recommendation($id, $dir) {
    if (!in_array($dir, ['up', 'down'], true)) throw new DomainException('无效的移动方向');
    $row = one('SELECT * FROM home_recommendations WHERE id=? FOR UPDATE', [(int)$id]);
    if (!$row) throw new DomainException('该推荐不存在');
    $cmp = $dir === 'up' ? '<' : '>';
    $order = $dir === 'up' ? 'DESC' : 'ASC';
    $neighbor = one("SELECT * FROM home_recommendations WHERE slot=? AND (sort $cmp ? OR (sort = ? AND id $cmp ?)) ORDER BY sort $order, id $order LIMIT 1", [$row['slot'], (int)$row['sort'], (int)$row['sort'], (int)$row['id']]);
    if (!$neighbor) throw new DomainException($dir === 'up' ? '已在楼位顶部' : '已在楼位底部');
    query('UPDATE home_recommendations SET sort=? WHERE id=?', [(int)$neighbor['sort'], (int)$row['id']]);
    query('UPDATE home_recommendations SET sort=? WHERE id=?', [(int)$row['sort'], (int)$neighbor['id']]);
    return true;
}
