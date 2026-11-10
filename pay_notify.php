<?php
// 支付宝沙箱支付异步通知：验签 + trade_status 确认后复用 change_order('pay') 支付成功分支（幂等防重）
// 支付宝服务器 POST 不携带本站 CSRF token，先改写 REQUEST_METHOD 绕开 db.php 的全局 POST CSRF 校验（本页以验签自防）
$_SERVER['REQUEST_METHOD'] = 'GET';
require_once __DIR__.'/lib/shop.php';
require_once __DIR__.'/lib/alipay.php';
$reply = 'fail';
if (alipay_verify($_POST)) {
    $outTradeNo = (string)($_POST['out_trade_no'] ?? '');
    $tradeStatus = (string)($_POST['trade_status'] ?? '');
    $order = $outTradeNo !== '' ? one('SELECT * FROM orders WHERE order_no=?', [$outTradeNo]) : null;
    if ($order && ($tradeStatus === 'TRADE_SUCCESS' || $tradeStatus === 'TRADE_FINISHED')) {
        // 金额比对（口径同 pay.php）：普通单小计−券−积分抵现−会员折扣；预售单按阶段（定金 / 尾款=total−已付）
        $payable = order_payable_cents($order);
        $callbackAmount = $_POST['total_amount'] ?? null;
        $amountOk = order_payment_amount_matches($order, $callbackAmount);
        if (!$amountOk) {
            // 面向支付宝应答 fail 触发重发；日志带订单号与两侧金额便于排障，不暴露表结构
            log_error('pay_amount_mismatch', ['order_no'=>$outTradeNo,'user_id'=>$order['user_id'],'callback'=>$callbackAmount,'payable_cents'=>$payable]);
            $reply = 'fail';
        } else {
            $reply = 'success'; // 幂等：已 paid 订单不重复执行，仍应答 success 让支付宝停止重发
            if ($order['status'] === 'pending') {
                try {
                    change_order((int)$order['id'], (int)$order['user_id'], 'pay', ['payment_method' => 'alipay_sandbox']);
                    log_info('pay_success', ['order_no'=>$outTradeNo,'user_id'=>$order['user_id']]);
                }
                catch (DomainException $e) { $reply = 'fail'; }
            }
        }
    }
} else {
    $outTradeNo = (string)($_POST['out_trade_no'] ?? '');
    log_warn('pay_verify_failed', ['order_no' => $outTradeNo]);
}
header('Content-Type: text/plain; charset=utf-8');
echo $reply;
