<?php
/**
 * @var array $categories
 * @var string $keyword
 * @var int $category_id
 * @var array $brand_facets
 * @var array $material_facets
 * @var bool $show_material
 * @var string $brand
 * @var string $material
 * @var float|null $price_min
 * @var float|null $price_max
 * @var bool $in_stock
 * @var string $sort
 * @var array $sort_labels
 * @var int $page
 * @var int $total_products
 * @var mysqli_result $result
 * @var bool $is_logged_in
 * @var array $hot_searches
 * @var array $my_searches
 * @var string $nav_avatar
 * @var array $best_sellers
 * @var array $recommend
 * @var bool $show_home_slots
 * @var array $home_slot_data
 * @var array $seckillItems
 * @var int $sideCartQty
 * @var callable $filter_query
 */
?>
<!DOCTYPE html>
<html lang="zh-CN" class="sky-root">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= h(setting('site_name')) ?> - <?= h(setting('site_slogan')) ?></title>
    <!-- shop.css 提供推荐板块的卡片类名；style.css 在后以保持整页现有观感 -->
    <link rel="stylesheet" href="css/shop.css?v=14">
    <link rel="stylesheet" href="css/style.css?v=10">
    <link rel="stylesheet" href="css/user_menu.css?v=2">
    <!-- 深空星空皮肤：全屏极光画布（2026-12-17 与登录页统一） -->
    <link rel="stylesheet" href="css/sky-theme.css?v=26">
</head>
<body class="page-home sky-bg">
<canvas id="sky-canvas" data-density="low" aria-hidden="true"></canvas>
        <header>
        <div class="logo">
            <?php // 全站统一品牌 logo：公共函数输出（与 page_start/uc 侧栏同源），改 logo 只改 lib/shop.php 一处
            echo site_logo_html(); ?>
        </div>
        <nav>
            <ul>
                <!-- 购物车 -->
                <li>
                    <?php if ($is_logged_in): ?>
                        <a href="cart.php">🛒 购物车</a><a href="favorites.php">我的收藏</a><a href="my_orders.php">我的订单</a>
                    <?php else: ?>
                        <a href="javascript:void(0);" onclick="alert('请先登录账号！'); location.href='user_login.php';">🛒 购物车</a>
                    <?php endif; ?>
                </li>

                <!-- 账户设置 / 登录 入口（京东式：点头像/用户名直达修改资料页，悬停下拉含个人中心枢纽） -->
                <li>
                    <?php if ($is_logged_in): ?>
                        <div class="user-menu">
                            <a class="user-trigger" href="profile.php" aria-haspopup="true">
                                <span class="user-avatar"><?php if ($nav_avatar !== ''): ?><img src="<?php echo htmlspecialchars($nav_avatar); ?>" alt="头像"><?php else: ?>👤<?php endif; ?></span>
                                <span class="user-name"><?php echo htmlspecialchars($_SESSION['username'] ?? ''); ?></span>
                            </a>
                            <div class="user-dropdown">
                                <a href="user_center.php">🏠 个人中心</a>
                                <a href="member.php">🎫 我的会员</a>
                                <a href="my_orders.php">📦 我的订单</a>
                                <a href="logout.php" class="uc-drop-logout">🚪 退出登录</a>
                            </div>
                        </div>
                    <?php else: ?>
                        <a href="user_login.php" class="nav-cta">登录 / 注册</a>
                    <?php endif; ?>
                </li>
            </ul>
        </nav>
    </header>

    <!-- 深空 Hero 横幅：天空画布已提升为整页 fixed 层（见 body 后 #sky-canvas），此处仅留内容 -->
    <section class="home-hero">
        <div class="hero-inner">
            <h1 class="hero-brand"><?= h(setting('site_name')) ?> · <?= h(setting('site_slogan')) ?></h1>
            <div class="search-bar-container" style="position: relative;">
            <form action="index.php" method="GET" class="search-form">
                <!-- 第一行：关键词 + 搜索（输入框吃掉整行剩余宽度） -->
                <div class="sf-main">
                    <input type="text" name="keyword" id="search-keyword" class="search-input" autocomplete="off" placeholder="🔍 输入商品名称关键词搜索..." value="<?php echo htmlspecialchars($keyword); ?>">
                    <button type="submit" class="search-btn">搜索</button>
                </div>

                <!-- 第二行：分类 + 排序 + 辅助入口（AI 能力未接入时不留死按钮） -->
                <div class="sf-extra">
                    <select name="category_id" class="search-select sf-cat" aria-label="商品分类">
    <option value="0">全部分类</option>
    <?php foreach ($categories as $main_id => $main_cat): ?>
        <!-- 一级大类 -->
        <option value="<?php echo $main_id; ?>" <?php echo $category_id == $main_id ? 'selected' : ''; ?> style="font-weight: bold;">
            【<?php echo htmlspecialchars($main_cat['name']); ?>】
        </option>

        <!-- 二级细分分类 -->
        <?php foreach ($main_cat['subs'] as $sub): ?>
            <option value="<?php echo $sub['id']; ?>" <?php echo $category_id == $sub['id'] ? 'selected' : ''; ?> class="opt-sub">
                &nbsp;&nbsp;&nbsp;&nbsp;├─ <?php echo htmlspecialchars($sub['name']); ?>
            </option>
        <?php endforeach; ?>
    <?php endforeach; ?>
</select>

                    <select name="sort" class="search-select sf-sort" aria-label="排序"><?php foreach($sort_labels as $key=>$label): ?><option value="<?php echo $key; ?>" <?php echo $sort===$key?'selected':''; ?>><?php echo $label; ?></option><?php endforeach; ?></select>

                    <?php
                    // 拍照搜同款 / AI 帮我挑 都依赖方舟多模态 Key（ARK_API_KEY）；未配置时按钮点进去只有"暂不可用"，故按能力渲染
                    $sfAiReady = defined('ARK_API_KEY') && ARK_API_KEY !== '';
                    ?>
                    <?php if ($sfAiReady): ?>
                        <a href="search_image.php" class="reset-btn" title="上传照片搜索同款商品">📷 拍照搜同款</a>
                        <a href="ai_pick.php" class="reset-btn" title="AI 智能导购：一句话描述需求帮你挑">✨ AI 帮我挑</a>
                    <?php endif; ?>
                    <?php if (!empty($keyword) || $category_id > 0): ?>
                        <a href="index.php" class="reset-btn">重置条件</a>
                    <?php endif; ?>
                </div>
            </form>
            <ul id="search-suggest" style="display:none;position:absolute;top:100%;left:0;right:0;z-index:50;list-style:none;margin:0;padding:0;background:#fff;border:1px solid #cbd5e1;border-top:none;border-radius:0 0 8px 8px;box-shadow:0 8px 16px rgba(15,23,42,.12);max-height:320px;overflow-y:auto;"></ul>
        </div>
        </div>
    </section>

    <!-- 滚动跟随固定搜索条：下滚超过 hero 底边后淡入（JS 同步主表单当前值） -->
    <div class="search-fixed-bar" id="search-fixed-bar">
        <div class="sf-inner">
            <form action="index.php" method="GET" class="search-form" style="flex:1;display:flex;gap:10px;">
                <input type="text" name="keyword" class="search-input" autocomplete="off" placeholder="🔍 搜索商品..." value="<?= h($keyword) ?>">
                <select name="category_id" class="search-select">
                    <option value="0">全部分类</option>
                    <?php foreach ($categories as $main_id => $main_cat): ?>
                        <option value="<?php echo $main_id; ?>" <?php echo $category_id == $main_id ? 'selected' : ''; ?>>【<?= h($main_cat['name']) ?>】</option>
                        <?php foreach ($main_cat['subs'] as $sub): ?>
                            <option value="<?php echo $sub['id']; ?>" <?php echo $category_id == $sub['id'] ? 'selected' : ''; ?>>├─ <?= h($sub['name']) ?></option>
                        <?php endforeach; ?>
                    <?php endforeach; ?>
                </select>
                <select name="sort" class="search-select" aria-label="排序"><?php foreach($sort_labels as $key=>$label): ?><option value="<?php echo $key; ?>" <?php echo $sort===$key?'selected':''; ?>><?php echo $label; ?></option><?php endforeach; ?></select>
                <input type="hidden" name="brand" value="<?= h($brand) ?>">
                <input type="hidden" name="material" value="<?= h($material) ?>">
                <input type="hidden" name="price_min" value="<?= $price_min === null ? '' : $price_min ?>">
                <input type="hidden" name="price_max" value="<?= $price_max === null ? '' : $price_max ?>">
                <input type="hidden" name="in_stock" value="<?= $in_stock ? '1' : '' ?>">
                <button type="submit" class="search-btn">搜索</button>
                <?php if ($brand !== '' || $material !== '' || $price_min !== null || $price_max !== null): ?>
                    <a href="<?= h($filter_query(['brand'=>'','material'=>'','price_min'=>'','price_max'=>'','keyword'=>$keyword,'category_id'=>$category_id])) ?>" class="reset-btn">清除筛选</a>
                <?php endif; ?>
            </form>
        </div>
    </div>

    <main class="container" style="margin: 20px auto; padding: 0 15px; width: 100%; box-sizing: border-box;">
    <div class="home-body">
    <?php if ($show_home_slots): ?>
    <!-- 京东式左侧分类导航：一级分类常驻，hover 展开二级面板（窄屏由 CSS 隐藏） -->
    <aside class="home-cat-nav" aria-label="商品分类导航">
        <div class="cn-head">全部商品分类</div>
        <?php $cnIcons = [1 => '📱', 2 => '👗', 3 => '🏠', 4 => '💄']; ?>
        <?php foreach ($categories as $main_id => $main_cat): ?>
        <div class="cn-item">
            <a href="index.php?category_id=<?= (int)$main_id ?>"><span class="cn-icon"><?= $cnIcons[(int)$main_id] ?? '🛍️' ?></span><?= h($main_cat['name']) ?><span class="cn-arrow">›</span></a>
            <div class="cn-panel">
                <?php foreach ($main_cat['subs'] as $sub): ?>
                <a href="index.php?category_id=<?= (int)$sub['id'] ?>"><?= h($sub['name']) ?></a>
                <?php endforeach; ?>
            </div>
        </div>
        <?php endforeach; ?>
    </aside>
    <?php endif; ?>
    <div class="home-main">
        <?php if (!empty($hot_searches) || !empty($my_searches)): ?>
        <div class="search-trends" style="margin:0 0 20px;font-size:.85rem;display:flex;flex-wrap:wrap;align-items:center;gap:6px 14px;">
            <?php if (!empty($hot_searches)): ?>
                <span style="font-weight:700;color:#94a3b8;">🔥 热门搜索：</span>
                <?php foreach ($hot_searches as $hs): ?>
                    <a href="index.php?keyword=<?= urlencode($hs['keyword']); ?>" style="color:#2563eb;text-decoration:none;background:#eff6ff;border-radius:999px;padding:2px 12px;"><?= h($hs['keyword']); ?></a>
                <?php endforeach; ?>
            <?php endif; ?>
            <?php if (!empty($my_searches)): ?>
                <span style="font-weight:700;color:#94a3b8;">🕘 我的搜索：</span>
                <?php foreach ($my_searches as $ms): ?>
                    <a href="index.php?keyword=<?= urlencode($ms['keyword']); ?>" style="color:#94a3b8;text-decoration:none;background:#f1f5f9;border-radius:999px;padding:2px 12px;"><?= h($ms['keyword']); ?></a>
                <?php endforeach; ?>
                <form method="post" action="index.php" style="display:inline;margin-left:4px;"><?= csrf_field(); ?><input type="hidden" name="action" value="clear_search_history"><button type="submit" style="border:none;background:none;color:#dc2626;cursor:pointer;font-size:.85rem;text-decoration:underline;padding:0;">清空我的搜索记录</button></form>
            <?php endif; ?>
        </div>
        <?php endif; ?>

        <?php if ($brand_facets || $material_facets): ?>
        <!-- 京东式横向筛选 chips：全量在售聚合后常显（有 facet 值即渲染，分类继续用搜索框旁下拉） -->
        <div class="filter-row">
            <?php if ($brand_facets): ?>
            <span class="fr-label">品牌：</span>
            <?php foreach (array_slice($brand_facets, 0, 20) as $b): ?>
                <?php if ($brand === $b): ?>
                    <a href="<?= h($filter_query(['brand'=>'','page'=>null])) ?>" class="chip chip-on" title="点击清除">× <?= h($b) ?></a>
                <?php else: ?>
                    <a href="<?= h($filter_query(['brand'=>$b,'page'=>null])) ?>" class="chip"><?= h($b) ?></a>
                <?php endif; ?>
            <?php endforeach; ?>
            <?php endif; ?>

            <?php if ($show_material && $material_facets): ?>
            <span class="fr-label">材质：</span>
            <?php foreach (array_slice($material_facets, 0, 20) as $m): ?>
                <?php if ($material === $m): ?>
                    <a href="<?= h($filter_query(['material'=>'','page'=>null])) ?>" class="chip chip-on" title="点击清除">× <?= h($m) ?></a>
                <?php else: ?>
                    <a href="<?= h($filter_query(['material'=>$m,'page'=>null])) ?>" class="chip"><?= h($m) ?></a>
                <?php endif; ?>
            <?php endforeach; ?>
            <?php endif; ?>

            <span class="fr-label">价格：</span>
            <form action="index.php" method="GET" class="fr-price" style="display:inline-flex;align-items:center;gap:6px;">
                <input type="hidden" name="keyword" value="<?= h($keyword) ?>">
                <input type="hidden" name="category_id" value="<?= (int)$category_id ?>">
                <input type="hidden" name="brand" value="<?= h($brand) ?>">
                <input type="hidden" name="material" value="<?= h($material) ?>">
                <input type="hidden" name="sort" value="<?= h($sort) ?>">
                <input type="hidden" name="in_stock" value="<?= $in_stock ? '1' : '' ?>">
                <input type="number" name="price_min" min="0" max="999999" step="0.01" placeholder="￥最低" value="<?= $price_min === null ? '' : $price_min ?>">
                <span style="color:#94a3b8;">—</span>
                <input type="number" name="price_max" min="0" max="999999" step="0.01" placeholder="￥最高" value="<?= $price_max === null ? '' : $price_max ?>">
                <button type="submit">确定</button>
            </form>
        </div>
        <?php endif; ?>

        <?php if (empty($keyword) && $category_id <= 0 && !$is_logged_in): ?>
        <!-- 新人专享横幅：通往落地页 -->
        <div style="display:flex;align-items:center;justify-content:space-between;gap:18px;flex-wrap:wrap;background:linear-gradient(120deg,#4f46e5,#2563eb 55%,#7c3aed);color:#fff;border-radius:16px;padding:22px 28px;margin-bottom:28px;box-shadow:0 10px 28px -10px rgba(37,99,235,0.55);">
            <div>
                <div style="font-size:1.15rem;font-weight:800;letter-spacing:1px;margin-bottom:4px;">🎉 新人专享 · 三重好礼等你领</div>
                <div style="font-size:0.9rem;color:rgba(255,255,255,0.85);">首单立减 ¥15 · 免运费 3 单 · 新人专享价</div>
            </div>
            <a href="welcome.php" class="promo-cta" style="background:linear-gradient(135deg,#f59e0b,#f97316);color:#fff;font-weight:800;padding:11px 28px;border-radius:999px;text-decoration:none;box-shadow:0 10px 24px -8px rgba(245,158,11,0.7);white-space:nowrap;">查看详情</a>
        </div>
        <?php endif; ?>

        <?php if ($show_home_slots && !empty($seckillItems)): ?>
        <!-- 限时秒杀楼层：后台配置引流位，倒计时+配置制进度条，点击进详情页（不新增下单路径） -->
        <section class="card sk-floor" data-floor="⚡ 限时秒杀">
            <div class="sk-head">
                <h3>⚡ 限时秒杀</h3>
                <div style="display:flex;align-items:center;gap:8px;">
                    <div class="sk-countdown" id="sk-countdown" data-end="<?= h($seckillItems[0]['end_at']) ?>"><span>--</span>:<span>--</span>:<span>--</span></div>
                    <button type="button" class="sk-arrow" id="sk-prev" title="上一批">‹</button>
                    <button type="button" class="sk-arrow" id="sk-next" title="下一批">›</button>
                </div>
            </div>
            <div class="sk-track" id="sk-track">
                <?php foreach ($seckillItems as $si): $skPct = (int)$si['total_stock'] > 0 ? (int)min(100, floor($si['sold'] / $si['total_stock'] * 100)) : 0; ?>
                <article class="card sk-item">
                    <a href="detail.php?id=<?=(int)$si['pid'] ?>">
                        <?php if (!empty($si['image_url']) && file_exists($si['image_url'])): ?>
                            <img class="thumb" style="width:100%;height:150px;" loading="lazy" src="<?= h($si['image_url']) ?>" alt="<?= h($si['title']) ?>">
                        <?php else: ?>
                            <span class="thumb" style="display:inline-flex;width:100%;height:150px;align-items:center;justify-content:center;font-size:2.5rem;">📦</span>
                        <?php endif; ?>
                    </a>
                    <div class="sk-price"><span class="sk-now">¥<?= number_format($si['seckill_price_cents'] / 100, 2) ?></span><del class="sk-orig">¥<?= number_format((float)$si['price'], 2) ?></del></div>
                    <h3 class="sk-title"><a href="detail.php?id=<?=(int)$si['pid'] ?>"><?= h($si['title']) ?></a></h3>
                    <div class="sk-bar"><i style="width:<?= $skPct ?>%"></i></div>
                    <div class="sk-meta"><span>已抢 <?= $skPct ?>%</span><a class="sk-buy" href="detail.php?id=<?=(int)$si['pid'] ?>">马上抢</a></div>
                </article>
                <?php endforeach; ?>
            </div>
        </section>
        <?php endif; ?>

        <?php if (!empty($home_slot_data)): foreach (home_recommend_slots() as $slot_code => $slot_title): if (empty($home_slot_data[$slot_code])) continue; ?>
        <!-- 运营推荐楼位：后台配置，sort 升序 -->
        <section class="card" data-floor="<?= h($slot_title) ?>">
            <h3>✨ <?= h($slot_title) ?></h3>
            <div class="grid">
                <?php foreach ($home_slot_data[$slot_code] as $item): ?>
                <article class="card">
                    <a href="detail.php?id=<?php echo (int)$item['id']; ?>">
                        <?php if (!empty($item['image_url']) && file_exists($item['image_url'])): ?>
                            <img class="thumb" style="width:100%;height:150px;" loading="lazy" src="<?php echo h($item['image_url']); ?>" alt="<?php echo h($item['title']); ?>">
                        <?php else: ?>
                            <span class="thumb" style="display:inline-flex;width:100%;height:150px;align-items:center;justify-content:center;font-size:2.5rem;">📦</span>
                        <?php endif; ?>
                    </a>
                    <h3 style="margin-top:10px;"><a href="detail.php?id=<?php echo (int)$item['id']; ?>"><?php echo h($item['title']); ?></a></h3>
                    <div class="price">￥<?php echo h(number_format((float)$item['price'], 2)); ?></div>
                </article>
                <?php endforeach; ?>
            </div>
        </section>
        <?php endforeach; endif; ?>

        <?php if (!empty($best_sellers)): ?>
        <!-- 热销榜：按有效订单累计销量排序 -->
        <section class="card" data-floor="🔥 热销榜">
            <h3>🔥 热销榜</h3>
            <?php foreach ($best_sellers as $rank => $item): ?>
                <div class="row">
                    <span class="badge"><?php echo $rank + 1; ?></span>
                    <a href="detail.php?id=<?php echo (int)$item['id']; ?>">
                        <?php if (!empty($item['image_url']) && file_exists($item['image_url'])): ?>
                            <img class="thumb" loading="lazy" src="<?php echo h($item['image_url']); ?>" alt="<?php echo h($item['title']); ?>">
                        <?php else: ?>
                            <span class="thumb" style="display:inline-flex;align-items:center;justify-content:center;font-size:2rem;">📦</span>
                        <?php endif; ?>
                    </a>
                    <div class="grow">
                        <a href="detail.php?id=<?php echo (int)$item['id']; ?>"><?php echo h($item['title']); ?></a>
                        <div class="muted">已售 <?php echo (int)$item['sold']; ?> 件</div>
                    </div>
                    <span class="price">￥<?php echo h(number_format((float)$item['price'], 2)); ?></span>
                </div>
            <?php endforeach; ?>
        </section>
        <?php endif; ?>

        <?php if (!empty($recommend)): ?>
        <!-- 猜你喜欢：基于收藏与历史购买类目，不足时由热销榜补齐 -->
        <section class="card" data-floor="💡 猜你喜欢">
            <h3>💡 猜你喜欢</h3>
            <div class="grid">
                <?php foreach ($recommend as $item): ?>
                    <article class="card">
                        <a href="detail.php?id=<?php echo (int)$item['id']; ?>">
                            <?php if (!empty($item['image_url']) && file_exists($item['image_url'])): ?>
                                <img class="thumb" style="width:100%;height:150px;" loading="lazy" src="<?php echo h($item['image_url']); ?>" alt="<?php echo h($item['title']); ?>">
                            <?php else: ?>
                                <span class="thumb" style="display:inline-flex;width:100%;height:150px;align-items:center;justify-content:center;font-size:2.5rem;">📦</span>
                            <?php endif; ?>
                        </a>
                        <h3 style="margin-top:10px;"><a href="detail.php?id=<?php echo (int)$item['id']; ?>"><?php echo h($item['title']); ?></a></h3>
                        <div class="price">￥<?php echo h(number_format((float)$item['price'], 2)); ?></div>
                    </article>
                <?php endforeach; ?>
            </div>
        </section>
        <?php endif; ?>

        <!-- 排序条：白名单链接切换排序与有货筛选，chip-on 标记当前项 -->
        <div class="filter-row">
            <span class="fr-label">排序：</span>
            <?php foreach ($sort_labels as $key => $label): ?>
                <a href="<?= h($filter_query(['sort' => $key, 'page' => null])) ?>" class="chip<?= $sort === $key ? ' chip-on' : '' ?>"><?= h($label) ?></a>
            <?php endforeach; ?>
            <span class="fr-label">有货：</span>
            <?php if ($in_stock): ?>
                <a href="<?= h($filter_query(['in_stock' => '', 'page' => null])) ?>" class="chip chip-on" title="点击清除">× 仅显示有货</a>
            <?php else: ?>
                <a href="<?= h($filter_query(['in_stock' => '1', 'page' => null])) ?>" class="chip">仅显示有货</a>
            <?php endif; ?>
        </div>

        <div class="page-header">
            <h2 class="section-title">
                <?php
                    if (!empty($keyword)) {
                        echo '搜索结果："' . htmlspecialchars($keyword) . '"';
                    } else {
                        echo '热门选购商品';
                    }
                ?>
            </h2>
            <div style="font-size:.85rem;color:#64748b;margin-top:4px;">
                共 <?php echo $total_products; ?> 件商品
                <?php if ($brand !== ''): ?>　<span style="background:#eff6ff;color:#2563eb;border-radius:999px;padding:2px 10px;">品牌：<?= h($brand) ?> <a href="<?= h($filter_query(['brand'=>'','page'=>null])) ?>" style="color:#dc2626;text-decoration:none;">×</a></span><?php endif; ?>
                <?php if ($material !== ''): ?>　<span style="background:#eff6ff;color:#2563eb;border-radius:999px;padding:2px 10px;">材质：<?= h($material) ?> <a href="<?= h($filter_query(['material'=>'','page'=>null])) ?>" style="color:#dc2626;text-decoration:none;">×</a></span><?php endif; ?>
                <?php if ($price_min !== null || $price_max !== null): ?>　<span style="background:#eff6ff;color:#2563eb;border-radius:999px;padding:2px 10px;">价格：<?= $price_min !== null ? h((string)$price_min) : '0' ?> - <?= $price_max !== null ? h((string)$price_max) : '不限' ?> <a href="<?= h($filter_query(['price_min'=>'','price_max'=>'','page'=>null])) ?>" style="color:#dc2626;text-decoration:none;">×</a></span><?php endif; ?>
            </div>
        </div>

        <div class="product-grid">
            <?php if ($result && $result->num_rows > 0): ?>
                <?php while($row = $result->fetch_assoc()): ?>
                    <?php
                        $p_name = $row['title'] ?? ($row['name'] ?? '未命名商品');
                        $p_img = $row['image_url'] ?? ($row['image'] ?? '');
                        $p_price = $row['price'] ?? '0.00';
                        // 限时特价：区间内且低于原价时展示特价（划线原价）；拼团活动优先展示团购价
                        $p_flash = flash_price_cents($row);
                        $p_group = isset($row['group_price_cents']) ? (int)$row['group_price_cents'] : 0;
                    ?>
                    <article class="product-card">
                        <div>
                            <div class="product-img-wrapper">
                                <?php if (!empty($p_img) && file_exists($p_img)): ?>
                                    <img src="<?php echo htmlspecialchars($p_img); ?>" alt="<?php echo htmlspecialchars($p_name); ?>">
                                <?php else: ?>
                                    <span style="font-size: 2.5rem;">📦</span>
                                <?php endif; ?>
                            </div>
                            <div class="product-title"><?php echo htmlspecialchars($p_name); ?></div>
                            <?php if (!empty($row['shop_name'])): ?>
                                <div style="font-size: 0.8rem; color: #64748b; margin-bottom: 4px;"><a href="shop.php?id=<?php echo (int)$row['shop_id']; ?>" style="color:#64748b;text-decoration:none;" title="进入店铺主页">🏪 <?php echo htmlspecialchars($row['shop_name']); ?></a></div>
                            <?php endif; ?>
                            <div class="product-price"><?php if ($p_group > 0): ?><span style="text-decoration:line-through;color:#94a3b8;font-size:.8rem;margin-right:4px;">￥<?php echo number_format($p_price, 2); ?></span><strong style="color:#dc2626;">￥<?php echo number_format($p_group / 100, 2); ?></strong><small style="color:#dc2626;"> 拼团价</small><?php elseif ($p_flash !== null): ?><span style="text-decoration:line-through;color:#94a3b8;font-size:.8rem;margin-right:4px;">￥<?php echo number_format($p_price, 2); ?></span><strong style="color:#dc2626;">￥<?php echo number_format($p_flash / 100, 2); ?></strong><small style="color:#dc2626;"> 限时特价</small><?php else: ?>￥<?php echo number_format($p_price, 2); ?><?php endif; ?></div>
                        </div>
                        
                        <a href="detail.php?id=<?php echo $row['id']; ?>" class="btn-buy-link">
                            👁️ 查看商品
                        </a>
                    </article>
                <?php endwhile; ?>
            <?php else: ?>
                <div class="no-data">
                    <p>🌰 暂未找到符合条件的商品。</p >
                </div>
            <?php endif; ?>
        </div>
        <nav class="pagination" aria-label="分页">
        <?php if($page>1): ?><a href="<?= h($filter_query(['page'=>$page-1])) ?>">上一页</a><?php endif; ?>
        <span>第 <?php echo $page; ?> 页 · 共 <?php echo $total_products; ?> 件商品</span>
        <?php if($page*12<$total_products): ?><a href="<?= h($filter_query(['page'=>$page+1])) ?>">下一页</a><?php endif; ?>
        </nav>
    </div><!-- /home-main -->
    </div><!-- /home-body -->
    <div class="floor-elevator" id="floor-elevator" aria-label="楼层导航"></div>
    </main>

    <!-- 公共页脚 -->
    <?php require_once __DIR__.'/../lib/site_footer.php'; render_site_footer(); ?>

    <!-- 右侧浮动挂件：优惠券（仅登录）+ 回到顶部，滚动 400px 后淡入 -->
    <div class="side-float" id="side-float">
        <?php if ($is_logged_in): ?>
        <a href="my_coupons.php" title="我的优惠券">🎟</a>
        <?php endif; ?>
        <a href="my_orders.php" title="我的订单">📋</a>
        <a href="cart.php" title="购物车">🛒<?php if ($is_logged_in && $sideCartQty > 0): ?><i class="dock-badge"><?= min($sideCartQty, 99) ?></i><?php endif; ?></a>
        <a href="javascript:void(0);" id="back-top" title="回到顶部">⬆</a>
    </div>

    <script>
    (function () {
    // 楼层滚动入场 v2（用户反馈"感受不到"后加强）：楼层与楼层内卡片级联错峰入场，
// 一次波浪 0.45s + 每卡递进 45ms（封顶 240ms）；JS 注入类名保无 JS 回退；reduced-motion 守卫
if (localStorage.getItem('hm_motion') !== '0' && 'IntersectionObserver' in window) {
    try {
    var revealTargets = [];
document.querySelectorAll('[data-floor]').forEach(function (s) {
    s.classList.add('floor-reveal');
    revealTargets.push(s);
    s.querySelectorAll('.grid > article.card, .row').forEach(function (c, i) {
        c.classList.add('floor-reveal');
        c.style.setProperty('--reveal-delay', Math.min(i * 45, 240) + 'ms');
        revealTargets.push(c);
    });
});
// 动效开关：站内 localStorage 控制（hm_motion），OS 的 reduce 只作为首次访问初始值——避免 Windows 关动画时用户永远看不到效果
if (localStorage.getItem('hm_motion') === null) localStorage.setItem('hm_motion', '1');
if ('IntersectionObserver' in window) {
    var io = new IntersectionObserver(function (entries) {
        entries.forEach(function (en) {
            if (en.isIntersecting) { en.target.classList.add('floor-in'); io.unobserve(en.target); }
        });
    }, { threshold: 0.1, rootMargin: '0px 0px -40px 0px' });
    revealTargets.forEach(function (el) { io.observe(el); });
} else {
    // 老内核降级（夸克 7.4 实测无 IntersectionObserver）：scroll + getBoundingClientRect 等效检测，全部点亮后自摘监听
    var pending = revealTargets.slice();
    var checkReveal = function () {
        pending = pending.filter(function (el) {
            if (el.getBoundingClientRect().top < window.innerHeight - 40) { el.classList.add('floor-in'); return false; }
            return true;
        });
        if (!pending.length) window.removeEventListener('scroll', checkReveal);
    };
    window.addEventListener('scroll', checkReveal, { passive: true });
    checkReveal();
    } catch (e) {
        // 任何异常立即移除隐藏类，保证内容可见（动画可牺牲，内容不可消失）
        document.querySelectorAll('.floor-reveal').forEach(function (el) { el.classList.remove('floor-reveal'); });
    }
}
// 秒杀横滑箭头：逐卡步进（卡宽 200 + 间距 12）
        var track = document.getElementById('sk-track');
        var prev = document.getElementById('sk-prev');
        var next = document.getElementById('sk-next');
        if (track && prev && next) {
            var step = function () { return 212 * (track.clientWidth > 480 ? 2 : 1); };
            prev.addEventListener('click', function () { track.scrollBy({ left: -step(), behavior: 'smooth' }); });
            next.addEventListener('click', function () { track.scrollBy({ left: step(), behavior: 'smooth' }); });
        }
    })();
    </script>
    <script>
    (function () {
        // 秒杀倒计时：以最近一场结束时间为终点，HH:MM:SS 逐秒递减，归零后整点刷新
        var cd = document.getElementById('sk-countdown');
        if (cd) {
            var endTs = Date.parse(cd.getAttribute('data-end').replace(' ', 'T'));
            var spans = cd.getElementsByTagName('span');
            var pad = function (n) { return (n < 10 ? '0' : '') + n; };
            var tick = function () {
                var left = Math.max(0, Math.floor((endTs - Date.now()) / 1000));
                spans[0].textContent = pad(Math.floor(left / 3600));
                spans[1].textContent = pad(Math.floor(left % 3600 / 60));
                spans[2].textContent = pad(left % 60);
                if (left <= 0) setTimeout(function () { location.reload(); }, 1500);
            };
            tick(); setInterval(tick, 1000);
        }
        // 楼层电梯导航：扫描 [data-floor] 生成圆点，点击平滑定位，滚动监听高亮当前楼层
        var floors = [].slice.call(document.querySelectorAll('[data-floor]'));
        var nav = document.getElementById('floor-elevator');
        if (nav && floors.length) {
            var dots = floors.map(function (s, i) {
                if (!s.id) s.id = 'home-floor-' + i;
                var a = document.createElement('a');
                a.href = '#' + s.id;
                a.textContent = s.getAttribute('data-floor');
                a.title = s.getAttribute('data-floor');
                a.addEventListener('click', function (e) { e.preventDefault(); s.scrollIntoView({ behavior: 'smooth', block: 'start' }); });
                nav.appendChild(a);
                return a;
            });
            var spy = function () {
                nav.classList.toggle('fl-vis', window.scrollY > 400);
                var cur = 0;
                floors.forEach(function (s, i) { if (s.getBoundingClientRect().top < 200) cur = i; });
                dots.forEach(function (a, i) { a.className = i === cur ? 'fl-on' : ''; });
            };
            window.addEventListener('scroll', spy, { passive: true });
            spy();
        }
    })();
    </script>

    <script>
    (function () {
        var input = document.getElementById('search-keyword');
        var box = document.getElementById('search-suggest');
        if (!input || !box) return;
        var timer = null, seq = 0;
        function hide() { box.style.display = 'none'; box.innerHTML = ''; }
        input.addEventListener('input', function () {
            clearTimeout(timer);
            var kw = input.value.trim();
            if (kw.length < 2) { hide(); return; }
            timer = setTimeout(function () {
                var current = ++seq;
                fetch('search_suggest.php?keyword=' + encodeURIComponent(kw))
                    .then(function (res) { return res.json(); })
                    .then(function (list) {
                        if (current !== seq || !Array.isArray(list) || !list.length) { hide(); return; }
                        box.innerHTML = '';
                        list.forEach(function (word) {
                            var li = document.createElement('li');
                            li.textContent = word;
                            li.style.cssText = 'padding:8px 14px;cursor:pointer;border-bottom:1px solid #f1f5f9;';
                            li.addEventListener('mouseenter', function () { li.style.background = '#eff6ff'; });
                            li.addEventListener('mouseleave', function () { li.style.background = '#fff'; });
                            li.addEventListener('click', function () {
                                input.value = word;
                                hide();
                                input.form.submit();
                            });
                            box.appendChild(li);
                        });
                        box.style.display = 'block';
                    })
                    .catch(function () { hide(); });
            }, 300);
        });
        document.addEventListener('click', function (e) {
            if (e.target !== input && !box.contains(e.target)) hide();
        });
    })();
    (function () {
        var sideFloat = document.getElementById('side-float');
        var backTop = document.getElementById('back-top');
        if (sideFloat) {
            var onScroll = function () {
                if (window.scrollY > 400) sideFloat.classList.add('visible');
                else sideFloat.classList.remove('visible');
            };
            window.addEventListener('scroll', onScroll, { passive: true });
            onScroll();
        }
        if (backTop) {
            backTop.addEventListener('click', function () {
                window.scrollTo({ top: 0, behavior: 'smooth' });
            });
        }
    })();
    (function () {
        var bar = document.getElementById('search-fixed-bar');
        var hero = document.querySelector('.home-hero');
        if (!bar) return;
        var mainForm = document.querySelector('.home-hero form.search-form');
        var barForm = bar.querySelector('form');
        function sync() {
            if (!mainForm || !barForm) return;
            ['keyword', 'category_id', 'sort'].forEach(function (name) {
                var src = mainForm.elements[name], dst = barForm.elements[name];
                if (src && dst) dst.value = src.value;
            });
        }
        function onScroll() {
            var threshold = hero ? (hero.offsetTop + hero.offsetHeight) : 280;
            if (window.scrollY > threshold) {
                if (!bar.classList.contains('visible')) { sync(); bar.classList.add('visible'); }
            } else {
                bar.classList.remove('visible');
            }
        }
        window.addEventListener('scroll', onScroll, { passive: true });
        onScroll();
    })();
    </script>

    <!-- Hero 深空天空（低密度：80 星 / 2 光带，无流星无彗星；登录/注册页仍用全屏正常密度） -->
    <script src="js/sky.js?v=10"></script>
</body>
</html>