<?php
// C2C 定时任务：发货满 7 天自动确认收货（cron 每 10 分钟跑一次即可）
// 用法：php scripts/cron_c2c.php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__.'/../lib/c2c.php';
$n = c2c_auto_confirm();
echo 'auto-confirmed: '.$n.PHP_EOL;
