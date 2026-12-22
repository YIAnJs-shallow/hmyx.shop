<?php
// C2C 闲置担保交易：保证金账本 + 订单状态机 + 争议裁决
// 约定：金额统一 INT 分；保证金余额 = c2c_deposit_entries 流水求和（冻结当场扣减，绝无冗余余额字段）
require_once __DIR__.'/shop.php';

/** 基点换算：10000 基点 = 100%，四舍五入到分 */
function c2c_bp($cents, $bp) { return (int)round(((int)$cents) * ((int)$bp) / 10000); }

/** 本单该收多少佣金：面交档更低（平台几乎无成本），快递/跑腿走标准档 */
function c2c_commission_for($cents, $tier, $mode = 'express') {
    $rule = c2c_rule($tier);
    $bp = $mode === 'meet' ? (int)($rule['commission_bp_meet'] ?? 50) : (int)$rule['commission_bp'];
    return ['bp'=>$bp, 'cents'=>c2c_bp($cents, $bp)];
}

/** 本单该冻结多少保证金：低于品类阈值直接免（骗也骗不了多少，收保证金反劝退） */
function c2c_deposit_for($cents, $tier) {
    $rule = c2c_rule($tier);
    if ((int)$cents <= (int)($rule['deposit_free_below_cents'] ?? 5000)) return 0;
    return c2c_bp($cents, (int)$rule['deposit_bp']);
}

/** 品类费率表（一次查询内缓存） */
function c2c_rules() {
    static $rules = null;
    if ($rules === null) {
        $rules = [];
        foreach (rows('SELECT * FROM c2c_commission_rules') as $r) $rules[$r['tier']] = $r;
    }
    return $rules;
}
function c2c_rule($tier) {
    $rules = c2c_rules();
    return isset($rules[$tier]) ? $rules[$tier] : ['tier'=>'daily','label'=>'日用百货','commission_bp'=>100,'deposit_bp'=>10000,'note'=>''];
}
function c2c_tier_label($tier) { $r = c2c_rule($tier); return $r['label']; }
function c2c_tier_options() { return c2c_rules(); }

/** 保证金余额（可用） */
function c2c_balance($userId) {
    $r = one('SELECT COALESCE(SUM(amount_cents),0) AS b FROM c2c_deposit_entries WHERE user_id=?', [(int)$userId]);
    return (int)($r['b'] ?? 0);
}
/** 在途冻结额（由订单推导，便于对账） */
function c2c_frozen($userId) {
    $r = one("SELECT COALESCE(SUM(deposit_cents),0) AS f FROM c2c_orders WHERE seller_id=? AND status IN ('pending_pay','paid_escrow','shipped','disputed')", [(int)$userId]);
    return (int)($r['f'] ?? 0);
}
function c2c_ledger($userId, $orderId, $type, $amount, $note = '') {
    query('INSERT INTO c2c_deposit_entries(user_id,order_id,type,amount_cents,note) VALUES(?,?,?,?,?)',
        [(int)$userId, $orderId === null ? null : (int)$orderId, $type, (int)$amount, mb_substr((string)$note, 0, 200)]);
}

/** 按用户串行化下单/结算，避免余额被并发击穿（MySQL 命名锁，测试库同样可用） */
function c2c_lock($key) {
    $r = one('SELECT GET_LOCK(?,5) AS l', [$key]);
    return (int)($r['l'] ?? 0) === 1;
}
function c2c_release($key) { query('SELECT RELEASE_LOCK(?)', [$key]); }

function c2c_order($orderId) { return one('SELECT * FROM c2c_orders WHERE id=?', [(int)$orderId]); }

/**
 * 下单：校验商品在售、非自买、卖家保证金足额；锁定商品、建单、冻结保证金
 * @return array{id:int,order_no:string,deposit:int,commission:int}
 */
function c2c_order_create($buyerId, $itemId, array $receiver) {
    global $conn;
    $name = trim((string)($receiver['name'] ?? ''));
    $phone = trim((string)($receiver['phone'] ?? ''));
    $addr = trim((string)($receiver['address'] ?? ''));
    if ($name === '' || $phone === '' || $addr === '') throw new DomainException('请填写完整的收货人、手机号和地址');
    if (!preg_match('/^1[3-9]\d{9}$/', $phone)) throw new DomainException('手机号格式不正确');
    $item = one('SELECT * FROM c2c_items WHERE id=?', [(int)$itemId]);
    if (!$item) throw new DomainException('商品不存在');
    if ($item['status'] !== 'on_sale') throw new DomainException('商品已被下单或已下架');
    if ((int)$item['seller_id'] === (int)$buyerId) throw new DomainException('不能购买自己发布的商品');
    $price = (int)$item['price_cents'];
    $tier = (string)$item['category_tier'];
    $deposit = c2c_deposit_for($price, $tier);
    $commission = c2c_bp($price, (int)$item['commission_bp']);
    $sellerId = (int)$item['seller_id'];
    $lockKey = 'c2c_dep_'.$sellerId;
    if (!c2c_lock($lockKey)) throw new DomainException('系统繁忙，请稍后重试');
    try {
        $item = one('SELECT * FROM c2c_items WHERE id=?', [(int)$itemId]);
        if ($item['status'] !== 'on_sale') throw new DomainException('商品已被下单或已下架');
        $bal = c2c_balance($sellerId);
        if ($bal < $deposit) throw new DomainException('卖家保证金不足（可用 '.money($bal).'，需 '.money($deposit).'），暂不可下单');
        $stmt = query("UPDATE c2c_items SET status='locked' WHERE id=? AND status='on_sale'", [(int)$itemId]);
        if ($stmt->affected_rows !== 1) throw new DomainException('商品已被他人拍下');
        $orderNo = 'C'.date('ymdHis').strtoupper(bin2hex(random_bytes(2)));
        query('INSERT INTO c2c_orders(order_no,item_id,buyer_id,seller_id,item_title,item_tier,item_price_cents,total_cents,deposit_cents,commission_bp,commission_cents,seller_income_cents,receiver_name,receiver_phone,receiver_address) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
            [$orderNo, (int)$itemId, (int)$buyerId, $sellerId, $item['title'], $tier, $price, $price, $deposit,
             (int)$item['commission_bp'], $commission, $price - $commission, $name, $phone, $addr]);
        $orderId = (int)$conn->insert_id;
        if ($deposit > 0) c2c_ledger($sellerId, $orderId, 'freeze', -$deposit, '订单冻结保证金 '.$orderNo);
        notify($sellerId, 'order', '你的闲置被拍下了', $item['title'].' 已被买家拍下，请尽快发货。订单号 '.$orderNo, 'c2c_trade.php');
        return ['id'=>$orderId, 'order_no'=>$orderNo, 'deposit'=>$deposit, 'commission'=>$commission];
    } finally {
        c2c_release($lockKey);
    }
}

/**
 * 卖家改价（仅待付款、每单一次）：金额、保证金、佣金、到手全部按新价重算，保证金差额当场补/退
 * 协商好价格却没法改单，是 C2C 最致命的体验缺口（2026-12-22 补）
 */
function c2c_order_reprice($orderId, $sellerId, $newCents) {
    $order = c2c_order($orderId);
    if (!$order || (int)$order['seller_id'] !== (int)$sellerId) throw new DomainException('订单不存在');
    if ($order['status'] !== 'pending_pay') throw new DomainException('买家已付款，不能改价；请让买家取消后重新下单');
    if ((int)$order['reprice_count'] >= 1) throw new DomainException('每单只能改价一次，避免来回拉扯');
    $newCents = (int)$newCents;
    if ($newCents < 100) throw new DomainException('改后价格不能低于 1 元');
    if ($newCents > 99999999) throw new DomainException('改后价格过高');
    $tier = (string)($order['item_tier'] ?: 'daily');
    $rule = c2c_rule($tier);
    $newDeposit = c2c_deposit_for($newCents, $tier);
    $newCommission = c2c_bp($newCents, (int)$rule['commission_bp']);
    $oldDeposit = (int)$order['deposit_cents'];
    $delta = $newDeposit - $oldDeposit;
    $lockKey = 'c2c_dep_'.(int)$sellerId;
    if (!c2c_lock($lockKey)) throw new DomainException('系统繁忙，请稍后重试');
    try {
        // 重读状态，防止改价与付款并发
        $order = c2c_order($orderId);
        if ($order['status'] !== 'pending_pay' || (int)$order['reprice_count'] >= 1) throw new DomainException('订单状态已变化，改价失败');
        if ($delta > 0 && c2c_balance((int)$sellerId) < $delta) throw new DomainException('保证金余额不足，无法上调价格（还需补冻结 '.money($delta).'）');
        // 注意赋值顺序：MySQL 按从左到右求值，原价必须先取，否则会被新价覆盖
        $stmt = query('UPDATE c2c_orders SET original_total_cents=IF(original_total_cents=0,total_cents,original_total_cents), total_cents=?, item_price_cents=?, deposit_cents=?, commission_cents=?, seller_income_cents=?, reprice_count=reprice_count+1 WHERE id=? AND status=? AND reprice_count=0',
            [$newCents, $newCents, $newDeposit, $newCommission, $newCents - $newCommission, (int)$orderId, 'pending_pay']);
        if ($stmt->affected_rows !== 1) throw new DomainException('订单状态已变化，改价失败');
        if ($delta > 0) c2c_ledger((int)$sellerId, (int)$orderId, 'freeze', -$delta, '改价补冻结保证金 '.$order['order_no']);
        if ($delta < 0) c2c_ledger((int)$sellerId, (int)$orderId, 'unfreeze', -$delta, '改价退回多余保证金 '.$order['order_no']);
        notify((int)$order['buyer_id'], 'order', '卖家已改价，请确认', $order['item_title'].'：'.money((int)$order['total_cents']).' → '.money($newCents).'，确认后按新价付款。', 'c2c_trade.php');
        return ['total'=>$newCents, 'deposit'=>$newDeposit, 'commission'=>$newCommission];
    } finally {
        c2c_release($lockKey);
    }
}

/** 付款进入担保（沙箱模拟：真实接入时由支付机构回调触发） */
function c2c_order_pay($orderId, $buyerId) {
    $stmt = query("UPDATE c2c_orders SET status='paid_escrow', paid_at=NOW() WHERE id=? AND buyer_id=? AND status='pending_pay'",
        [(int)$orderId, (int)$buyerId]);
    if ($stmt->affected_rows !== 1) throw new DomainException('订单状态已变化，无法付款');
    $o = c2c_order($orderId);
    notify((int)$o['seller_id'], 'order', '买家已付款，钱在平台担保中', '请尽快发货，订单号 '.$o['order_no'], 'c2c_trade.php');
}

/**
 * 卖家发货：快递 / 同城跑腿 需填公司+单号；面交由系统生成 6 位确认码，买家当面输码才结算
 * 平台不代发货（那是自营/寄卖，要仓配和资金），只做"交付确认"的记账方
 */
function c2c_order_ship($orderId, $sellerId, $mode, $company = '', $expressNo = '') {
    $mode = (string)$mode;
    if (!in_array($mode, ['express','local','meet'], true)) throw new DomainException('请选择发货方式');
    $company = trim((string)$company);
    $expressNo = trim((string)$expressNo);
    if ($mode !== 'meet' && ($company === '' || $expressNo === '')) throw new DomainException('请填写快递/跑腿公司和单号；当面交易请选「面交」');
    $order = c2c_order($orderId);
    if (!$order || (int)$order['seller_id'] !== (int)$sellerId) throw new DomainException('订单不存在');
    if ($order['status'] !== 'paid_escrow') throw new DomainException('当前状态不可发货（需买家已付款）');
    $code = $mode === 'meet' ? (string)random_int(100000, 999999) : '';
    $stmt = query("UPDATE c2c_orders SET status='shipped', shipped_at=NOW(), auto_confirm_at=DATE_ADD(NOW(), INTERVAL 7 DAY), delivery_mode=?, express_company=?, express_no=?, pickup_code=? WHERE id=? AND seller_id=? AND status='paid_escrow'",
        [$mode, mb_substr($company,0,50), mb_substr($expressNo,0,100), $code, (int)$orderId, (int)$sellerId]);
    if ($stmt->affected_rows !== 1) throw new DomainException('当前状态不可发货（需买家已付款）');
    if ($mode === 'meet') {
        notify((int)$order['buyer_id'], 'order', '卖家选择当面交易', '确认码 '.$code.'，见面验货无误后把确认码填进订单完成收货。', 'c2c_trade.php');
    } else {
        notify((int)$order['buyer_id'], 'order', '卖家已发货', $company.' '.$expressNo.'；7 天内未确认将自动确认收货。', 'c2c_trade.php');
    }
    return $code;
}

/** 结算：确认收货 / 自动确认 / 裁决支持卖家 共用（只允许从 shipped 进入） */
function c2c_settle($orderId) {
    global $conn;
    $order = c2c_order($orderId);
    if (!$order) throw new DomainException('订单不存在');
    // 佣金按最终交付方式定档：面交平台几乎无履约成本，费率下调（与卖家到手同步重算）
    $mode = (string)($order['delivery_mode'] ?: 'express');
    $calc = c2c_commission_for((int)$order['total_cents'], (string)($order['item_tier'] ?: 'daily'), $mode);
    $stmt = query("UPDATE c2c_orders SET status='completed', completed_at=NOW(), commission_bp=?, commission_cents=?, seller_income_cents=total_cents-? WHERE id=? AND status='shipped'",
        [$calc['bp'], $calc['cents'], $calc['cents'], (int)$orderId]);
    if ($stmt->affected_rows !== 1) throw new DomainException('订单当前状态不可确认收货');
    c2c_ledger((int)$order['seller_id'], (int)$orderId, 'unfreeze', (int)$order['deposit_cents'], '交易完成释放保证金 '.$order['order_no']);
    query("UPDATE c2c_items SET status='sold' WHERE id=?", [(int)$order['item_id']]);
    notify((int)$order['buyer_id'], 'order', '交易完成', '订单 '.$order['order_no'].' 已确认收货，感谢使用担保交易。', 'c2c_trade.php');
    notify((int)$order['seller_id'], 'order', '货款已结算', '平台佣金 '.money($calc['cents']).'，实收 '.money((int)$order['total_cents'] - $calc['cents']).'。', 'c2c_trade.php');
    return c2c_order($orderId);
}

/** 买家确认收货：面交必须输对卖家给买家的确认码，防止"货没到手先点确认" */
function c2c_order_confirm($orderId, $buyerId, $code = '') {
    $order = c2c_order($orderId);
    if (!$order || (int)$order['buyer_id'] !== (int)$buyerId) throw new DomainException('订单不存在');
    if (($order['delivery_mode'] ?? 'express') === 'meet' && $order['status'] === 'shipped'
        && trim((string)$code) !== (string)$order['pickup_code']) {
        throw new DomainException('面交确认码不正确，请向卖家当面核对');
    }
    return c2c_settle($orderId);
}

/** 未付款取消：释放保证金、商品回到在售 */
function c2c_order_cancel($orderId, $buyerId) {
    $order = c2c_order($orderId);
    if (!$order || (int)$order['buyer_id'] !== (int)$buyerId) throw new DomainException('订单不存在');
    $stmt = query("UPDATE c2c_orders SET status='cancelled' WHERE id=? AND status='pending_pay'", [(int)$orderId]);
    if ($stmt->affected_rows !== 1) throw new DomainException('已付款订单不能直接取消，请发起争议');
    c2c_ledger((int)$order['seller_id'], (int)$orderId, 'unfreeze', (int)$order['deposit_cents'], '买家取消，释放保证金 '.$order['order_no']);
    query("UPDATE c2c_items SET status='on_sale' WHERE id=? AND status='locked'", [(int)$order['item_id']]);
}

/** 买家发起争议（举证图最多 3 张，卖家 48h 申辩期） */
function c2c_dispute_open($orderId, $buyerId, $reason, $claim, array $evidence = []) {
    global $conn;
    $reasons = ['not_received'=>'没收到货', 'not_as_described'=>'与描述不符', 'damaged'=>'运输损坏', 'other'=>'其他'];
    if (!isset($reasons[$reason])) $reason = 'other';
    $claim = trim((string)$claim);
    if (mb_strlen($claim) < 10) throw new DomainException('请把问题描述清楚（至少 10 个字）');
    $order = c2c_order($orderId);
    if (!$order || (int)$order['buyer_id'] !== (int)$buyerId) throw new DomainException('订单不存在');
    if (!in_array($order['status'], ['paid_escrow','shipped'], true)) throw new DomainException('当前状态不可发起争议');
    $stmt = query("UPDATE c2c_orders SET status='disputed' WHERE id=? AND status IN ('paid_escrow','shipped')", [(int)$orderId]);
    if ($stmt->affected_rows !== 1) throw new DomainException('订单状态已变化，请刷新后重试');
    $evidence = array_slice(array_values(array_filter($evidence)), 0, 3);
    query('INSERT INTO c2c_disputes(order_id,buyer_id,seller_id,reason,buyer_claim,buyer_evidence,seller_deadline_at) VALUES(?,?,?,?,?,?,DATE_ADD(NOW(), INTERVAL 48 HOUR))',
        [(int)$orderId, (int)$buyerId, (int)$order['seller_id'], $reason, mb_substr($claim,0,1000), json_encode($evidence, JSON_UNESCAPED_UNICODE)]);
    $disputeId = (int)$conn->insert_id;
    notify((int)$order['seller_id'], 'order', '买家发起争议，请 48 小时内申辩', $claim, 'c2c_dispute.php?id='.$disputeId);
    return $disputeId;
}

/** 卖家申辩（截止后仍可提交，后台可见提交时间） */
function c2c_dispute_reply($disputeId, $sellerId, $reply, array $evidence = []) {
    $reply = trim((string)$reply);
    if (mb_strlen($reply) < 5) throw new DomainException('请填写申辩说明（至少 5 个字）');
    $d = one('SELECT * FROM c2c_disputes WHERE id=?', [(int)$disputeId]);
    if (!$d || (int)$d['seller_id'] !== (int)$sellerId) throw new DomainException('争议单不存在');
    if (!in_array($d['status'], ['open','seller_replied'], true)) throw new DomainException('该争议已裁决，不能再申辩');
    $evidence = array_slice(array_values(array_filter($evidence)), 0, 3);
    query("UPDATE c2c_disputes SET status='seller_replied', seller_reply=?, seller_evidence=?, replied_at=NOW() WHERE id=? AND status IN ('open','seller_replied')",
        [mb_substr($reply,0,1000), json_encode($evidence, JSON_UNESCAPED_UNICODE), (int)$disputeId]);
}

/**
 * 平台裁决：buyer=全额退款买家并罚没保证金 / seller=放款给卖家 / split=从保证金部分赔买家
 * 资金口径：保证金在 freeze 时已从卖家余额扣减，因此罚没只记 0 额审计行，不重复扣款
 */
function c2c_dispute_resolve($disputeId, $adminId, $verdict, $note, $splitCents = 0) {
    if (!in_array($verdict, ['buyer','seller','split'], true)) throw new DomainException('裁决类型不合法');
    $note = trim((string)$note);
    if ($note === '') throw new DomainException('请填写裁决理由');
    $d = one('SELECT * FROM c2c_disputes WHERE id=?', [(int)$disputeId]);
    if (!$d) throw new DomainException('争议单不存在');
    if (!in_array($d['status'], ['open','seller_replied'], true)) throw new DomainException('该争议已裁决');
    $order = c2c_order((int)$d['order_id']);
    if (!$order || $order['status'] !== 'disputed') throw new DomainException('订单不在争议中，无法裁决');
    $deposit = (int)$order['deposit_cents'];
    $total = (int)$order['total_cents'];
    $splitCents = (int)$splitCents;
    if ($verdict === 'split' && ($splitCents <= 0 || $splitCents > $deposit)) throw new DomainException('部分赔付金额必须在 0 与冻结保证金之间');
    $newStatus = $verdict === 'buyer' ? 'refunded' : 'completed';
    $stmt = query("UPDATE c2c_orders SET status=?, completed_at=NOW() WHERE id=? AND status='disputed'", [$newStatus, (int)$order['id']]);
    if ($stmt->affected_rows !== 1) throw new DomainException('订单状态已变化，裁决未生效');
    if ($verdict === 'seller') {
        c2c_ledger((int)$order['seller_id'], (int)$order['id'], 'unfreeze', $deposit, '裁决支持卖家，释放保证金');
        query("UPDATE c2c_items SET status='sold' WHERE id=?", [(int)$order['item_id']]);
    } elseif ($verdict === 'buyer') {
        c2c_ledger((int)$order['seller_id'], (int)$order['id'], 'forfeit', 0, '裁决支持买家，冻结保证金 '.money($deposit).' 已赔付');
        c2c_ledger((int)$order['buyer_id'], (int)$order['id'], 'refund_in', $total, '争议退款 '.$order['order_no']);
        query("UPDATE c2c_items SET status='off_shelf' WHERE id=?", [(int)$order['item_id']]);
    } else {
        c2c_ledger((int)$order['seller_id'], (int)$order['id'], 'forfeit', 0, '部分赔付 '.money($splitCents).'，其余保证金释放');
        c2c_ledger((int)$order['seller_id'], (int)$order['id'], 'unfreeze', $deposit - $splitCents, '争议部分赔付后释放剩余保证金');
        c2c_ledger((int)$order['buyer_id'], (int)$order['id'], 'refund_in', $splitCents, '争议部分赔付 '.$order['order_no']);
        query("UPDATE c2c_items SET status='sold' WHERE id=?", [(int)$order['item_id']]);
    }
    $resolvedStatus = $verdict === 'buyer' ? 'resolved_buyer' : ($verdict === 'seller' ? 'resolved_seller' : 'resolved_split');
    query('UPDATE c2c_disputes SET status=?, verdict=?, refund_cents=?, forfeit_cents=?, resolution_note=?, handled_by=?, resolved_at=NOW() WHERE id=?',
        [$resolvedStatus, $verdict, $verdict === 'buyer' ? $total : ($verdict === 'split' ? $splitCents : 0),
         $verdict === 'buyer' ? $deposit : ($verdict === 'split' ? $splitCents : 0),
         mb_substr($note,0,500), (int)$adminId, (int)$disputeId]);
    notify((int)$order['buyer_id'], 'order', '争议已裁决', $note, 'c2c_dispute.php?id='.(int)$disputeId);
    notify((int)$order['seller_id'], 'order', '争议已裁决', $note, 'c2c_dispute.php?id='.(int)$disputeId);
    return ['verdict'=>$verdict, 'refund'=>$verdict === 'buyer' ? $total : $splitCents, 'forfeit'=>$verdict === 'buyer' ? $deposit : $splitCents];
}

/** 发货满 7 天自动确认收货（cron 调用） */
function c2c_auto_confirm() {
    $due = rows("SELECT id FROM c2c_orders WHERE status='shipped' AND auto_confirm_at IS NOT NULL AND auto_confirm_at<=NOW()");
    $n = 0;
    foreach ($due as $o) {
        try { c2c_settle((int)$o['id']); $n++; } catch (Throwable $e) { log_warn('c2c_auto_confirm', ['order'=>$o['id'], 'err'=>$e->getMessage()]); }
    }
    return $n;
}

/** 收集争议/商品图（最多 3 张），非法文件直接跳过 */
function c2c_collect_images($field) {
    $out = [];
    if (!isset($_FILES[$field])) return $out;
    $files = $_FILES[$field];
    $count = is_array($files['name']) ? count($files['name']) : 0;
    for ($i = 0; $i < $count && count($out) < 3; $i++) {
        if (($files['error'][$i] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) continue;
        try {
            $out[] = save_image_upload(['error'=>$files['error'][$i], 'size'=>$files['size'][$i], 'tmp_name'=>$files['tmp_name'][$i]], 'c2c');
        } catch (DomainException $e) { /* 跳过不合法图片 */ }
    }
    return $out;
}

/** 订单状态中文与配色 */
function c2c_status_text($status) {
    $map = ['pending_pay'=>'待付款','paid_escrow'=>'担保中·待发货','shipped'=>'已发货·待收货','completed'=>'交易完成','cancelled'=>'已取消','disputed'=>'争议处理中','refunded'=>'已退款'];
    return $map[$status] ?? $status;
}
function c2c_dispute_status_text($status) {
    $map = ['open'=>'待卖家申辩','seller_replied'=>'待平台裁决','resolved_buyer'=>'已判买家胜','resolved_seller'=>'已判卖家胜','resolved_split'=>'部分赔付','closed'=>'已关闭'];
    return $map[$status] ?? $status;
}
