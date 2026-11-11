<?php
// lib/pickup.php — 村级自提点业务逻辑（2026-11-10）
// 覆盖：自提点查询、订单分配、到站/完成状态变更、取件码生成
// 所有状态变更必须用 log_info() 而非 error_log()

if (!function_exists('pickup_point_active')) {
/**
 * 根据 ID 获取可用自提点
 * @param int $pickupPointId
 * @return array|null 自提点记录，不存在或已停用返回 null
 */
function pickup_point_active($pickupPointId) {
    return one("SELECT * FROM pickup_points WHERE id=? AND status='active'", [(int)$pickupPointId]);
}}

if (!function_exists('pickup_point_by_token')) {
/**
 * 根据令牌获取自提点（工作台认证用）
 * @param string $token 访问令牌
 * @param string $clientIp 客户端 IP（用于白名单校验）
 * @return array|null 自提点记录，令牌无效/IP不在白名单/已停用返回 null
 */
function pickup_point_by_token($token, $clientIp) {
    $point = one("SELECT * FROM pickup_points WHERE access_token=? AND status='active'", [$token]);
    if (!$point) return null;

    // IP 白名单校验（whitelist 为空或 NULL 则不限制）
    if ($point['ip_whitelist'] && trim($point['ip_whitelist']) !== '') {
        $whitelist = json_decode($point['ip_whitelist'], true);
        if (is_array($whitelist) && !in_array($clientIp, $whitelist, true)) {
            log_info('pickup_desk_ip_denied', ['point_id' => $point['id'], 'client_ip' => $clientIp]);
            return null;
        }
    }

    return $point;
}}

if (!function_exists('pickup_assign_order')) {
/**
 * 订单发货时自动分配到自提点（仅 pickup_point_id 有值的订单生成记录）
 * @param int $orderId 订单 ID
 * @return bool 是否生成了自提记录（非自提地址返回 false 但不报错）
 */
function pickup_assign_order($orderId) {
    $order = one("SELECT * FROM orders WHERE id=?", [(int)$orderId]);

    if (!$order || !$order['pickup_point_id']) {
        return false; // 非自提订单，静默跳过
    }

    // 幂等：已存在记录则跳过
    if (one("SELECT id FROM order_pickups WHERE order_id=?", [$orderId])) {
        return true;
    }

    // 生成 6 位数字取件码（100000~999999）
    $pickupCode = (string)mt_rand(100000, 999999);

    query("INSERT INTO order_pickups (order_id, pickup_point_id, pickup_code, status, created_at)
           VALUES (?, ?, ?, 'pending', NOW())",
           [$orderId, (int)$order['pickup_point_id'], $pickupCode]);

    log_info('pickup_assigned', [
        'order_id' => $orderId,
        'order_no' => $order['order_no'],
        'pickup_point_id' => $order['pickup_point_id'],
        'pickup_code' => $pickupCode
    ]);

    return true;
}}

if (!function_exists('pickup_arrive')) {
/**
 * 管理员标记包裹已到站（幂等）
 * @param int $orderPickupId order_pickups.id
 * @param int $pickupPointId 自提点 ID（用于权限校验）
 * @return bool 是否成功
 */
function pickup_arrive($orderPickupId, $pickupPointId) {
    $record = one("SELECT * FROM order_pickups WHERE id=? AND pickup_point_id=?", [(int)$orderPickupId, (int)$pickupPointId]);
    if (!$record) return false;

    // 幂等：已到站则跳过
    if ($record['status'] === 'arrived' || $record['status'] === 'completed') {
        return true;
    }

    query("UPDATE order_pickups SET status='arrived', arrived_at=NOW() WHERE id=?", [$orderPickupId]);

    log_info('pickup_arrived', [
        'order_pickup_id' => $orderPickupId,
        'order_id' => $record['order_id'],
        'pickup_point_id' => $pickupPointId
    ]);

    return true;
}}

if (!function_exists('pickup_mark_notified')) {
/**
 * 标记已通知买家（预留接口，当前版本不自动通知）
 * @param int $orderPickupId order_pickups.id
 * @return bool
 */
function pickup_mark_notified($orderPickupId) {
    query("UPDATE order_pickups SET notified_at=NOW() WHERE id=? AND notified_at IS NULL", [(int)$orderPickupId]);
    return true;
}}

if (!function_exists('pickup_set_mode')) {
/**
 * 设置交付模式（到店自提 / 送货上门）
 * @param int $orderPickupId order_pickups.id
 * @param int $pickupPointId 自提点 ID（用于权限校验）
 * @param string $mode 'pickup' 或 'delivery'
 * @return bool
 */
function pickup_set_mode($orderPickupId, $pickupPointId, $mode) {
    if (!in_array($mode, ['pickup', 'delivery'], true)) return false;

    $record = one("SELECT * FROM order_pickups WHERE id=? AND pickup_point_id=?", [(int)$orderPickupId, (int)$pickupPointId]);
    if (!$record) return false;

    query("UPDATE order_pickups SET delivery_mode=? WHERE id=?", [$mode, $orderPickupId]);

    log_info('pickup_mode_changed', [
        'order_pickup_id' => $orderPickupId,
        'order_id' => $record['order_id'],
        'pickup_point_id' => $pickupPointId,
        'mode' => $mode
    ]);

    return true;
}}

if (!function_exists('pickup_finish')) {
/**
 * 完成交付（到店自提或送货上门）
 * 注意：完成自提不改变 orders.status（保持 shipped），末端交付与订单状态机解耦
 * @param int $orderPickupId order_pickups.id
 * @param int $pickupPointId 自提点 ID（用于权限校验）
 * @param string $completedBy 完成操作人（代收场景记录代收人姓名+电话）
 * @param string $notes 备注（代收人身份、特殊情况说明等）
 * @return bool
 */
function pickup_finish($orderPickupId, $pickupPointId, $completedBy = '', $notes = '') {
    $record = one("SELECT * FROM order_pickups WHERE id=? AND pickup_point_id=?", [(int)$orderPickupId, (int)$pickupPointId]);
    if (!$record) return false;

    // 幂等：已完成则跳过
    if ($record['status'] === 'completed') {
        return true;
    }

    query("UPDATE order_pickups SET status='completed', completed_at=NOW(), completed_by=?, notes=? WHERE id=?",
          [$completedBy, $notes, $orderPickupId]);

    log_info('pickup_completed', [
        'order_pickup_id' => $orderPickupId,
        'order_id' => $record['order_id'],
        'pickup_point_id' => $pickupPointId,
        'delivery_mode' => $record['delivery_mode'],
        'completed_by' => $completedBy,
        'notes' => $notes
    ]);

    return true;
}}

if (!function_exists('pickup_code_brief')) {
/**
 * 取件码脱敏显示（前三位 + ***，如：123***）
 * @param string $code 6位取件码
 * @return string
 */
function pickup_code_brief($code) {
    if (strlen($code) !== 6) return $code;
    return substr($code, 0, 3) . '***';
}}
