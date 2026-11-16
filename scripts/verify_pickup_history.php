<?php
// 只读验证：检查历史订单快照中是否含自提点信息
require_once __DIR__ . '/../lib/shop.php';

$cnt = one("SELECT COUNT(*) AS cnt FROM orders WHERE receiver_address LIKE '%自提%' OR receiver_address LIKE '%取件%'")['cnt'];
echo "历史订单中包含'自提'或'取件'关键词的数量: $cnt\n";

if ($cnt > 0) {
    // 读取前3条样本
    $samples = rows("SELECT id, order_no, receiver_address FROM orders WHERE receiver_address LIKE '%自提%' OR receiver_address LIKE '%取件%' LIMIT 3");
    echo "\n样本订单（前3条）：\n";
    foreach ($samples as $s) {
        echo "订单号: {$s['order_no']}, 地址快照: {$s['receiver_address']}\n";
    }
} else {
    echo "✓ 无历史自提点订单，my_orders.php 显示逻辑可简化\n";
}

exit(0);
