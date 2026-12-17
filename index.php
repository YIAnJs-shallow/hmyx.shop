<?php
require_once __DIR__ . '/lib/security.php';
require_once 'config/db.php';
require_once __DIR__ . '/lib/shop.php';
require_once __DIR__ . '/lib/view.php';

// 清空我的搜索记录（仅删除当前登录用户自己的 search_logs）
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'clear_search_history') {
    csrf_check();
    if (!empty($_SESSION['user_id'])) query('DELETE FROM search_logs WHERE user_id=?', [(int)$_SESSION['user_id']]);
    header('Location: index.php', true, 303);
    exit;
}

// 1. 获取顶级分类及其二级细分分类
$cat_sql = "SELECT c1.id AS main_id, c1.category_name AS main_name,
                   c2.id AS sub_id, c2.category_name AS sub_name
            FROM categories c1
            LEFT JOIN categories c2 ON c2.parent_id = c1.id
            WHERE c1.parent_id = 0
            ORDER BY c1.sort_order ASC, c1.id ASC, c2.id ASC";
$cat_result = $conn->query($cat_sql);

// 将分类数据组装为层级结构
$categories = [];
if ($cat_result && $cat_result->num_rows > 0) {
    while ($row = $cat_result->fetch_assoc()) {
        $m_id = $row['main_id'];
        if (!isset($categories[$m_id])) {
            $categories[$m_id] = [
                'name' => $row['main_name'],
                'subs' => []
            ];
        }
        if (!empty($row['sub_id'])) {
            $categories[$m_id]['subs'][] = [
                'id' => $row['sub_id'],
                'name' => $row['sub_name']
            ];
        }
    }
}

// 2. 获取搜索和筛选参数
$keyword = isset($_GET['keyword']) ? trim($_GET['keyword']) : '';
// GET 搜索时写入搜索日志（未登录 user_id 记 NULL），供联想词与热门搜索统计；同步记录关键词独立命中数（后台搜索词分析用）
if ($keyword !== '' && mb_strlen($keyword) >= 2 && mb_strlen($keyword) <= 100) {
    $kw_like = like_contains($keyword);
    $hitCount = (int)one("SELECT COUNT(*) c FROM products p WHERE p.status = 1 AND p.audit_status = 'approved' AND (p.shop_id IS NULL OR EXISTS (SELECT 1 FROM shops s WHERE s.id = p.shop_id AND s.status = 1)) AND (p.title LIKE ? OR p.detail LIKE ?)", [$kw_like, $kw_like])['c'];
    query('INSERT INTO search_logs(user_id,keyword,results) VALUES(?,?,?)', [!empty($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null, $keyword, $hitCount]);
}
$category_id = isset($_GET['category_id']) ? intval($_GET['category_id']) : 0;

// 只展示已上架且审核通过的商品
$where = " WHERE p.status = 1 AND p.audit_status = 'approved' AND (p.shop_id IS NULL OR EXISTS (SELECT 1 FROM shops active_shop WHERE active_shop.id=p.shop_id AND active_shop.status=1))";
$params = [];
$types = "";

// 关键词搜索：匹配标题或详情（修复：原仅匹配 title，导致详情含关键词的商品搜不到）
if (!empty($keyword)) {
    $like_param = like_contains($keyword);
    $where .= " AND (p.title LIKE ? OR p.detail LIKE ?)";
    $params[] = $like_param;
    $params[] = $like_param;
    $types .= "ss";
}

// 分类筛选处理（支持大类连带子类查询）
if ($category_id > 0) {
    // 检查选中的分类是否有子分类
    $sub_ids = [];
    if (isset($categories[$category_id])) {
        // 如果选择的是一级大类，获取其旗下所有二级子分类 ID
        foreach ($categories[$category_id]['subs'] as $sub) {
            $sub_ids[] = $sub['id'];
        }
    }

    if (!empty($sub_ids)) {
        // 包含了父分类 ID 本身和所有子分类 ID
        $all_cat_ids = array_merge([$category_id], $sub_ids);
        $in_clause = implode(',', array_fill(0, count($all_cat_ids), '?'));
        $where .= " AND p.category_id IN ({$in_clause})";
        foreach ($all_cat_ids as $cid) {
            $params[] = $cid;
            $types .= "i";
        }
    } else {
        // 选中的是二级细分小类
        $where .= " AND p.category_id = ?";
        $params[] = $category_id;
        $types .= "i";
    }
}

// 品类→facet 维度配置：材质(面料/涂层)仅服饰/家居作为搜索细分，数码/美妆只做品牌+价格
$FACET_DIMS = [
    1 => ['brand','price'],            // 数码电子：品牌+价格，材质不作为搜索细分
    2 => ['brand','material','price'], // 服装服饰
    3 => ['brand','material','price'], // 家居生活
    4 => ['brand','price'],            // 美妆个护
];
// 二级分类 id => 顶级分类 id 映射（category_id 向上找 root 用）
$cat_root = [];
foreach ($categories as $main_id => $mc) foreach ($mc['subs'] as $sub) $cat_root[$sub['id']] = $main_id;

// 命中范围涉及的顶级分类集合：当前搜索/筛选结果集的 DISTINCT category_id 向上映射
$involved_roots = [];
$rstmt = $conn->prepare("SELECT DISTINCT p.category_id FROM products p {$where}");
if ($params) $rstmt->bind_param($types, ...$params);
$rstmt->execute(); $rres = $rstmt->get_result();
while ($rrow = $rres->fetch_assoc()) {
    $cid = (int)$rrow['category_id'];
    if (isset($categories[$cid])) $involved_roots[$cid] = true;
    elseif (isset($cat_root[$cid])) $involved_roots[$cat_root[$cid]] = true;
}
// 材质行仅当涉及的所有顶级分类都含 material 维度时显示（品牌/价格恒显示）
$show_material = !empty($involved_roots);
foreach (array_keys($involved_roots) as $rid) {
    if (!in_array('material', $FACET_DIMS[$rid] ?? [], true)) { $show_material = false; break; }
}

// facet 聚合：范围回归当前搜索/筛选结果集（复用主查询条件），取前 20 个
$facet_where = $where; $facet_params = $params; $facet_types = $types;
$brand_facets = []; $material_facets = [];
$fstmt = $conn->prepare("SELECT DISTINCT p.brand FROM products p {$facet_where} AND p.brand<>'' ORDER BY p.brand LIMIT 20");
if ($facet_params) $fstmt->bind_param($facet_types, ...$facet_params);
$fstmt->execute(); $fres = $fstmt->get_result();
while ($frow = $fres->fetch_assoc()) $brand_facets[] = $frow['brand'];
$fstmt = $conn->prepare("SELECT DISTINCT p.material FROM products p {$facet_where} AND p.material<>'' ORDER BY p.material LIMIT 20");
if ($facet_params) $fstmt->bind_param($facet_types, ...$facet_params);
$fstmt->execute(); $fres = $fstmt->get_result();
while ($frow = $fres->fetch_assoc()) $material_facets[] = $frow['material'];

// 品牌/材质筛选：trim 后最长 50，值必须出现在 facet 白名单中否则忽略
$brand = trim((string)($_GET['brand'] ?? ''));
if ($brand === '' || mb_strlen($brand) > 50 || !in_array($brand, $brand_facets, true)) $brand = '';
$material = trim((string)($_GET['material'] ?? ''));
if ($material === '' || mb_strlen($material) > 50 || !in_array($material, $material_facets, true)) $material = '';

// 价格区间：强制 (float) 后 0~999999，min>max 时忽略
$price_min = isset($_GET['price_min']) && $_GET['price_min'] !== '' ? (float)$_GET['price_min'] : null;
$price_max = isset($_GET['price_max']) && $_GET['price_max'] !== '' ? (float)$_GET['price_max'] : null;
if ($price_min !== null && ($price_min < 0 || $price_min > 999999)) $price_min = null;
if ($price_max !== null && ($price_max < 0 || $price_max > 999999)) $price_max = null;
if ($price_min !== null && $price_max !== null && $price_min > $price_max) { $price_min = null; $price_max = null; }

// 追加筛选条件到主查询（空值条件不拼接，全部参数化绑定）
if ($brand !== '') { $where .= " AND p.brand = ?"; $params[] = $brand; $types .= "s"; }
if ($material !== '') { $where .= " AND p.material = ?"; $params[] = $material; $types .= "s"; }
if ($price_min !== null) { $where .= " AND p.price >= ?"; $params[] = (float)$price_min; $types .= "d"; }
if ($price_max !== null) { $where .= " AND p.price <= ?"; $params[] = (float)$price_max; $types .= "d"; }

// 仅显示有货：in_stock=1 时按现有列表库存口径（products.stock）过滤
$in_stock = (string)($_GET['in_stock'] ?? '') === '1';
if ($in_stock) { $where .= " AND p.stock > 0"; }

$sort = $_GET['sort'] ?? 'default';
// 排序白名单：固定映射 ORDER BY 子句，禁止拼接用户输入；newest 为旧链接兼容别名（与 default 同为综合排序）
// 销量口径沿用热销榜 best_sellers（有效订单 order_items 按 product_id 汇总），评分口径沿用详情页首评均值（追评 rating=0 不计入）
$sales_order = "(SELECT COALESCE(SUM(oi.quantity),0) FROM order_items oi JOIN orders o ON o.id=oi.order_id WHERE oi.product_id=p.id AND o.status IN ('paid','shipped','completed'))";
$rating_order = "(SELECT COALESCE(AVG(r.rating),0) FROM reviews r WHERE r.product_id=p.id AND r.parent_id IS NULL)";
$sort_options = [
    'default' => 'p.id DESC',
    'sales' => $sales_order.' DESC, p.id DESC',
    'price_asc' => 'p.price ASC, p.id DESC',
    'price_desc' => 'p.price DESC, p.id DESC',
    'rating' => $rating_order.' DESC, p.id DESC',
];
if ($sort === 'newest') $sort = 'default';
if (!isset($sort_options[$sort])) $sort = 'default';
$sort_labels = ['default'=>'综合','sales'=>'销量','price_asc'=>'价格从低到高','price_desc'=>'价格从高到低','rating'=>'评分'];
$page = max(1, (int)($_GET['page'] ?? 1));
$offset = ($page-1)*12;
$count_stmt = $conn->prepare("SELECT COUNT(*) AS total FROM products p {$where}");
if ($params) $count_stmt->bind_param($types, ...$params);
$count_stmt->execute(); $total_products = (int)$count_stmt->get_result()->fetch_assoc()['total'];
$order_by = $sort_options[$sort];
// 3. 构建商品列表查询 SQL
$sql = "SELECT p.*, c.category_name, s.shop_name, gb.price_cents AS group_price_cents
        FROM products p
        LEFT JOIN categories c ON p.category_id = c.id
        LEFT JOIN shops s ON p.shop_id = s.id
        LEFT JOIN group_buys gb ON gb.product_id = p.id AND gb.status='active'
        {$where}
        ORDER BY {$order_by} LIMIT 12 OFFSET {$offset}";

$stmt = $conn->prepare($sql);

if ($stmt === false) {
    die("数据库查询准备失败: " . $conn->error);
}

if (!empty($params)) {
    $stmt->bind_param($types, ...$params);
}
$stmt->execute();
$result = $stmt->get_result();

// 4. 检查是否登录
$is_logged_in = isset($_SESSION['user_id']) || isset($_SESSION['username']);

// 搜索联想数据：近 7 日热门搜索 Top 5；已登录用户另取个人最近 10 条去重搜索词
$hot_searches = rows('SELECT keyword, COUNT(*) AS n FROM search_logs WHERE created_at >= NOW() - INTERVAL 7 DAY GROUP BY keyword ORDER BY n DESC, keyword ASC LIMIT 5');
$my_searches = $is_logged_in && !empty($_SESSION['user_id'])
    ? rows('SELECT keyword, MAX(id) AS last_id FROM search_logs WHERE user_id=? GROUP BY keyword ORDER BY last_id DESC LIMIT 10', [(int)$_SESSION['user_id']])
    : [];

// 导航栏头像（京东式下拉菜单）：取 users.avatar，空值回退默认图标（与 user_center 顶卡口径一致，列由 migrate 幂等管理）
$nav_avatar = '';
if ($is_logged_in && !empty($_SESSION['user_id'])) {
    $nav_avatar = (string)(one('SELECT avatar FROM users WHERE id=?', [(int)$_SESSION['user_id']])['avatar'] ?? '');
}

// 5. 首页推荐板块数据：热销榜 + 猜你喜欢
$best_sellers = best_sellers(10);
$recommend = recommend_for_user((int)($_SESSION['user_id'] ?? 0), 8);
// 6. 运营推荐楼位：后台配置的三席（today/new/clearance），仅首页无搜索/筛选条件时渲染
$show_home_slots = $keyword === '' && $category_id <= 0 && $brand === '' && $material === '' && $price_min === null && $price_max === null && !$in_stock;
$home_slot_data = [];
$seckillItems = $show_home_slots ? seckill_active_items() : [];
$sideCartQty = $is_logged_in ? (int)one('SELECT COALESCE(SUM(quantity),0) AS q FROM cart WHERE user_id=?', [(int)$_SESSION['user_id']])['q'] : 0;
if ($show_home_slots) foreach (home_recommend_slots() as $slot_code => $slot_title) $home_slot_data[$slot_code] = home_slot_products($slot_code);

// 筛选链接生成：每个链接只切换自身维度，其余维度原样携带（空值/默认值剔除）
$filter_query = function (array $override = []) use ($keyword, $category_id, $brand, $material, $price_min, $price_max, $sort, $in_stock) {
    $q = array_merge([
        'keyword' => $keyword,
        'category_id' => $category_id,
        'brand' => $brand,
        'material' => $material,
        'price_min' => $price_min === null ? '' : $price_min,
        'price_max' => $price_max === null ? '' : $price_max,
        'sort' => $sort,
        'in_stock' => $in_stock ? 1 : '',
    ], $override);
    foreach ($q as $k => $v) {
        if ($v === '' || $v === null || $v === 0) unset($q[$k]);
        if ($k === 'sort' && ($v === 'newest' || $v === 'default')) unset($q[$k]);
    }
    return 'index.php?' . http_build_query($q);
};
echo view_render('index', [
    'categories' => $categories,
    'keyword' => $keyword,
    'category_id' => $category_id,
    'brand_facets' => $brand_facets,
    'material_facets' => $material_facets,
    'show_material' => $show_material,
    'brand' => $brand,
    'material' => $material,
    'price_min' => $price_min,
    'price_max' => $price_max,
    'in_stock' => $in_stock,
    'sort' => $sort,
    'sort_labels' => $sort_labels,
    'page' => $page,
    'total_products' => $total_products,
    'result' => $result,
    'is_logged_in' => $is_logged_in,
    'hot_searches' => $hot_searches,
    'my_searches' => $my_searches,
    'nav_avatar' => $nav_avatar,
    'best_sellers' => $best_sellers,
    'recommend' => $recommend,
    'show_home_slots' => $show_home_slots,
    'home_slot_data' => $home_slot_data,
    'seckillItems' => $seckillItems,
    'sideCartQty' => $sideCartQty,
    'filter_query' => $filter_query
]);
