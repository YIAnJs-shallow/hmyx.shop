<?php
// 支付结果主动查单补单：notify/return 回调丢失时（含本地 localhost 收不到异步通知），凭订单号反查支付宝救单。
// 只处理近 24 小时内的 pending 订单，单次最多 50 单；确认 TRADE_SUCCESS/FINISHED 且金额一致才置为已支付。
// 幂等：已 paid 的单不再进候选；change_order('pay') 自身也会拒绝重复支付。
// 用法：php scripts/cron_alipay_sync.php（建议每 10 分钟，与 cron_refund_reconcile.php 同频）
require_once __DIR__ . '/../lib/shop.php';
require_once __DIR__ . '/../lib/alipay.php';

if (!defined('ALIPAY_SANDBOX_APP_ID') || ALIPAY_SANDBOX_APP_ID === '') {
    echo 'alipay sync skipped: 沙箱未配置' . PHP_EOL;
    exit(0);
}

$candidates = rows("SELECT * FROM orders
    WHERE status='pending' AND created_at > NOW() - INTERVAL 24 HOUR
    ORDER BY created_at ASC LIMIT 50");

$paid = 0; $still = 0; $fail = 0;
foreach ($candidates as $order) {
    // 未向支付宝发起过的单（演示支付/未点支付宝）反查会返回交易不存在，按未付处理不计失败
    $result = alipay_confirm_payment($order);
    if ($result['status'] === 'paid') { $paid++; continue; }
    if (in_array($result['status'], ['pending', 'query_failed', 'not_pending'], true)) { $still++; continue; }
    $fail++;
    echo 'order ' . $order['order_no'] . ' -> ' . $result['status'] . ': ' . $result['message'] . PHP_EOL;
}

echo 'alipay sync done: scanned=' . count($candidates) . ' paid=' . $paid . ' unpaid=' . $still . ' abnormal=' . $fail . PHP_EOL;
