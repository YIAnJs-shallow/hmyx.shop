<?php
// lib/settlement.php — 平台佣金与商户结算
// 口径（与对账单/看板一致）：佣金基数 = 实付 = 商品合计 − 优惠金额 − 积分抵现 − 会员折扣
// 不变量：
//  1) 费率在支付成功那一刻快照进 orders.commission_rate，之后改费率不影响历史单
//  2) 只有 completed 且确认收货满 7 天的订单进结算，退款单不进
//  3) 结算单按 (shop_id, period_start, period_end) 唯一，重复生成返回已有单
//  4) net_cents = gross_cents − commission_cents + adjust_cents（恒等式，可按订单明细重算）

/** 店铺佣金费率（百分比）；店铺不存在或未配置返回 0 */
function shop_commission_rate($shopId) {
    $shopId = (int)$shopId;
    if ($shopId <= 0) return 0.0;
    $row = one('SELECT commission_rate FROM shops WHERE id=?', [$shopId]);
    return $row ? (float)$row['commission_rate'] : 0.0;
}

/** 佣金基数（分）：实付金额；异常数据兜底为 0，不产生负佣金 */
function commission_base_cents(array $order) {
    $base = (int)round(((float)$order['total_amount'] - (float)$order['discount_amount']) * 100)
        - (int)($order['points_discount_cents'] ?? 0)
        - (int)($order['member_discount_cents'] ?? 0);
    return $base > 0 ? $base : 0;
}

/** 支付成功：写佣金快照并置待结算（已写过则跳过，保证幂等） */
function settle_snapshot_on_paid(array $order) {
    if (in_array((string)($order['settle_status'] ?? 'none'), ['pending', 'settled'], true)) return;
    $rate = shop_commission_rate((int)($order['shop_id'] ?? 0));
    $base = commission_base_cents($order);
    $cents = $rate > 0 ? (int)round($base * $rate / 100) : 0;
    query("UPDATE orders SET commission_rate=?,commission_cents=?,settle_status='pending' WHERE id=? AND settle_status='none'",
        [$rate, $cents, (int)$order['id']]);
}

/** 订单退款/取消：退出结算（已进结算单的保留，靠跨期调整冲回） */
function settle_exclude_order($orderId) {
    query("UPDATE orders SET settle_status='none' WHERE id=? AND settle_status<>'settled'", [(int)$orderId]);
}

/** 可结算（待结算）金额：completed 且过售后期、未进结算单的订单净额 */
function settle_pending_totals($shopId) {
    $row = one("SELECT COUNT(*) AS n,
            COALESCE(SUM(ROUND((o.total_amount-o.discount_amount)*100)-o.points_discount_cents-o.member_discount_cents-o.commission_cents),0) AS net
        FROM orders o
        WHERE o.shop_id=? AND o.status='completed' AND o.settle_status='pending'
          AND o.completed_at IS NOT NULL AND o.completed_at < NOW() - INTERVAL 7 DAY
          AND NOT EXISTS(SELECT 1 FROM refund_requests r WHERE r.order_id=o.id AND r.status='approved')
          AND NOT EXISTS(SELECT 1 FROM after_sale_requests a WHERE a.order_id=o.id AND a.status='refunded')", [(int)$shopId]);
    return ['count' => (int)($row['n'] ?? 0), 'net_cents' => (int)($row['net'] ?? 0)];
}

/** 结算单列表（$shopId=null 表示后台看全部） */
function settlement_list($shopId = null, $status = null, $limit = 50) {
    $where = '1=1'; $params = [];
    if ($shopId !== null) { $where .= ' AND s.shop_id=?'; $params[] = (int)$shopId; }
    if ($status !== null && in_array($status, ['pending', 'confirmed', 'paid'], true)) { $where .= ' AND s.status=?'; $params[] = $status; }
    return rows('SELECT s.*, sh.shop_name FROM settlements s LEFT JOIN shops sh ON sh.id=s.shop_id
        WHERE '.$where.' ORDER BY s.period_start DESC, s.id DESC LIMIT '.(int)$limit, $params);
}

/** 结算单汇总：待确认 / 待打款 / 已打款 */
function settlement_totals($shopId = null) {
    $where = $shopId === null ? '1=1' : 'shop_id='.(int)$shopId;
    $rows = rows("SELECT status, COUNT(*) AS n, COALESCE(SUM(net_cents),0) AS total FROM settlements WHERE $where GROUP BY status");
    $out = ['pending' => ['n' => 0, 'total' => 0], 'confirmed' => ['n' => 0, 'total' => 0], 'paid' => ['n' => 0, 'total' => 0]];
    foreach ($rows as $r) $out[$r['status']] = ['n' => (int)$r['n'], 'total' => (int)$r['total']];
    return $out;
}

/** 生成某商户某月结算单（幂等）；返回 ['id'=>, 'existed'=>bool] */
function settlement_generate($shopId, $month) {
    $shopId = (int)$shopId;
    if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/D', (string)$month)) throw new DomainException('月份格式须为 Y-m');
    if (!one('SELECT id FROM shops WHERE id=?', [$shopId])) throw new DomainException('店铺不存在');
    $start = $month.'-01'; $end = date('Y-m-d', strtotime($start.' +1 month'));
    $from = $start.' 00:00:00'; $to = $end.' 00:00:00';

    $exist = one('SELECT id FROM settlements WHERE shop_id=? AND period_start=? AND period_end=?', [$shopId, $start, $end]);
    if ($exist) return ['id' => (int)$exist['id'], 'existed' => true];

    $conn = $GLOBALS['conn'];
    $conn->begin_transaction();
    try {
    // 可结订单：本期完成、过售后期、未退款、未进结算单
    $orders = rows("SELECT o.id,o.total_amount,o.discount_amount,o.points_discount_cents,o.member_discount_cents,o.commission_cents
        FROM orders o
        WHERE o.shop_id=? AND o.status='completed' AND o.settle_status='pending'
          AND o.completed_at IS NOT NULL AND o.completed_at>=? AND o.completed_at<?
          AND o.completed_at < NOW() - INTERVAL 7 DAY
          AND NOT EXISTS(SELECT 1 FROM refund_requests r WHERE r.order_id=o.id AND r.status='approved')
          AND NOT EXISTS(SELECT 1 FROM after_sale_requests a WHERE a.order_id=o.id AND a.status='refunded')
        FOR UPDATE", [$shopId, $from, $to]);

    $gross = 0; $commission = 0; $ids = [];
    foreach ($orders as $o) {
        $gross += commission_base_cents($o);
        $commission += (int)$o['commission_cents'];
        $ids[] = (int)$o['id'];
    }

    // 本期发生的退款金额（披露列，不计入应结：已结算/未结算都以"未退款订单"为基数）
    $refundRow = one("SELECT COUNT(*) AS n,
            COALESCE(SUM(ROUND((o.total_amount-o.discount_amount)*100)-o.points_discount_cents-o.member_discount_cents),0) AS c
        FROM orders o JOIN refund_requests r ON r.order_id=o.id
        WHERE o.shop_id=? AND r.status='approved' AND r.processed_at>=? AND r.processed_at<?", [$shopId, $from, $to]);
    $refundCents = (int)($refundRow['c'] ?? 0);

    // 跨期退款调整：上期已结算、本期才退完的单，商户需退回已结净额（负数）
    $crossRow = one("SELECT COALESCE(SUM(ROUND((o.total_amount-o.discount_amount)*100)-o.points_discount_cents-o.member_discount_cents-o.commission_cents),0) AS c
        FROM orders o JOIN refund_requests r ON r.order_id=o.id
        WHERE o.shop_id=? AND o.settlement_id IS NOT NULL AND r.status='approved' AND r.processed_at>=? AND r.processed_at<?",
        [$shopId, $from, $to]);
    $adjust = -(int)($crossRow['c'] ?? 0);

    $net = $gross - $commission + $adjust;
    query('INSERT INTO settlements(shop_id,period_start,period_end,gross_cents,refund_cents,commission_cents,adjust_cents,net_cents,status) VALUES(?,?,?,?,?,?,?,?,?)',
        [$shopId, $start, $end, $gross, $refundCents, $commission, $adjust, $net, 'pending']);
    $settlementId = (int)$GLOBALS['conn']->insert_id;
    if ($ids) {
        query('UPDATE orders SET settlement_id=?,settle_status=\'settled\' WHERE id IN ('.implode(',', $ids).')', [$settlementId]);
    }
    if (function_exists('audit_log')) audit_log('settlement.generate', 'settlement', (string)$settlementId, ['shop_id' => $shopId, 'month' => $month, 'orders' => count($ids), 'net' => $net], 'success', true);
    $conn->commit();
    return ['id' => $settlementId, 'existed' => false];
    } catch (Throwable $e) { $conn->rollback(); throw $e; }
}

/** 管理员确认结算单（pending → confirmed） */
function settlement_confirm($id, $adminId) {
    $s = one('SELECT * FROM settlements WHERE id=? FOR UPDATE', [(int)$id]);
    if (!$s) throw new DomainException('结算单不存在');
    if ($s['status'] !== 'pending') throw new DomainException('只有待确认的结算单可以确认');
    query("UPDATE settlements SET status='confirmed',confirmed_by=?,confirmed_at=NOW() WHERE id=? AND status='pending'", [(int)$adminId, (int)$id]);
    if (function_exists('audit_log')) audit_log('settlement.confirm', 'settlement', (string)$id, ['net' => $s['net_cents']], 'success', true);
}

/** 管理员登记线下打款（confirmed → paid） */
function settlement_mark_paid($id, $payRef, $remark = '') {
    $payRef = trim((string)$payRef);
    if (mb_strlen($payRef) < 4 || mb_strlen($payRef) > 100) throw new DomainException('请填写 4 至 100 字的打款流水号');
    $s = one('SELECT * FROM settlements WHERE id=? FOR UPDATE', [(int)$id]);
    if (!$s) throw new DomainException('结算单不存在');
    if ($s['status'] !== 'confirmed') throw new DomainException('结算单须先确认后才能登记打款');
    query("UPDATE settlements SET status='paid',paid_at=NOW(),pay_ref=?,remark=? WHERE id=? AND status='confirmed'",
        [$payRef, mb_substr(trim((string)$remark), 0, 255), (int)$id]);
    if (function_exists('audit_log')) audit_log('settlement.paid', 'settlement', (string)$id, ['ref' => $payRef, 'net' => $s['net_cents']], 'success', true);
}

/** 结算状态中文名 */
function settlement_status_name($s) {
    return ['pending' => '待确认', 'confirmed' => '待打款', 'paid' => '已打款'][$s] ?? (string)$s;
}

/** 退款状态中文名（含真实渠道两态） */
function refund_status_name($s) {
    return ['pending' => '待处理', 'refunding' => '渠道退款处理中', 'approved' => '已退款', 'refund_failed' => '渠道退款失败', 'rejected' => '已拒绝'][$s] ?? (string)$s;
}
