<?php
// 秒杀（自 lib/shop.php 拆出，逻辑逐字未改）


// ===== 首页改版：秒杀楼层（2026-10-21 A+B 专项）=====
// 进行中的秒杀商品（status=1 且当前处于场次窗口内），可见口径与 home_slot_products 完全一致，sort 升序
// 防御：楼层为展示层功能，正式库表未建等异常时返回空数组隐藏楼层，不允许炸掉整个首页
function seckill_active_items($limit = 8) {
    try {
        return seckill_active_items_unsafe($limit);
    } catch (Throwable $e) {
        error_log('seckill floor degraded: ' . $e->getMessage());
        return [];
    }
}


function seckill_active_items_unsafe($limit = 8) {
    return rows("SELECT si.id, si.seckill_price_cents, si.total_stock, si.sold, si.end_at, p.id AS pid, p.title, p.image_url, p.price
        FROM seckill_items si
        JOIN products p ON p.id = si.product_id
        WHERE si.status = 1 AND p.status = 1 AND p.audit_status = 'approved'
          AND (p.shop_id IS NULL OR EXISTS (SELECT 1 FROM shops s WHERE s.id = p.shop_id AND s.status = 1))
          AND si.start_at <= NOW() AND si.end_at > NOW()
        ORDER BY si.sort ASC, si.id ASC
        LIMIT " . (int)$limit, []);
}


// 后台保存秒杀配置（校验下沉，分口径入参；仿 admin_create_coupon 模式，审计由页面记录）
function admin_save_seckill(int $itemId, int $productId, int $priceCents, int $totalStock, int $sold, string $startAt, string $endAt, int $sort): int {
    if ($priceCents <= 0) throw new DomainException('秒杀价必须大于 0');
    if ($totalStock <= 0 || $totalStock > 1000000) throw new DomainException('活动限量须在 1 至 1000000 之间');
    if ($sold < 0 || $sold > $totalStock) throw new DomainException('已抢件数须在 0 与限量之间');
    if ($productId <= 0 || !one('SELECT id FROM products WHERE id=?', [$productId])) throw new DomainException('商品不存在');
    if (strtotime($startAt) === false || strtotime($endAt) === false) throw new DomainException('场次时间格式无效');
    if (strtotime($endAt) <= strtotime($startAt)) throw new DomainException('结束时间必须晚于开始时间');
    if (strtotime($endAt) - strtotime($startAt) > 86400 * 7) throw new DomainException('单场时长不可超过 7 天');
    if ($itemId > 0) {
        if (!one('SELECT id FROM seckill_items WHERE id=?', [$itemId])) throw new DomainException('秒杀配置不存在');
        query('UPDATE seckill_items SET product_id=?,seckill_price_cents=?,total_stock=?,sold=?,start_at=?,end_at=?,sort=? WHERE id=?', [$productId, $priceCents, $totalStock, $sold, $startAt, $endAt, $sort, $itemId]);
        return $itemId;
    }
    query('INSERT INTO seckill_items(product_id,seckill_price_cents,total_stock,sold,start_at,end_at,sort) VALUES(?,?,?,?,?,?,?)', [$productId, $priceCents, $totalStock, $sold, $startAt, $endAt, $sort]);
    return (int)one('SELECT id FROM seckill_items ORDER BY id DESC LIMIT 1', [])['id'];
}


// 后台上下架切换
function admin_toggle_seckill(int $itemId): void {
    query('UPDATE seckill_items SET status = 1 - status WHERE id=?', [$itemId]);
}
