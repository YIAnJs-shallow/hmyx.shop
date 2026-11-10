<?php
// 统计报表（自 lib/shop.php 拆出，逻辑逐字未改）


// ===== 运营数据看板：近 7/30 天核心指标纯读聚合（口径：实付分 = total_amount − discount_amount − points_discount_cents − member_discount_cents，与退款口径决策一致） =====
// 返回各维度数组：窗口内订单数/已支付单数/GMV 分、状态分布、支付方式分布、销量 TOP10、退款率
function admin_stats_overview() {
    $paidStates = "('paid','shipped','completed')";
    $out = [];
    foreach ([7 => 'last7', 30 => 'last30'] as $days => $key) {
        $row = one("SELECT COUNT(*) AS orders,
                           SUM(status IN $paidStates) AS paid_orders,
                           COALESCE(SUM(CASE WHEN status IN $paidStates
                                             THEN ROUND((total_amount - discount_amount) * 100) - points_discount_cents - member_discount_cents
                                             ELSE 0 END), 0) AS gmv_cents
                    FROM orders
                    WHERE created_at >= NOW() - INTERVAL $days DAY");
        $out[$key . '_orders'] = (int)$row['orders'];
        $out[$key . '_paid_orders'] = (int)$row['paid_orders'];
        $out[$key . '_gmv_cents'] = (int)$row['gmv_cents'];
    }
    // 近 30 天订单状态分布
    $out['status_dist'] = [];
    foreach (rows("SELECT status, COUNT(*) AS cnt FROM orders
                   WHERE created_at >= NOW() - INTERVAL 30 DAY
                   GROUP BY status ORDER BY cnt DESC") as $r) {
        $out['status_dist'][$r['status']] = (int)$r['cnt'];
    }
    // 近 30 天支付方式分布（已支付口径）
    $out['payment_dist'] = [];
    foreach (rows("SELECT payment_method, COUNT(*) AS cnt FROM orders
                   WHERE created_at >= NOW() - INTERVAL 30 DAY AND status IN $paidStates AND payment_method IS NOT NULL
                   GROUP BY payment_method ORDER BY cnt DESC") as $r) {
        $out['payment_dist'][$r['payment_method']] = (int)$r['cnt'];
    }
    // 近 30 天销量 TOP10 商品（已支付口径，order_items 聚合，商品可能已删则用快照标题）
    $out['top_products'] = rows("SELECT oi.product_id, COALESCE(oi.product_title, p.title, '（已删除商品）') AS title,
                                        SUM(oi.quantity) AS sold
                                 FROM order_items oi
                                 JOIN orders o ON o.id = oi.order_id
                                 LEFT JOIN products p ON p.id = oi.product_id
                                 WHERE o.created_at >= NOW() - INTERVAL 30 DAY AND o.status IN $paidStates
                                 GROUP BY oi.product_id, oi.product_title, p.title
                                 ORDER BY sold DESC, oi.product_id ASC
                                 LIMIT 10");
    // 退款率：近 30 天审批通过的退款单 / 近 30 天已支付单（分母为 0 时返回 null 而非除零）
    $refunds = (int)one("SELECT COUNT(*) AS c FROM refund_requests
                         WHERE created_at >= NOW() - INTERVAL 30 DAY AND status='approved'")['c'];
    $out['refund_approved_30d'] = $refunds;
    $out['refund_rate_30d'] = $out['last30_paid_orders'] > 0
        ? round($refunds / $out['last30_paid_orders'] * 100, 1)
        : null;
    return $out;
}


// ===== 商户对账单：按自然月导出本店订单 CSV 行（页面输出与测试共用；金额以分为单位，数字列前加制表符防 Excel 科学计数） =====
function shop_statement_rows($shopId, $month) {
    if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/D', (string)$month)) throw new DomainException('月份格式须为 Y-m');
    $start = $month.'-01 00:00:00';
    $end = date('Y-m-d H:i:s', strtotime($start.' +1 month'));
    $orders = rows("SELECT order_no,created_at,paid_at,status,total_amount,discount_amount,express_no
        FROM orders WHERE shop_id=? AND status IN ('paid','shipped','completed','cancelled') AND created_at>=? AND created_at<? ORDER BY id",
        [(int)$shopId, $start, $end]);
    $rows = [['订单号','下单时间','支付时间','订单状态','商品合计（元）','优惠金额（元）','实付金额（元）','运单号']];
    $sales = 0; $discount = 0; $paid = 0;
    foreach ($orders as $o) {
        $s = (int)round(((float)$o['total_amount']) * 100);
        $d = (int)round(((float)$o['discount_amount']) * 100);
        $sales += $s; $discount += $d; $paid += $s - $d;
        $rows[] = [$o['order_no'], (string)$o['created_at'], $o['paid_at'] !== null ? (string)$o['paid_at'] : '', status_name($o['status']),
            "\t".money($s), "\t".money($d), "\t".money($s - $d), (string)($o['express_no'] ?? '')];
    }
    $rows[] = ['汇总', "\t".count($orders), '', '', "\t".money($sales), "\t".money($discount), "\t".money($paid), ''];
    return $rows;
}
