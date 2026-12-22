<?php
// 兼容旧入口：集市已合并为首页（index.php），这里只做 301 转发，保留筛选参数
$qs = (string)($_SERVER['QUERY_STRING'] ?? '');
header('Location: index.php'.($qs !== '' ? '?'.$qs : ''), true, 301);
exit;
