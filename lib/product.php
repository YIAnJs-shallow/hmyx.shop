<?php
// 商品与浏览（自 lib/shop.php 拆出，逻辑逐字未改）


// ===== 商品浏览足迹：登录用户浏览详情页时记录（未登录 userId=0 不写入；失败仅记日志，不影响页面渲染） =====
// ===== 低库存阈值（集中定义：看板预警与商品列表标红共用同一口径） =====
function low_stock_threshold() { return 10; }

// 本店低库存商品：只统计在售（status=1），按库存升序取前 N 条；返回 ['count'=>总数, 'items'=>明细]
function low_stock_products($shopId, $limit = 5) {
    $threshold = low_stock_threshold();
    $count = (int)one('SELECT COUNT(*) c FROM products WHERE shop_id=? AND status=1 AND stock<=?', [(int)$shopId, $threshold])['c'];
    $items = $count
        ? rows('SELECT id, title, stock FROM products WHERE shop_id=? AND status=1 AND stock<=? ORDER BY stock ASC, id ASC LIMIT '.(int)$limit, [(int)$shopId, $threshold])
        : [];
    return ['count' => $count, 'items' => $items, 'threshold' => $threshold];
}

function record_browsing($userId, $productId) {
    if ((int)$userId <= 0 || (int)$productId <= 0) return false;
    try {
        query('INSERT INTO user_browsing(user_id,product_id,viewed_at) VALUES(?,?,NOW())', [(int)$userId, (int)$productId]);
        return true;
    } catch (Throwable $e) { error_log('record_browsing failed: '.$e->getMessage()); return false; }
}


// 用户最近浏览足迹：同一商品只取最新一条，关联商品取名称/价格/图片（下架商品不展示）
function browsing_history($userId, $limit = 20) {
    return rows('SELECT b.product_id, MAX(b.viewed_at) AS last_viewed, p.title, p.price, p.image_url
                 FROM user_browsing b JOIN products p ON p.id = b.product_id
                 WHERE b.user_id = ? AND p.status = 1 AND p.audit_status = "approved"
                 GROUP BY b.product_id, p.title, p.price, p.image_url
                 ORDER BY last_viewed DESC LIMIT '.(int)$limit, [(int)$userId]);
}


// ===== 详情页"看了又看"（2026-10-21 D-lite）：浏览足迹优先（排除当前商品），不足由同分类新品补齐，再由全站热销补齐；纯读展示位 =====
function view_also_items($productId, $categoryId, $userId, $limit = 8) {
    $out = [];
    $seen = [(int)$productId => true];
    $vis = "p.status = 1 AND p.audit_status = 'approved' AND (p.shop_id IS NULL OR EXISTS (SELECT 1 FROM shops s WHERE s.id = p.shop_id AND s.status = 1))";
    if ((int)$userId > 0) {
        foreach (browsing_history((int)$userId, 12) as $b) {
            $bid = (int)$b['product_id'];
            if (isset($seen[$bid])) continue;
            $seen[$bid] = true;
            $out[] = ['id' => $bid, 'title' => $b['title'], 'image_url' => $b['image_url'], 'price' => $b['price']];
            if (count($out) >= $limit) return $out;
        }
    }
    foreach (rows("SELECT p.id, p.title, p.image_url, p.price FROM products p WHERE p.category_id=? AND p.id<>? AND $vis ORDER BY p.id DESC LIMIT " . (int)$limit, [(int)$categoryId, (int)$productId]) as $r) {
        if (isset($seen[(int)$r['id']])) continue;
        $seen[(int)$r['id']] = true;
        $out[] = $r;
        if (count($out) >= $limit) return $out;
    }
    foreach (best_sellers($limit) as $r) {
        if (isset($seen[(int)$r['id']])) continue;
        $seen[(int)$r['id']] = true;
        $out[] = $r;
        if (count($out) >= $limit) return $out;
    }
    return $out;
}


// 商品是否处于 SKU 模式：仅当存在 status=1 的规格记录时生效，否则沿用 products.price/stock 默认规格
function product_active_skus($productId, $lock = false) {
    return rows('SELECT * FROM product_skus WHERE product_id=? AND status=1 ORDER BY id'.($lock ? ' FOR UPDATE' : ''), [(int)$productId]);
}


// ===== 限时特价：NOW() 落在 flash 区间且特价低于原价时生效（SKU 模式不参与） =====
function flash_price_cents(array $product) {
    $flash = (int)($product['flash_price_cents'] ?? 0);
    if ($flash <= 0 || empty($product['flash_start']) || empty($product['flash_end'])) return null;
    $now = date('Y-m-d H:i:s');
    if ($product['flash_start'] > $now || $product['flash_end'] < $now) return null;
    $original = (int)round(((float)$product['price']) * 100);
    if ($flash >= $original) return null;
    return $flash;
}


// 商户端特价/限购字段解析与校验：三者须同时填写，特价须低于原价，结束须晚于开始
function parse_flash_fields($originalPriceCents, array $post) {
    $raw = trim((string)($post['flash_price'] ?? ''));
    $startRaw = trim((string)($post['flash_start'] ?? ''));
    $endRaw = trim((string)($post['flash_end'] ?? ''));
    $limitRaw = trim((string)($post['limit_per_user'] ?? '0'));
    if ($limitRaw === '') $limitRaw = '0';
    if (!preg_match('/^\d+$/D', $limitRaw) || (int)$limitRaw > 99999) throw new DomainException('限购件数须为 0 至 99999 的整数（0 表示不限购）');
    $flash = null; $start = null; $end = null;
    if ($raw !== '' || $startRaw !== '' || $endRaw !== '') {
        if ($raw === '' || $startRaw === '' || $endRaw === '') throw new DomainException('特价、开始时间与结束时间须同时填写');
        if (!preg_match('/^\d{1,8}(?:\.\d{1,2})?$/D', $raw) || (float)$raw <= 0) throw new DomainException('特价须为大于零的金额（最多两位小数）');
        $parts = explode('.', $raw);
        $flash = (int)$parts[0] * 100 + (int)str_pad($parts[1] ?? '', 2, '0');
        foreach (['start' => $startRaw, 'end' => $endRaw] as $value) {
            $value = str_replace('T', ' ', $value);
            if (strlen($value) === 16) $value .= ':00';
            if (!preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', $value) || strtotime($value) === false) throw new DomainException('特价起止时间格式无效');
            if ($start === null) $start = $value; else $end = $value;
        }
        if ($flash >= (int)$originalPriceCents) throw new DomainException('特价必须低于商品原价');
        if ($end <= $start) throw new DomainException('特价结束时间必须晚于开始时间');
    }
    return [$flash, $start, $end, (int)$limitRaw];
}


// ===== 预售定金：字段解析（服务端权威校验：定金>0 且 < 售价；截止时间必填且晚于当前）与阶段应付金额 =====
// 未勾选预售时返回 [0, null, null]（保存即清空预售配置）
function parse_presale_fields($priceCents, array $post) {
    if (empty($post['presale'])) return [0, null, null];
    $raw = trim((string)($post['deposit_price'] ?? ''));
    $endRaw = trim((string)($post['presale_end_at'] ?? ''));
    if ($raw === '' || !preg_match('/^\d{1,8}(?:\.\d{1,2})?$/D', $raw) || (float)$raw <= 0) throw new DomainException('预售定金须为大于零的金额（最多两位小数）');
    $parts = explode('.', $raw);
    $depositCents = (int)$parts[0] * 100 + (int)str_pad($parts[1] ?? '', 2, '0');
    if ($depositCents >= (int)$priceCents) throw new DomainException('预售定金必须低于商品售价');
    $end = str_replace('T', ' ', $endRaw);
    if (strlen($end) === 16) $end .= ':00';
    if ($end === '' || !preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', $end) || strtotime($end) === false) throw new DomainException('预售须填写定金支付截止时间，格式为 Y-m-d H:i:s');
    if (strtotime($end) <= time()) throw new DomainException('预售截止时间必须晚于当前时间');
    return [1, $depositCents, $end];
}


// ===== 首页推荐：热销榜 / 猜你喜欢（仅用 orders(user_id,status)、order_items(order_id) 现有索引，不新增索引） =====
// 热销榜：有效订单（paid/shipped/completed）的 order_items 按 (product_id, sku_id) 汇总销量，只保留当前在售且审核通过的商品
function best_sellers($limit = 10) {
    $limit = max(1, (int)$limit);
    return rows("SELECT p.id, p.title, p.image_url, p.price, SUM(s.qty) AS sold
        FROM (SELECT oi.product_id, oi.sku_id, SUM(oi.quantity) AS qty
              FROM order_items oi
              JOIN orders o ON o.id = oi.order_id
              WHERE o.status IN ('paid','shipped','completed')
              GROUP BY oi.product_id, oi.sku_id) s
        JOIN products p ON p.id = s.product_id
        WHERE p.status = 1 AND p.audit_status = 'approved'
        GROUP BY p.id, p.title, p.image_url, p.price
        ORDER BY sold DESC, p.id ASC
        LIMIT $limit");
}


// 猜你喜欢：已登录用户按收藏+历史购买涉及的类目推荐在售商品（排除已购买），不足时用热销榜补齐；未登录直接回退热销榜
function recommend_for_user($userId, $limit = 8) {
    $userId = (int)$userId;
    $limit = max(1, (int)$limit);
    if ($userId <= 0) return array_slice(best_sellers($limit), 0, $limit);
    $categoryIds = [];
    foreach (rows("SELECT DISTINCT p.category_id FROM products p
            JOIN favorites f ON f.product_id = p.id AND f.user_id = ?
            WHERE p.category_id > 0
            UNION
            SELECT DISTINCT p.category_id FROM products p
            JOIN order_items oi ON oi.product_id = p.id
            JOIN orders o ON o.id = oi.order_id
            WHERE o.user_id = ? AND o.status IN ('paid','shipped','completed') AND p.category_id > 0",
            [$userId, $userId]) as $row) {
        $categoryIds[] = (int)$row['category_id'];
    }
    if (!$categoryIds) return array_slice(best_sellers($limit), 0, $limit);
    $in = implode(',', array_fill(0, count($categoryIds), '?'));
    $items = rows("SELECT p.id, p.title, p.image_url, p.price, COALESCE(s.qty, 0) AS sold
        FROM products p
        LEFT JOIN (SELECT oi.product_id, SUM(oi.quantity) AS qty
                   FROM order_items oi
                   JOIN orders o ON o.id = oi.order_id
                   WHERE o.status IN ('paid','shipped','completed')
                   GROUP BY oi.product_id) s ON s.product_id = p.id
        WHERE p.status = 1 AND p.audit_status = 'approved'
          AND p.category_id IN ($in)
          AND NOT EXISTS (SELECT 1 FROM order_items mine
                          JOIN orders mo ON mo.id = mine.order_id
                          WHERE mine.product_id = p.id AND mo.user_id = ?
                            AND mo.status IN ('paid','shipped','completed'))
        ORDER BY sold DESC, p.id DESC
        LIMIT $limit", array_merge($categoryIds, [$userId]));
    if (count($items) < $limit) {
        $seen = [];
        foreach ($items as $row) $seen[(int)$row['id']] = true;
        foreach (best_sellers($limit) as $row) {
            if (count($items) >= $limit) break;
            if (isset($seen[(int)$row['id']])) continue;
            $seen[(int)$row['id']] = true;
            $items[] = $row;
        }
    }
    return $items;
}


// ===== 首页推荐位：楼位白名单固定三席，后台配置、前台按 sort 升序渲染 =====
function home_recommend_slots() {
    return ['today' => '今日推荐', 'new' => '新品速递', 'clearance' => '清仓特卖'];
}


function home_slot_products($slot, $limit = 8) {
    if (!isset(home_recommend_slots()[$slot])) return [];
    return rows("SELECT p.id, p.title, p.image_url, p.price
        FROM home_recommendations hr
        JOIN products p ON p.id = hr.product_id
        WHERE hr.slot = ? AND p.status = 1 AND p.audit_status = 'approved'
          AND (p.shop_id IS NULL OR EXISTS (SELECT 1 FROM shops s WHERE s.id = p.shop_id AND s.status = 1))
        ORDER BY hr.sort ASC, hr.id ASC
        LIMIT " . (int)$limit, [$slot]);
}


// ===== 搜索联想：日志前缀热词 + 在售商品名合并去重，最多 8 条；未登录可访问 =====
function search_suggest_words($keyword) {
    $keyword = trim((string)$keyword);
    if (mb_strlen($keyword) < 2 || mb_strlen($keyword) > 100) return [];
    $like = addcslashes(like_keyword($keyword), "%_\\");
    $words = [];
    foreach (rows('SELECT keyword, COUNT(*) AS n FROM search_logs WHERE keyword LIKE ? GROUP BY keyword HAVING n >= 2 ORDER BY n DESC, keyword ASC LIMIT 5', [$like.'%']) as $row) $words[] = $row['keyword'];
    foreach (rows("SELECT p.title FROM products p WHERE p.status=1 AND p.audit_status='approved' AND (p.shop_id IS NULL OR EXISTS (SELECT 1 FROM shops s WHERE s.id=p.shop_id AND s.status=1)) AND p.title LIKE ? ORDER BY p.id DESC LIMIT 5", [like_contains($keyword)]) as $row) {
        if (!in_array($row['title'], $words, true)) $words[] = $row['title'];
    }
    return array_slice($words, 0, 8);
}

 // 相册上限（张，含主图外附加图）
// 相册列表（sort 升序，不含主图 image_url，主图在详情页作为第一张合并展示）
function product_images_list($productId) {
    try {
        return rows('SELECT id, image_url, sort FROM product_images WHERE product_id=? ORDER BY sort ASC, id ASC', [(int)$productId]);
    } catch (Throwable $e) { error_log('product gallery degraded: ' . $e->getMessage()); return []; }
}


// 添加相册图（复用 save_image_upload 校验：jpg/png/gif/webp、≤5MB、随机重命名）
function product_images_add($productId, $file) {
    if ((int)$productId <= 0 || !one('SELECT id FROM products WHERE id=?', [(int)$productId])) throw new DomainException('商品不存在');
    if (count(product_images_list($productId)) >= PRODUCT_GALLERY_MAX) throw new DomainException('相册最多 ' . PRODUCT_GALLERY_MAX . ' 张');
    $path = save_image_upload($file, 'products');
    query('INSERT INTO product_images (product_id, image_url, sort) VALUES (?,?,?)', [(int)$productId, $path, (int)one('SELECT COALESCE(MAX(sort),0)+1 AS s FROM product_images WHERE product_id=?', [(int)$productId])['s']]);
    return (int)one('SELECT id FROM product_images ORDER BY id DESC LIMIT 1', [])['id'];
}


// 删除相册图（按商品归属限定，物理文件保留——与回滚靠 git/演示口径一致，仅断开引用）
function product_images_delete($productId, $imageId) {
    query('DELETE FROM product_images WHERE id=? AND product_id=?', [(int)$imageId, (int)$productId]);
}
