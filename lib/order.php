<?php
// 订单与结算（自 lib/shop.php 拆出，逻辑逐字未改）


function can_manage_order($order, $userId) {

    return ($_SESSION['role'] ?? '') === 'merchant' && !empty($order['shop_id']) &&
        one('SELECT id FROM shops WHERE id=? AND user_id=? AND status=1', [(int)$order['shop_id'], $userId]);
}

// 支付成功 → 通知店主发货（普通支付与预售尾款共用；定金阶段订单仍为 pending，不触发）
function notify_shop_order_paid(array $order) {
    notify_shop_owner((int)($order['shop_id'] ?? 0), 'order', '新订单待发货',
        '买家已付款 '.money((int)round(((float)$order['total_amount']) * 100)).' 元，订单 '.$order['order_no'].'，请尽快发货。',
        'admin_orders.php?order_id='.(int)($order['id'] ?? 0));
}

// 调用支付渠道退款：返回 [是否成功, 失败原因]。渠道异常（未配密钥/网络/签名）一律当失败处理，
// 由调用方落 refund_failed 状态，绝不让单子卡在"处理中"。
function channel_refund_attempt($orderNo, $amountCents, $outRequestNo) {
    require_once __DIR__.'/alipay.php';
    try {
        return alipay_trade_refund_detail($orderNo, (int)$amountCents, (string)$outRequestNo);
    } catch (Throwable $e) {
        return [false, $e->getMessage()];
    }
}


// 订单当前阶段应付金额（分）：普通单沿用 小计−券−积分−会员折扣 口径；预售定金阶段取商品定金×数量，尾款阶段取 total−已付
function order_payable_cents(array $order) {
    $total = (int)cents((string)$order['total_amount']);
    $paid = (int)round(((float)($order['paid_cents'] ?? 0)) * 100);
    if (($order['pay_stage'] ?? 'full') === 'deposit') {
        if ($paid > 0) return max(0, $total - $paid);
        // 定金阶段：金额取商品定金 × 数量（订单不留存定金快照，以商品列当前值为准）
        $row = one('SELECT p.deposit_cents, i.quantity FROM order_items i JOIN products p ON p.id=i.product_id WHERE i.order_id=? LIMIT 1', [(int)$order['id']]);
        return $row ? (int)$row['deposit_cents'] * (int)$row['quantity'] : 0;
    }
    return max(0, $total - (int)cents((string)$order['discount_amount']) - (int)$order['points_discount_cents'] - (int)$order['member_discount_cents']);
}


// 同步查单与异步通知共用：金额类型/格式必须合法，且与当前订单阶段应付完全一致
function order_payment_amount_matches(array $order, $amount) {
    if (!is_string($amount) && !is_int($amount) && !is_float($amount)) return false;
    try { return (int)cents($amount) === order_payable_cents($order); }
    catch (DomainException $e) { return false; }
}


// 本单积分是否已真实扣减：支付重试据此幂等，取消/超时也只返还实际扣减的积分
function order_payment_points_reserved(array $order) {
    return one("SELECT id FROM points_log WHERE user_id=? AND type='pay' AND ref_id=? AND change_points<0 LIMIT 1", [(int)$order['user_id'], (int)$order['id']]) !== null;
}


// 发起支付时确定积分与金额：余额够则先锁定扣减；不足则先转为全价，避免网关低价、入库高价
function order_prepare_payment(array $order) {
    global $conn;
    $started = !points_in_transaction();
    if ($started) $conn->begin_transaction();
    try {
        $locked = one('SELECT * FROM orders WHERE id=? FOR UPDATE', [(int)$order['id']]);
        if (!$locked || $locked['status'] !== 'pending') throw new DomainException('当前订单状态不可支付');
        if ((int)$locked['points_paid'] > 0 && !order_payment_points_reserved($locked)) {
            $payer = one('SELECT points FROM users WHERE id=? FOR UPDATE', [(int)$locked['user_id']]);
            if ($payer && (int)$payer['points'] >= (int)$locked['points_paid']) {
                if (!grant_points((int)$locked['user_id'], 'pay', -(int)$locked['points_paid'], (int)$locked['id'], '订单支付积分抵扣')) {
                    throw new DomainException('积分余额发生变化，请重新发起支付');
                }
            } else {
                query('UPDATE orders SET points_paid=0,points_discount_cents=0 WHERE id=?', [(int)$locked['id']]);
                $locked['points_paid'] = 0;
                $locked['points_discount_cents'] = 0;
            }
        }
        if ($started) $conn->commit();
        return $locked;
    } catch (Throwable $e) {
        if ($started) $conn->rollback();
        throw $e;
    }
}


function order_release_payment_points(array $order) {
    if ((int)$order['points_paid'] <= 0 || !order_payment_points_reserved($order)) return;
    grant_points((int)$order['user_id'], 'pay', (int)$order['points_paid'], (int)$order['id'], '取消或退款返还积分抵扣');
}


function checkout_lines($userId, $productId = 0, $qty = 1, $lock = false, $skuId = 0) {
    $suffix = $lock ? ' FOR UPDATE' : '';
    $lines = [];
    if ($productId) {
        $product = one('SELECT p.* FROM products p WHERE p.id=?'.$suffix, [(int)$productId]);
        if (!$product) throw new DomainException('没有可结算的商品');
        $skus = product_active_skus($productId, $lock);
        if ($skus) {
            $found = null;
            foreach ($skus as $sku) if ((int)$sku['id'] === (int)$skuId) $found = $sku;
            if (!$found) throw new DomainException('请选择有效的商品规格');
            // SKU 行的价格与库存以 product_skus 为准（锁粒度为该 sku 行）
            $product['price'] = money((int)$found['price_cents']);
            $product['stock'] = (int)$found['stock'];
            $lines[] = array_merge($product, ['quantity' => $qty, 'sku_id' => (int)$found['id'], 'sku_name' => $found['sku_name'], 'sku_image' => $found['image_url'] ?? null]);
        } else {
            if ($skuId) throw new DomainException('商品规格已失效，请重新选择');
            $flash = flash_price_cents($product);
            if ($flash !== null) $product['price'] = money($flash);
            $lines[] = array_merge($product, ['quantity' => $qty, 'sku_id' => 0, 'sku_name' => null, 'sku_image' => null]);
        }
    } else {
        $cartRows = rows('SELECT product_id, sku_id, SUM(quantity) AS quantity FROM cart WHERE user_id=? GROUP BY product_id, sku_id ORDER BY product_id, sku_id', [$userId]);
        if (!$cartRows) throw new DomainException('没有可结算的商品');
        // Lock each product in stable order; the user row serializes cart changes.
        $products = [];
        foreach (array_unique(array_map('intval', array_column($cartRows, 'product_id'))) as $pid) {
            $product = one('SELECT p.* FROM products p WHERE p.id=?'.$suffix, [$pid]);
            if (!$product) throw new DomainException('购物车商品已删除，请移除后重新结算');
            $products[$pid] = $product;
        }
        foreach ($cartRows as $row) {
            $pid = (int)$row['product_id'];
            $line = array_merge($products[$pid], ['quantity' => $row['quantity'], 'sku_id' => 0, 'sku_name' => null, 'sku_image' => null]);
            $skus = product_active_skus($pid, $lock);
            if ($skus) {
                $found = null;
                foreach ($skus as $sku) if ((int)$sku['id'] === (int)$row['sku_id']) $found = $sku;
                if (!$found) throw new DomainException($line['title'].' 的规格已失效，请返回购物车处理');
                $line['price'] = money((int)$found['price_cents']);
                $line['stock'] = (int)$found['stock'];
                $line['sku_id'] = (int)$found['id'];
                $line['sku_name'] = $found['sku_name'];
                $line['sku_image'] = $found['image_url'] ?? null;
            } elseif ((int)$row['sku_id'] !== 0) {
                throw new DomainException($line['title'].' 的规格已失效，请返回购物车处理');
            }
            if (!$skus) {
                $flash = flash_price_cents($line);
                if ($flash !== null) $line['price'] = money($flash);
            }
            $lines[] = $line;
        }
    }
    foreach ($lines as &$line) {
        $line['quantity'] = quantity($line['quantity']);
        if (empty($line['id']) || (int)$line['status'] !== 1 || $line['audit_status'] !== 'approved') throw new DomainException('商品已下架或未通过审核，请返回购物车处理');
        if ($line['shop_id'] && !one('SELECT id FROM shops WHERE id=? AND status=1', [(int)$line['shop_id']])) throw new DomainException('店铺暂不可购买');
        if ($line['quantity'] > (int)$line['stock']) throw new DomainException($line['title'].' 库存不足');
        $line['subtotal_cents'] = cents($line['price']) * $line['quantity'];
        if ($line['subtotal_cents'] <= 0 || $line['subtotal_cents'] > 9999999999) throw new DomainException('商品金额超出允许范围');
    }
    unset($line);
    return $lines;
}


// ===== 村级自提点（2026-10-25，毕设"信息平台+按村集单"定位配套）=====
// 地址类型归一：pickup=村级自提点（名称必填 2~60 字）；home=快递到家（名称强制清空）；非法值一律按 home 处理
function address_normalize_type($addrType, $pickupPoint) {
    $addrType = ($addrType === 'pickup') ? 'pickup' : 'home';
    $pickupPoint = trim((string)$pickupPoint);
    if ($addrType === 'pickup') {
        $len = mb_strlen($pickupPoint);
        if ($len < 2 || $len > 60) throw new DomainException('自提点名称须为 2 至 60 字');
    } else {
        $pickupPoint = '';
    }
    return [$addrType, $pickupPoint];
}


// 快照口径：自提点地址进订单时在收货地址文本前加【自提点】标记，随文本入单，orders 表零改动
function address_ship_text(array $address) {
    return (($address['addr_type'] ?? 'home') === 'pickup' ? '【自提点】' : '') . $address['receiver_address'];
}



function create_orders($userId, $productId, $qty, $addressId, $token, $userCouponId = 0, $skuId = 0, $usePoints = 0, $groupBuyId = 0, $presale = 0) {
    global $conn;
    $conn->begin_transaction();
    try {
        // 预售定金下单：仅详情页立即购买（productId>0），禁券/积分/拼团/购物车路径，服务端强制校验
        if ($presale) {
            if ($userCouponId || $usePoints) throw new DomainException('预售订单不支持优惠券与积分抵扣');
            if ($groupBuyId) throw new DomainException('预售商品不支持拼团');
            if (!$productId) throw new DomainException('预售商品仅支持详情页立即购买');
        }
        // 拼团下单：先锁活动行（与支付判团同一把锁，串行化匹配）；拼团价覆盖一切展示价，单次限购 1 件
        $groupBuy = null; $groupTargetId = 0;
        if ($groupBuyId) {
            if ($userCouponId || $usePoints) throw new DomainException('拼团订单暂不支持优惠券与积分抵扣');
            if ((int)$qty !== 1) throw new DomainException('拼团单次限购 1 件');
            if ($skuId || product_active_skus($productId)) throw new DomainException('多规格商品暂不支持拼团');
            $groupBuy = one("SELECT * FROM group_buys WHERE id=? AND status='active' FOR UPDATE", [(int)$groupBuyId]);
            if (!$groupBuy || (int)$groupBuy['product_id'] !== (int)$productId) throw new DomainException('拼团活动已结束或商品不符');
            if (group_buy_user_slot_exists($userId, (int)$groupBuy['id'], (int)$groupBuy['duration_hours'])) throw new DomainException('您已有进行中的拼团，请等待其成团或结束后再参团');
            $groupTargetId = group_buy_pick_group($groupBuy);
            if (!$groupTargetId && (int)$groupBuy['max_groups'] > 0 && group_buy_opened_groups((int)$groupBuy['id']) >= (int)$groupBuy['max_groups']) throw new DomainException('该拼团活动已达开团上限');
        }
        $buyer = one('SELECT id, points FROM users WHERE id=? FOR UPDATE', [$userId]);
        $prior = rows('SELECT id FROM orders WHERE user_id=? AND checkout_token=? ORDER BY id', [$userId, $token]);
        if ($prior) { $conn->commit(); return array_column($prior, 'id'); }
        $address = one('SELECT * FROM user_addresses WHERE id=? AND user_id=?', [$addressId, $userId]);
        if (!$address) throw new DomainException('请选择自己的有效收货地址');
        if (!$address['receiver_name'] || !$address['receiver_phone'] || !$address['receiver_address']) throw new DomainException('请先补全收货地址');
        $lines = checkout_lines($userId, $productId, $qty, true, $skuId);
        // 预售权威校验（锁内）：必须是预售商品且走预售通道；非预售通道遇到预售商品一律拒绝（购物车结算兜底）
        if ($presale) {
            $line0 = $lines[0];
            if ((int)($line0['presale'] ?? 0) !== 1) throw new DomainException('该商品不是预售商品，请按普通流程下单');
            if (product_active_skus((int)$line0['id'])) throw new DomainException('多规格商品暂不支持预售');
            if (empty($line0['presale_end_at']) || strtotime($line0['presale_end_at']) <= time()) throw new DomainException('预售已截止，无法支付定金下单');
            $depCents = (int)($line0['deposit_cents'] ?? 0);
            if ($depCents <= 0 || $depCents >= cents($line0['price'])) throw new DomainException('预售定金配置无效');
        } elseif (!$productId) {
            foreach ($lines as $line) {
                if ((int)($line['presale'] ?? 0) === 1) throw new DomainException('预售商品请从详情页立即购买支付定金');
            }
        } elseif ((int)($lines[0]['presale'] ?? 0) === 1) {
            throw new DomainException('预售商品请从详情页立即购买支付定金');
        }
        if ($groupBuy) {
            // 团购价覆盖：单商品单件，subtotal 直接取团购价（整数分）
            $lines[0]['price'] = money((int)$groupBuy['price_cents']);
            $lines[0]['subtotal_cents'] = (int)$groupBuy['price_cents'];
        }
        // 限购校验：按 product_id 汇总本次数量与历史有效订单（不含已取消）数量
        $limitTotals = [];
        foreach ($lines as $line) {
            $pid = (int)$line['id'];
            if (!isset($limitTotals[$pid])) $limitTotals[$pid] = ['limit' => (int)($line['limit_per_user'] ?? 0), 'qty' => 0];
            $limitTotals[$pid]['qty'] += (int)$line['quantity'];
        }
        foreach ($limitTotals as $pid => $info) {
            if ($info['limit'] <= 0) continue;
            $bought = (int)one("SELECT COALESCE(SUM(i.quantity),0) AS n FROM order_items i JOIN orders o ON o.id=i.order_id WHERE o.user_id=? AND i.product_id=? AND o.status<>'cancelled'", [$userId, $pid])['n'];
            if ($bought + $info['qty'] > $info['limit']) throw new DomainException('该商品限购 '.$info['limit'].' 件');
        }
        $groups = [];
        foreach ($lines as $line) $groups[(int)$line['shop_id']][] = $line;
        $ids = [];
        require_once __DIR__ . '/coupon.php';
        // 优惠券在写入订单前核销：校验最低消费并锁定持券记录
        $grandTotal = 0;
        $orderTotals = [];
        $shares = [];
        foreach ($groups as $items) $grandTotal += array_sum(array_column($items, 'subtotal_cents'));
        // 会员等级折扣：叠加顺序写死为 会员折扣 → 优惠券 → 积分抵现（折扣基数逐级缩小，不改行单价）；
        // 券门槛与积分上限均以折后金额为基数；100%（普通会员）时金额与既有行为完全一致
        $discountPercent = level_discount_percent($userId);
        $memberShares = [];
        if ($discountPercent < 100 && !$presale) {
            foreach ($groups as $shopId => $items) {
                $memberShares[$shopId] = (int)round(array_sum(array_column($items, 'subtotal_cents')) * (100 - $discountPercent) / 100);
            }
        }
        $grandMemberDiscount = array_sum($memberShares);
        if ($userCouponId) {
            $discountTotal = coupon_consume_locked($userId, $userCouponId, $grandTotal - $grandMemberDiscount, array_map(function ($l) { return (int)$l['id']; }, $lines));
            foreach ($groups as $shopId => $items) $orderTotals[$shopId] = array_sum(array_column($items, 'subtotal_cents'));
            $shares = coupon_split_discount($discountTotal, $orderTotals);
        }
        // 积分抵现：1 积分 = 1 分，单笔订单最多抵应付金额的 10%（向下取整到分）；可用积分按下单顺序逐单分配
        $availablePoints = $usePoints ? max(0, (int)($buyer['points'] ?? 0)) : 0;
        foreach ($groups as $shopId => $items) {
            $total = array_sum(array_column($items, 'subtotal_cents'));
            if ($total > 9999999999) throw new DomainException('订单金额超出允许范围');
            $pointsPaid = 0; $pointsDiscount = 0;
            $memberDiscount = (int)($memberShares[$shopId] ?? 0);
            // 实付 = 小计 − 会员折扣 − 券分摊 − 积分抵现，负数截断为 0
            $payableCents = max(0, $total - $memberDiscount - (int)($shares[$shopId] ?? 0));
            if ($availablePoints > 0 && $payableCents > 0) {
                $pointsDiscount = min(intdiv($payableCents, 10), $availablePoints);
                if ($pointsDiscount > 0) { $pointsPaid = $pointsDiscount; $availablePoints -= $pointsDiscount; }
            }
            $number = 'HM'.date('YmdHis').bin2hex(random_bytes(6));
            query("INSERT INTO orders(order_no,user_id,total_amount,status,pay_stage,receiver_name,receiver_phone,receiver_address,shop_id,checkout_token,stock_reserved,points_paid,points_discount_cents,member_discount_cents,pickup_point_id) VALUES(?,?,?,'pending',?,?,?,?,?,?,1,?,?,?,?)",
                [$number,$userId,money($total),$presale ? 'deposit' : 'full',$address['receiver_name'],$address['receiver_phone'],address_ship_text($address),$shopId ?: null,$token,$pointsPaid,$pointsDiscount,$memberDiscount,$address['pickup_point_id'] ?: null]);
            $orderId = (int)$conn->insert_id;
            if (isset($shares[$shopId])) query('UPDATE orders SET discount_amount=?, coupon_user_id=? WHERE id=?', [money($shares[$shopId]), (int)$userCouponId, $orderId]);
            $ids[] = $orderId;
            if ($groupBuy) {
                // 虚拟总团池落位：加入既有团（group_id=目标团）或开新团（团长行 group_id 回填为自身 id）
                query('INSERT INTO group_members(group_id,user_id,order_id,role) VALUES(?,?,?,?)',
                    [$groupTargetId, $userId, $orderId, $groupTargetId ? 'member' : 'leader']);
                $memberId = (int)$conn->insert_id;
                if (!$groupTargetId) { $groupTargetId = $memberId; query('UPDATE group_members SET group_id=? WHERE id=?', [$memberId, $memberId]); }
                query('UPDATE orders SET group_buy_id=?, group_member_id=? WHERE id=?', [(int)$groupBuy['id'], $memberId, $orderId]);
            }
            foreach ($items as $item) {
                // SKU 模式扣减 product_skus 行（行锁），默认规格仍扣 products 行
                if ((int)$item['sku_id'] > 0) {
                    $stockUpdate = query('UPDATE product_skus SET stock=stock-? WHERE id=? AND stock>=?', [$item['quantity'],(int)$item['sku_id'],$item['quantity']]);
                } else {
                    $stockUpdate = query('UPDATE products SET stock=stock-? WHERE id=? AND stock>=?', [$item['quantity'],(int)$item['id'],$item['quantity']]);
                }
                if ($stockUpdate->affected_rows !== 1) throw new DomainException('库存发生变化，请重新下单');
                query('INSERT INTO order_items(order_id,product_id,price,quantity,product_title,product_image,sku_id,sku_name,sku_image) VALUES(?,?,?,?,?,?,?,?,?)',
                    [$orderId,(int)$item['id'],$item['price'],$item['quantity'],$item['title'],$item['image_url'] ?? '',(int)$item['sku_id'] ?: null,$item['sku_name'],$item['sku_image'] ?: null]);
                if (!$productId) query('DELETE FROM cart WHERE user_id=? AND product_id=? AND sku_id=?', [$userId,(int)$item['id'],(int)$item['sku_id']]);
            }
        }
        $orderNos = [];
        foreach ($ids as $id) {
            $orderNos[] = one('SELECT order_no FROM orders WHERE id=?', [$id])['order_no'];
        }
        $conn->commit();
        log_info('order_created', ['user_id'=>$userId,'order_nos'=>$orderNos]);
        return $ids;
    } catch (Throwable $e) {
        $conn->rollback();
        log_error('order_create_failed', ['user_id'=>$userId,'err'=>mb_substr($e->getMessage(), 0, 120)]);
        throw $e;
    }
}


function release_stock($order) {
    require_once __DIR__ . '/coupon.php';
    coupon_restore_for_order((int)$order['id']);
    order_release_payment_points($order);
    if (!(int)$order['stock_reserved']) return;
    foreach (rows('SELECT product_id,sku_id,quantity FROM order_items WHERE order_id=? ORDER BY product_id', [(int)$order['id']]) as $item) {
        // 历史订单与默认规格回补 products 行，SKU 订单回补对应 sku 行
        if (!empty($item['sku_id'])) query('UPDATE product_skus SET stock=stock+? WHERE id=?', [(int)$item['quantity'],(int)$item['sku_id']]);
        elseif ($item['product_id']) query('UPDATE products SET stock=stock+? WHERE id=?', [(int)$item['quantity'],(int)$item['product_id']]);
    }
    query('UPDATE orders SET stock_reserved=0 WHERE id=?', [(int)$order['id']]);
}


function expire_orders($uid = null) {
    global $conn;
    // 已付定金待付尾款的预售订单（pay_stage=deposit 且 paid_cents>0）不受 3 小时窗口约束，由预售尾款超时任务单独处理
    $sql = "SELECT id FROM orders WHERE status='pending' AND created_at < NOW() - INTERVAL 3 HOUR AND NOT (pay_stage='deposit' AND paid_cents > 0)";
    $params = [];
    if ($uid !== null) { $sql .= ' AND user_id=?'; $params[] = $uid; }
    foreach (rows($sql, $params) as $candidate) {
        $conn->begin_transaction();
        try {
            $order = one("SELECT * FROM orders WHERE id=? AND status='pending' AND created_at < NOW() - INTERVAL 3 HOUR AND NOT (pay_stage='deposit' AND paid_cents > 0) FOR UPDATE", [(int)$candidate['id']]);
            if ($order) { release_stock($order); query("UPDATE orders SET status='cancelled' WHERE id=?", [(int)$order['id']]); }
            $conn->commit();
        } catch (Throwable $e) { $conn->rollback(); throw $e; }
    }
}


function change_order($id, $actor, $action, $data = []) {
    global $conn;
    $conn->begin_transaction();
    try {
        $order = one('SELECT * FROM orders WHERE id=? FOR UPDATE', [$id]);
        if (!$order) throw new DomainException('订单不存在');
        $owner = (int)$order['user_id'] === $actor;
         $adminPermissions = ['ship'=>'order.ship','refund_approve'=>'order.refund','refund_offline'=>'order.refund','refund_reject'=>'order.refund','after_sale_approve'=>'order.refund','after_sale_reject'=>'order.refund','after_sale_receive'=>'order.refund'];
        $backend = $actor === 0 && defined('ADMIN_ORDER_CONTEXT') && ADMIN_ORDER_CONTEXT && function_exists('is_admin_logged_in') && is_admin_logged_in() && empty($_SESSION['admin']['must_change_password']) && isset($adminPermissions[$action]) && admin_has_permission($adminPermissions[$action]);
        $manager = $backend || can_manage_order($order, $actor);
        if ($action === 'cancel' && $owner && $order['status'] === 'pending') {
            // 已付定金的预售订单不可自行取消（涉及定金退款），超时未付尾款由定时任务关单退定金
            if (($order['pay_stage'] ?? 'full') === 'deposit' && (float)$order['paid_cents'] > 0) {
                throw new DomainException('已支付定金的预售订单不可自行取消，超时未付尾款将自动关单退定金');
            }
            release_stock($order);
            query("UPDATE orders SET status='cancelled' WHERE id=?", [$id]);
        } elseif ($action === 'pay' && $owner && $order['status'] === 'pending') {
            // 支付渠道：默认演示支付；支付宝沙箱经 return/notify 验签+主动查单确认后传入 alipay_sandbox
            $paymentMethod = $data['payment_method'] ?? 'demo';
            if (!in_array($paymentMethod, ['demo', 'alipay_sandbox'], true)) throw new DomainException('未知支付渠道');
            if ($paymentMethod === 'demo' && getenv('SHOP_DEMO_PAYMENT') !== '1') throw new DomainException('支付演示未开启，尚未接入真实支付');
            if (!(int)$order['stock_reserved']) throw new DomainException('旧订单未预留库存，请取消后重新下单');
            $presaleStage = ($order['pay_stage'] ?? 'full') === 'deposit';
            // 未付定金的单复用现有 3 小时关单窗口；预售已付定金（待付尾款）不受 3 小时窗口限制
            if (!$presaleStage && strtotime($order['created_at']) <= time()-10800) throw new DomainException('订单已超时，请返回订单中心');
            if ($presaleStage) {
                $paidCents = (int)round(((float)$order['paid_cents']) * 100);
                $payableCents = order_payable_cents($order);
                if ($payableCents <= 0) throw new DomainException('预售应付金额无效');
                if ($paidCents === 0) {
                    // 定金支付：须在 presale_end_at 截止前；成功后订单保持 pending，展示"待付尾款"
                    $pend = one('SELECT presale_end_at FROM products p JOIN order_items i ON i.product_id=p.id WHERE i.order_id=?', [(int)$id]);
                    if (!$pend || empty($pend['presale_end_at']) || strtotime($pend['presale_end_at']) <= time()) throw new DomainException('预售已截止，无法支付定金');
                    query('UPDATE orders SET paid_cents=?,paid_at=NOW(),payment_method=? WHERE id=?', [money($payableCents), $paymentMethod, (int)$id]);
                } else {
                    // 尾款支付：付 total_amount − paid_cents，成功后 pay_stage='balance'，走正常发货/收货流程
                    query("UPDATE orders SET status='paid',paid_at=NOW(),payment_method=?,paid_cents=?,pay_stage='balance' WHERE id=?", [$paymentMethod, money($paidCents + $payableCents), (int)$id]);
                    settle_snapshot_on_paid($order);
                    notify_shop_order_paid($order);
                }
            } else {
                // demo 在状态机内完成积分预留/全价回退；沙箱金额已在发起时确定，回调不得再改变积分口径
                if ($paymentMethod === 'alipay_sandbox') {
                    if ((int)$order['points_paid'] > 0 && !order_payment_points_reserved($order)) {
                        throw new DomainException('积分抵扣尚未预留，请从支付页重新发起');
                    }
                } else {
                    $order = order_prepare_payment($order);
                }
                query("UPDATE orders SET status='paid',paid_at=NOW(),payment_method=? WHERE id=?", [$paymentMethod, $id]);
                // 佣金快照：支付成功那一刻按店铺费率定死，之后改费率不影响历史单
                settle_snapshot_on_paid(array_merge($order, ['settle_status' => 'none']));
                // 拼团订单：支付成功事务内成团判定（group_buy_settle 内部锁 group_buys 行防并发判团竞态）
                if (!empty($order['group_member_id'])) group_buy_settle((int)$id);
                notify_shop_order_paid($order);
            }
        } elseif ($action === 'ship' && $manager && $order['status'] === 'paid') {
            if (one("SELECT id FROM refund_requests WHERE order_id=? AND status='pending'", [$id])) throw new DomainException('此订单正在申请退款，请先处理');
            // 拼团订单未成团前禁止发货（成团结果以 orders.group_success 为准）
            if (!empty($order['group_member_id']) && !(int)$order['group_success']) throw new DomainException('拼团尚未成功，暂不能发货');
            $company = trim($data['express_company'] ?? ''); $number = trim($data['express_no'] ?? '');
            if (!$company || mb_strlen($company)>50 || !preg_match('/^[A-Za-z0-9-]{5,100}$/D',$number)) throw new DomainException('请填写快递公司及有效运单号');
            query("UPDATE orders SET status='shipped',express_company=?,express_no=?,shipped_at=NOW() WHERE id=?", [$company,$number,$id]);
            notify((int)$order['user_id'], 'order', '您的订单已发货（运单号 '.$number.'）', '订单 '.$order['order_no'].' 已由'.$company.'发出，运单号 '.$number.'，请注意查收。', 'my_orders.php');
            // 村级自提点：发货时自动分配到自提点（仅 addr_type='pickup' 生成记录，普通快递静默跳过）
            pickup_assign_order((int)$id);
        } elseif ($action === 'receive' && $owner && $order['status'] === 'shipped') {
            query("UPDATE orders SET status='completed',completed_at=NOW() WHERE id=?", [$id]);
            // 确认收货发分：实付 = 商品合计 - 优惠券优惠 - 积分抵扣 - 会员折扣，每 1 元 = 1 分（向下取整）；
            // 2026-10-19 六档升级：白钻及以上按等级积分倍率加成（倍率取发分时点等级，×10 整数口径）
            $paidCents = (int)round(((float)$order['total_amount']) * 100) - (int)round(((float)$order['discount_amount']) * 100) - (int)$order['points_discount_cents'] - (int)$order['member_discount_cents'];
            $rateRow = one('SELECT l.points_rate_x10 FROM users u JOIN user_levels l ON l.id=u.level_id WHERE u.id=?', [(int)$order['user_id']]);
            $pointsRate = $rateRow ? max(10, (int)$rateRow['points_rate_x10']) : 10;
            $earned = max(0, (int)floor($paidCents * $pointsRate / 1000));
            if ($earned > 0) grant_points((int)$order['user_id'], 'order', $earned, (int)$id, '确认收货赠送积分' . ($pointsRate > 10 ? '（含会员积分倍率加成）' : ''));
            // 会员等级积累：与发分同一事务同一实付口径（completed 触发，退款不扣减）
            level_accrue((int)$order['user_id'], (int)$id, max(0, $paidCents));
        } elseif ($action === 'refund' && $owner && $order['status'] === 'paid') {
            if (one('SELECT id FROM refund_requests WHERE order_id=?', [$id])) throw new DomainException('已提交退款申请');
            if ($order['payment_method'] !== 'demo') throw new DomainException('此订单需联系商家核实支付后办理退款');
            $reason = trim($data['reason'] ?? '');
            if (mb_strlen($reason)<2 || mb_strlen($reason)>500) throw new DomainException('退款原因需为 2 至 500 个字符');
            query("INSERT INTO refund_requests(order_id,user_id,reason,status) VALUES(?,?,?,'pending')",[$id,$actor,$reason]);
            notify_shop_owner((int)($order['shop_id'] ?? 0), 'refund', '买家申请退款',
                '订单 '.$order['order_no'].' 买家申请退款：'.mb_substr($reason, 0, 120).'，请到订单管理处理。', 'admin_orders.php?order_id='.(int)$order['id']);
        } elseif ($action === 'refund_offline' && $manager && $order['status'] === 'paid') {
            // 线下退款登记：非 demo 支付（沙箱/真实网关）无法自助退款，商户在支付渠道侧人工退款后在此登记留痕
            if ($order['payment_method'] === 'demo') throw new DomainException('演示支付订单请直接点「批准演示退款」');
            $request = one("SELECT * FROM refund_requests WHERE order_id=? AND status='pending' FOR UPDATE",[$id]);
            if (!$request) throw new DomainException('没有待处理的退款申请');
            $channel = trim((string)($data['refund_channel'] ?? ''));
            $refNo = trim((string)($data['refund_ref'] ?? ''));
            if (mb_strlen($channel) < 2 || mb_strlen($channel) > 50) throw new DomainException('请填写退款渠道（2 至 50 字，如：支付宝）');
            if (mb_strlen($refNo) < 4 || mb_strlen($refNo) > 100) throw new DomainException('请填写渠道侧退款流水号（4 至 100 字，用于对账核验）');
            release_stock($order);
            if ((int)$order['points_paid'] > 0) grant_points((int)$order['user_id'], 'pay', (int)$order['points_paid'], (int)$id, '线下退款返还积分抵扣');
            query("UPDATE orders SET status='cancelled' WHERE id=?",[$id]);
            settle_exclude_order((int)$id);
            query("UPDATE refund_requests SET status='approved',processed_at=NOW(),refund_channel=?,refund_ref=? WHERE id=?",[$channel,$refNo,(int)$request['id']]);
            notify((int)$order['user_id'], 'refund', '退款已办理',
                '订单 '.$order['order_no'].' 已在'.$channel.'办理退款，流水号 '.$refNo.'，请留意到账。', 'my_orders.php');
            // 退款凭证留痕直接写订单留言表：不走 send_order_message，避免给买家重复推一条「商家回复」通知
            query('INSERT INTO order_messages(order_id,sender_role,sender_id,content) VALUES(?,?,?,?)',
                [(int)$id, 'merchant', (int)$actor, mb_substr('线下退款已办理：'.$channel.' · 流水号 '.$refNo, 0, 500)]);
        } elseif (in_array($action,['refund_approve','refund_reject'],true) && $manager && $order['status']==='paid') {
            // 允许重试渠道退款失败的单：状态集合覆盖 pending 与 refund_failed
            $request = one("SELECT * FROM refund_requests WHERE order_id=? AND status IN ('pending','refund_failed') FOR UPDATE",[$id]);
            if (!$request) throw new DomainException('没有待处理的退款申请');
            $refundRef = '';
            if ($action==='refund_approve') {
                if ($order['payment_method'] !== 'demo') {
                    // 真实渠道退款：先落库 refunding 再调渠道（顺序反了会出现"钱退了本地还是 pending"）
                    require_once __DIR__.'/alipay.php';
                    $outNo = trim((string)($request['out_request_no'] ?? ''));
                    if ($outNo === '') $outNo = $order['order_no'].'-R'.(int)$request['id']; // 幂等号：同一申请重试复用
                    $amountCents = (int)round(((float)$order['paid_cents']) * 100);
                    // 支付宝沙箱单支付成功时未回写 paid_cents（实付以发起支付时的应付口径为准），退款金额回退到应付口径
                    if ($amountCents <= 0) $amountCents = order_payable_cents($order);
                    if ($amountCents <= 0) throw new DomainException('订单实付金额异常，无法发起渠道退款');
                    query("UPDATE refund_requests SET status='refunding',out_request_no=?,attempt_count=attempt_count+1,last_error='' WHERE id=? AND status IN ('pending','refund_failed')",
                        [$outNo, (int)$request['id']]);
                    $conn->commit(); // 先提交退款中状态，外部接口不能留在事务里
                    list($gatewayOk, $gatewayError) = channel_refund_attempt($order['order_no'], $amountCents, $outNo);
                    $conn->begin_transaction();
                    if (!$gatewayOk) {
                        $reason = $gatewayError !== '' ? mb_substr('渠道退款未成功：'.$gatewayError, 0, 255) : '渠道退款未成功（网络/签名/渠道拒绝），可重试';
                        query("UPDATE refund_requests SET status='refund_failed',last_error=? WHERE id=?", [$reason, (int)$request['id']]);
                        notify_shop_owner((int)($order['shop_id'] ?? 0), 'refund', '渠道退款失败',
                            '订单 '.$order['order_no'].' 的渠道退款未成功，请在订单页重试或线下登记。', 'admin_orders.php?order_id='.(int)$id);
                        $conn->commit();
                        throw new DomainException('渠道退款未成功，已标记为待重试（可在订单页重新发起）');
                    }
                    $refundRef = $outNo;
                }
                release_stock($order);
                // 商家同意退款：返还支付时扣减的积分抵扣（与优惠券恢复对称；grant_points 同向幂等防重）
                if ((int)$order['points_paid'] > 0) grant_points((int)$order['user_id'], 'pay', (int)$order['points_paid'], (int)$id, '退款返还积分抵扣');
                query("UPDATE orders SET status='cancelled' WHERE id=?",[$id]);
                settle_exclude_order((int)$id); // 退款单退出结算（已进结算单的靠跨期调整冲回）
            }
            if ($action==='refund_approve' && $refundRef !== '') {
                query("UPDATE refund_requests SET status='approved',processed_at=NOW(),refund_channel='alipay',refund_ref=? WHERE id=?",[$refundRef,(int)$request['id']]);
            } else {
                query('UPDATE refund_requests SET status=?,processed_at=NOW() WHERE id=?',[$action==='refund_approve'?'approved':'rejected',(int)$request['id']]);
            }
            notify((int)$order['user_id'], 'refund', $action==='refund_approve' ? '退款申请已同意' : '退款申请未被通过',
                '订单 '.$order['order_no'].' 的退款申请'.($action==='refund_approve' ? '已由商家同意' : '被商家拒绝').($action==='refund_approve' ? '，退款将按原支付方式退回。' : '，如有疑问请与商家留言沟通。'), 'my_orders.php');
        } elseif ($action === 'after_sale' && $owner && in_array($order['status'], ['shipped','completed'], true)) {
            if (one('SELECT id FROM after_sale_requests WHERE order_id=?', [$id])) throw new DomainException('已提交售后申请');
            $reason = trim($data['reason'] ?? '');
            if (mb_strlen($reason) < 2 || mb_strlen($reason) > 500) throw new DomainException('退货原因需为 2 至 500 个字符');
            query("INSERT INTO after_sale_requests(order_id,user_id,reason,status) VALUES(?,?,?,'pending')", [$id,$actor,$reason]);
            notify_shop_owner((int)($order['shop_id'] ?? 0), 'refund', '买家申请退货退款',
                '订单 '.$order['order_no'].' 买家申请退货退款：'.mb_substr($reason, 0, 120).'，请到订单管理处理。', 'admin_orders.php?order_id='.(int)$order['id']);
        } elseif ($action === 'after_sale_ship' && $owner && in_array($order['status'], ['shipped','completed'], true)) {
            // 买家在商家同意退货后填写退货物流（校验规则与发货分支一致）
            $request = one("SELECT * FROM after_sale_requests WHERE order_id=? AND status='approved' FOR UPDATE", [$id]);
            if (!$request) throw new DomainException('该售后单状态已变化');
            $company = trim($data['return_express_company'] ?? ''); $number = trim($data['return_express_no'] ?? '');
            if (!$company || mb_strlen($company) > 50 || !preg_match('/^[A-Za-z0-9-]{5,100}$/D', $number)) throw new DomainException('请填写快递公司及有效运单号');
            query('UPDATE after_sale_requests SET return_express_company=?, return_express_no=? WHERE id=?', [$company, $number, (int)$request['id']]);
        } elseif (in_array($action, ['after_sale_approve','after_sale_reject'], true) && $manager && in_array($order['status'], ['shipped','completed'], true)) {
            $request = one("SELECT * FROM after_sale_requests WHERE order_id=? AND status='pending' FOR UPDATE", [$id]);
            if (!$request) throw new DomainException('没有待处理的退货退款申请');
            query('UPDATE after_sale_requests SET status=?,processed_at=NOW() WHERE id=?', [$action === 'after_sale_approve' ? 'approved' : 'rejected', (int)$request['id']]);
        } elseif ($action === 'after_sale_receive' && $manager && in_array($order['status'], ['shipped','completed'], true)) {
            // 事务内 FOR UPDATE 锁定待收货/渠道失败的售后单：状态一旦流转（refunded）即拒绝重复回补，
            // refund_failed 允许重试（与仅退款 refund_approve 的重试口径一致）
            $request = one("SELECT * FROM after_sale_requests WHERE order_id=? AND status IN ('approved','refund_failed') FOR UPDATE", [$id]);
            if (!$request) throw new DomainException('该售后单状态已变化');
            if ($order['payment_method'] === 'demo') {
                // release_stock 依 stock_reserved 标志位整单只回补一次：sku_id>0 回补 product_skus，默认规格回补 products
                release_stock($order);
                // 已发货订单售后完成：买家已寄回商品、库存已回补，订单闭环置 cancelled（与仅退款/拼团超时退款口径一致，退款不积累等级消费）
                // 已是 completed 的订单保持完成态：等级与积分按"退款终身制不扣减"保留
                if ($order['status'] === 'shipped') {
                    query("UPDATE orders SET status='cancelled' WHERE id=?", [$id]);
                }
                // 退货退款同样返还支付时扣减的积分抵扣（grant_points 同向幂等防重）
                if ((int)$order['points_paid'] > 0) grant_points((int)$order['user_id'], 'pay', (int)$order['points_paid'], (int)$id, '退货退款返还积分抵扣');
                query("UPDATE after_sale_requests SET status='refunded', received_at=NOW() WHERE id=?", [(int)$request['id']]);
                settle_exclude_order((int)$id); // 退货退款完成：退出结算（已结算的靠跨期调整冲回）
            } else {
                // 真实渠道退货退款：整单原路退回，幂等号 order_no-A{售后ID}，重试复用；先落库再调渠道
                $outNo = trim((string)($request['out_request_no'] ?? ''));
                if ($outNo === '') $outNo = $order['order_no'].'-A'.(int)$request['id'];
                $amountCents = (int)round(((float)$order['paid_cents']) * 100);
                if ($amountCents <= 0) throw new DomainException('订单实付金额异常，无法发起渠道退款');
                query("UPDATE after_sale_requests SET status='refunding',out_request_no=?,attempt_count=attempt_count+1,last_error='' WHERE id=? AND status IN ('approved','refund_failed')",
                    [$outNo, (int)$request['id']]);
                $conn->commit(); // 先提交退款中状态，外部接口不能留在事务里
                list($gatewayOk, $gatewayError) = channel_refund_attempt($order['order_no'], $amountCents, $outNo);
                $conn->begin_transaction();
                if (!$gatewayOk) {
                    $reason = $gatewayError !== '' ? mb_substr('渠道退款未成功：'.$gatewayError, 0, 255) : '渠道退款未成功（网络/签名/渠道拒绝），可重试';
                    query("UPDATE after_sale_requests SET status='refund_failed',last_error=? WHERE id=?", [$reason, (int)$request['id']]);
                    notify_shop_owner((int)($order['shop_id'] ?? 0), 'refund', '退货退款渠道退款失败',
                        '订单 '.$order['order_no'].' 的退货退款未成功，请在订单页重试或线下登记。', 'admin_orders.php?order_id='.(int)$id);
                    $conn->commit();
                    throw new DomainException('渠道退款未成功，已标记为待重试（可在订单页重新发起）');
                }
                release_stock($order);
                if ($order['status'] === 'shipped') {
                    query("UPDATE orders SET status='cancelled' WHERE id=?", [$id]);
                }
                if ((int)$order['points_paid'] > 0) grant_points((int)$order['user_id'], 'pay', (int)$order['points_paid'], (int)$id, '退货退款返还积分抵扣');
                query("UPDATE after_sale_requests SET status='refunded', received_at=NOW() WHERE id=?", [(int)$request['id']]);
                settle_exclude_order((int)$id);
            }
        } else { throw new DomainException('无权操作或订单状态已改变，请刷新查看'); }
        if ($backend) audit_log('order.' . $action, 'order', $id, ['previous_status'=>$order['status']], 'success', true);
        $newOrder = one('SELECT status FROM orders WHERE id=?', [$id]);
        if ($newOrder && $newOrder['status'] !== $order['status']) {
            log_info('order_status', ['order_id'=>$id,'from'=>$order['status'],'to'=>$newOrder['status']]);
        }
        $conn->commit();
    } catch (Throwable $e) { $conn->rollback(); throw $e; }
}
