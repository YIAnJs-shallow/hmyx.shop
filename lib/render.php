<?php
// 页面骨架渲染（自 lib/shop.php 拆出，逻辑逐字未改）
require_once __DIR__ . '/settings.php'; // 站点设置（站点名 / 页脚文案）


// ===== 全站统一品牌 logo（2026-10-21）：SVG 商标此前只在首页内联，其余页面是纯文字，统一抽公共函数复用 =====
// SVG 商标：蓝色渐变圆角购物包 + 白色提手/分隔线 + 橙色星。help.php 为不连库静态链路，内联了同款 SVG（改动需两处同步）
function site_logo_svg(int $size = 36): string {
    return '<svg viewBox="0 0 100 100" width="'.$size.'" height="'.$size.'" aria-hidden="true"><defs><linearGradient id="logoBlue" x1="0%" y1="0%" x2="100%" y2="100%"><stop offset="0%" stop-color="#3b82f6"/><stop offset="100%" stop-color="#1d4ed8"/></linearGradient></defs><rect x="15" y="25" width="70" height="65" rx="14" fill="url(#logoBlue)"/><path d="M 35 25 A 15 15 0 0 1 65 25" fill="none" stroke="#ffffff" stroke-width="6" stroke-linecap="round"/><path d="M 35 45 L 35 70 M 65 45 L 65 70 M 35 57 L 65 57" fill="none" stroke="#ffffff" stroke-width="6" stroke-linecap="round"/><path d="M 75 18 L 77 25 L 84 27 L 77 29 L 75 36 L 73 29 L 66 27 L 73 25 Z" fill="#f59e0b"/></svg>';
}


// 完整品牌锁定版式（SVG + 中英文双行字标），内联样式自包含，任何页面无需额外 CSS 即可正确渲染
function site_logo_html(): string {
    return '<div class="logo"><a href="index.php" style="display:flex;align-items:center;gap:10px;text-decoration:none;">'.site_logo_svg()
        .'<span style="display:flex;flex-direction:column;line-height:1.1;"><span style="font-size:1.3rem;font-weight:800;color:#1e293b;">惠蒙优选</span><span style="font-size:0.55rem;font-weight:700;color:#2563eb;letter-spacing:1.2px;">HUIMENG CHOICE</span></span></a></div>';
}


function page_start($title) {
    // 深空星空皮肤（2026-12-17）：skin 层 sky-theme.css 必须排在 shop.css 之后才覆盖得动
    echo '<!doctype html><html lang="zh-CN" class="sky-root"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>'.h($title).' · '.h(setting('site_name')).'</title><link rel="stylesheet" href="css/shop.css?v=22"><link rel="stylesheet" href="css/sky-theme.css?v=26"></head><body class="sky-bg"><canvas id="sky-canvas" data-density="low" aria-hidden="true"></canvas><header>'.site_logo_html().'<nav><a href="index.php">首页</a><a href="mall.php">商城</a><a href="c2c_publish.php">发布闲置</a><a href="c2c_trade.php">我的交易</a><a href="cart.php">购物车</a><a href="favorites.php">收藏</a><a href="my_coupons.php">优惠券</a><a href="my_orders.php">我的订单</a><a href="groups.php">我的拼团</a><a href="notifications.php">消息';
    if (!empty($_SESSION['user_id'])) {
        // 未读角标：一次性 COUNT 查询
        $unread = (int)one('SELECT COUNT(*) AS n FROM user_notifications WHERE user_id=? AND read_at IS NULL', [(int)$_SESSION['user_id']])['n'];
        if ($unread > 0) echo '<sup style="color:#dc2626;font-weight:700;">'.(int)$unread.'</sup>';
    }
    echo '</a><a href="addresses.php">收货地址</a><a href="user_center.php">个人中心</a>';
    if (in_array($_SESSION['role'] ?? '',['admin','merchant'],true)) echo '<a href="admin_orders.php">发货 / 售后</a>';
    echo '</nav></header><main><h1>'.h($title).'</h1>';
    if (isset($_SESSION['notice'])) { echo '<p class="notice" role="status">'.h($_SESSION['notice']).'</p>'; unset($_SESSION['notice']); }
}


function page_end() {
    // 购物车角标（登录态，一次 COUNT 汇总）
    $dockCart = 0;
    if (!empty($_SESSION['user_id'])) {
        $dockCart = (int)one('SELECT COALESCE(SUM(quantity),0) AS q FROM cart WHERE user_id=?', [(int)$_SESSION['user_id']])['q'];
    }
    echo '</main><footer>'.h(setting('footer_text'))
        .'<span class="footer-support">客服邮箱 '.h(setting('support_email')).' · 电话 '.h(setting('support_phone')).' · '.h(setting('service_hours')).'</span></footer>';
    // 全前台右侧悬浮 dock（京东式）：默认潜藏，滚动超 300px 浮现（.dock-on），纯 CSS/JS 无依赖
    echo '<div class="site-dock" id="site-dock">'
        . '<button type="button" class="dock-btn" id="dock-top" title="回到顶部">🔝</button>'
        . '<a class="dock-btn" href="my_orders.php" title="我的订单">📋</a>'
        . '<a class="dock-btn" href="cart.php" title="购物车">🛒' . ($dockCart > 0 ? '<i class="dock-badge">' . min($dockCart, 99) . '</i>' : '') . '</a>'
        . '<a class="dock-btn" href="help.php" title="帮助中心">❓</a>'
        . '<button type="button" class="dock-btn motion-toggle" id="motion-toggle" title="开/关页面动效">✨</button>'
        . '</div>';
    echo '<script>(function(){var d=document.getElementById("site-dock"),t=document.getElementById("dock-top");if(!d)return;'
        . 'window.addEventListener("scroll",function(){d.classList.toggle("dock-on",window.scrollY>300);},{passive:true});'
        . 'if(t)t.addEventListener("click",function(){window.scrollTo({top:0,behavior:"smooth"});});'
        . 'var mt=document.getElementById("motion-toggle");'
        . 'if(mt){if(localStorage.getItem("hm_motion")===null)localStorage.setItem("hm_motion","1");'
        . 'var sync=function(){mt.style.opacity=localStorage.getItem("hm_motion")==="0"?"0.4":"1";};'
        . 'mt.addEventListener("click",function(){localStorage.setItem("hm_motion",localStorage.getItem("hm_motion")==="0"?"1":"0");sync();location.reload();});sync();}'
        . '})();</script>';
    echo doubao_orb_html();
    echo '<script src="js/doubao-orb.js?v=1" defer></script>';
    echo '<script src="js/sky.js?v=10" defer></script></body></html>';
}

// 站内「豆包」圆球客服（2026-12-18）：全站常驻，右下角悬浮，点开即对话（走后端 doubao_chat.php）
// 抽成函数：page_end() 与首页 views/index.php（自带整页骨架、不走 page_end）共用同一段结构，避免两处手抄漂移
function doubao_orb_html() {
    return '<div class="doubao-wrap" id="doubao-wrap" data-csrf="' . h(csrf_token()) . '">'
        . '<button type="button" class="doubao-orb" id="doubao-orb" aria-label="豆包 AI 导购客服" aria-expanded="false" title="豆包 AI 导购">豆包</button>'
        . '<section class="doubao-panel" id="doubao-panel" hidden aria-label="豆包对话">'
        . '<header class="dp-head"><span class="dp-avatar">豆</span><div><b>豆包</b><small>惠蒙优选 · AI 导购</small></div>'
        . '<button type="button" class="dp-close" id="doubao-close" aria-label="关闭对话">×</button></header>'
        . '<div class="dp-body" id="doubao-body"><div class="dp-msg dp-bot">你好，我是豆包。想找什么商品，或者想问下单、物流、退换货，直接说～</div></div>'
        . '<form class="dp-foot" id="doubao-form"><input type="text" id="doubao-input" maxlength="200" placeholder="问我怎么挑、怎么退…" autocomplete="off" aria-label="输入问题">'
        . '<button type="submit" id="doubao-send">发送</button></form>'
        . '</section></div>';
}


function action_button($orderId, $action, $label) {
    return '<form class="inline" method="post" action="order_action.php">'.csrf_field().'<input type="hidden" name="order_id" value="'.(int)$orderId.'"><button name="action" value="'.h($action).'">'.h($label).'</button></form>';
}
