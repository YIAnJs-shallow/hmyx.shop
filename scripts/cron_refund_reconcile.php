<?php
// 渠道退款补单扫描：重试 refund_failed，收回卡在 refunding 超过 5 分钟的单再重试
// 覆盖两条链路：仅退款（refund_requests）与退货退款（after_sale_requests，收货那一步退款）
// 幂等保证：同一申请的 out_request_no 固定，重复调用支付宝不会重复退款
// 用法：php scripts/cron_refund_reconcile.php（建议每 10 分钟）
require_once __DIR__ . '/../lib/shop.php';

$limit = 20;
$candidates = rows("SELECT r.id, r.order_id, r.status, r.out_request_no, o.order_no, s.user_id AS owner_uid
    FROM refund_requests r
    JOIN orders o ON o.id=r.order_id
    LEFT JOIN shops s ON s.id=o.shop_id
    WHERE (r.status='refund_failed' AND r.attempt_count < 3)
       OR (r.status='refunding' AND r.updated_at < NOW() - INTERVAL 5 MINUTE)
    ORDER BY r.updated_at ASC LIMIT " . (int)$limit);

$ok = 0; $skip = 0; $fail = 0;
foreach ($candidates as $c) {
    $ownerUid = (int)($c['owner_uid'] ?? 0);
    if ($ownerUid <= 0) { $skip++; continue; } // 无店主（老数据）只能人工处理
    if ($c['status'] === 'refunding') {
        // 进程在调用渠道时中断：先落回失败态，让 change_order 的退款分支重新接管
        query("UPDATE refund_requests SET status='refund_failed',last_error=? WHERE id=? AND status='refunding'",
            ['调用渠道超时未回执，已转入重试队列', (int)$c['id']]);
    }
    try {
        change_order((int)$c['order_id'], $ownerUid, 'refund_approve', []);
        $ok++;
    } catch (Throwable $e) {
        if (!($e instanceof DomainException)) error_log('cron refund reconcile ' . $c['id'] . ': ' . $e->getMessage());
        $fail++;
    }
}

// 退货退款链路：买家已寄回、商家确认收货后的渠道退款
$asCandidates = rows("SELECT a.id, a.order_id, a.status, a.out_request_no, o.order_no, s.user_id AS owner_uid
    FROM after_sale_requests a
    JOIN orders o ON o.id=a.order_id
    LEFT JOIN shops s ON s.id=o.shop_id
    WHERE (a.status='refund_failed' AND a.attempt_count < 3)
       OR (a.status='refunding' AND a.updated_at < NOW() - INTERVAL 5 MINUTE)
    ORDER BY a.updated_at ASC LIMIT " . (int)$limit);

$asOk = 0; $asSkip = 0; $asFail = 0;
foreach ($asCandidates as $c) {
    $ownerUid = (int)($c['owner_uid'] ?? 0);
    if ($ownerUid <= 0) { $asSkip++; continue; }
    if ($c['status'] === 'refunding') {
        query("UPDATE after_sale_requests SET status='refund_failed',last_error=? WHERE id=? AND status='refunding'",
            ['调用渠道超时未回执，已转入重试队列', (int)$c['id']]);
    }
    try {
        change_order((int)$c['order_id'], $ownerUid, 'after_sale_receive', []);
        $asOk++;
    } catch (Throwable $e) {
        if (!($e instanceof DomainException)) error_log('cron after-sale reconcile ' . $c['id'] . ': ' . $e->getMessage());
        $asFail++;
    }
}

echo 'refund reconcile done: refund ok=' . $ok . ' fail=' . $fail . ' skip=' . $skip
    . ' | after_sale ok=' . $asOk . ' fail=' . $asFail . ' skip=' . $asSkip . PHP_EOL;
