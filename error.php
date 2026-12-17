<?php
// 统一错误页入口：既供 Apache ErrorDocument 调用（读 REDIRECT_STATUS），也可直接 /error.php?code=404 预览
// 不加载数据库与会话，保证 MySQL 挂掉时也能正常出页
require_once __DIR__ . '/lib/errors.php';

$code = (int)($_GET['code'] ?? ($_SERVER['REDIRECT_STATUS'] ?? 404));
if (!in_array($code, [403, 404, 500, 503], true)) $code = 404;

// 错误页自身也是有个性的页面，顺手带上安全响应头
if (!headers_sent()) {
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: SAMEORIGIN');
}
error_page_render($code);
