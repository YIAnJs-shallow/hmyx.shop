<?php
// lib/shop.php — 聚合入口（保持全站 require 路径不变）
// 函数已按领域拆分到 lib/*.php，本文件只负责按序加载。
// 函数→文件映射见各文件头部注释与本次 commit message。
require_once __DIR__ . '/logger.php';
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/points.php';
require_once __DIR__ . '/level.php';
require_once __DIR__ . '/group_buy.php';
require_once __DIR__ . '/sql.php';
require_once __DIR__ . '/util.php';
require_once __DIR__ . '/product.php';
require_once __DIR__ . '/order.php';
require_once __DIR__ . '/order_message.php';
require_once __DIR__ . '/chat.php';
require_once __DIR__ . '/seckill.php';
require_once __DIR__ . '/recommend.php';
require_once __DIR__ . '/review.php';
require_once __DIR__ . '/stats.php';
require_once __DIR__ . '/settlement.php';
require_once __DIR__ . '/render.php';
require_once __DIR__ . '/pickup.php';

// ===== E-v2：客服私聊会话（2026-10-21，用户动线反馈改版）=====
// 会话以 (shop_id, user_id) 为线程；product_id 可空=消息附带的商品上下文引用；公开问答（product_chats）已停用不挂 UI
const SHOP_CHAT_MAX = 500;        // 单条内容上限（字）
const SHOP_CHAT_BUYER_MAX = 10;   // 买家发送限流：次数 / 窗口
const SHOP_CHAT_WINDOW = 600;

// 品牌规范化：去重归并到库内已有规范写法（大小写不敏感），无匹配则返回清理后的新值
if (!function_exists('canonical_brand')) {
function canonical_brand($raw) {
    $raw = str_replace('　', ' ', trim((string)$raw)); // 全角空格先行转半角
    if ($raw === '') return '';
    $raw = preg_replace('/\s+/u', ' ', $raw); // 压缩连续空白
    if (function_exists('mb_strtolower')) { $lower = mb_strtolower($raw, 'UTF-8'); }
    else { $lower = strtolower($raw); }
    $row = one("SELECT brand FROM products WHERE brand <> '' AND LOWER(brand) = ? ORDER BY id ASC LIMIT 1", [$lower]);
    return $row ? $row['brand'] : $raw;
}}

// ===== 商品相册（2026-10-21 查漏补缺，对标淘宝主图区）：多图列表/添加/删除 =====
const PRODUCT_GALLERY_MAX = 8;
