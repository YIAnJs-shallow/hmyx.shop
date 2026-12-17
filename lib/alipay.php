<?php
// 支付宝沙箱支付：自实现 RSA2(SHA256WithRSA) 签名/验签与交易查询，不依赖 composer SDK。
// 密钥常量来自 Web 根目录外 private/my_project/secrets.php，禁止硬编码入库。
// 本文件是密钥常量的首个加载点：主动引入 secrets.php（幂等），保证 pay.php 直连链路可用。
if (!defined('ALIPAY_SANDBOX_APP_ID')) {
    $alipaySecretsPath = project_private_config_dir() . '/secrets.php';
    if (is_file($alipaySecretsPath)) require_once $alipaySecretsPath;
}
// 站点对外地址（含中文域名的 punycode 形式），用于 return_url / notify_url
// 可在 secrets.php 里先定义 ALIPAY_SITE_BASE 覆盖：本地沙箱联调时填 http://localhost/my_project，
// 回跳能落到本机；notify 是服务器到服务器回调，localhost 收不到，只能靠 return_url 走通本地验证
if (!defined('ALIPAY_SITE_BASE')) define('ALIPAY_SITE_BASE', 'https://xn--4oq564b47zxtj');

function alipay_private_key_resource() {
    $key = trim(ALIPAY_APP_PRIVATE_KEY);
    if ($key === '') throw new RuntimeException('支付宝应用私钥未配置');
    if (strpos($key, '-----BEGIN') === 0) $pem = $key; // 已是完整 PEM
    else {
        // PKCS#8 与 PKCS#1 双格式兼容：源可能是 openssl genpkey(8) 或传统导出(1)
        $body = chunk_split($key, 64, "\n");
        $pem = "-----BEGIN PRIVATE KEY-----\n" . $body . "-----END PRIVATE KEY-----";
        $res = openssl_pkey_get_private($pem);
        if ($res === false) $pem = "-----BEGIN RSA PRIVATE KEY-----\n" . $body . "-----END RSA PRIVATE KEY-----";
    }
    $res = openssl_pkey_get_private($pem);
    if ($res === false) throw new RuntimeException('支付宝应用私钥格式无效');
    return $res;
}

// 将 Base64 单行公钥规范化为 PEM（可透传已是 PEM 的文本）
function alipay_public_key_pem($key) {
    $key = trim((string)$key);
    if (strpos($key, '-----BEGIN') !== false) return $key;
    return "-----BEGIN PUBLIC KEY-----\n" . chunk_split($key, 64, "\n") . "-----END PUBLIC KEY-----";
}

// 参与签名的参数串：按 key ASCII 升序 k=v&，剔除空值与 sign（值不做 urlencode）
// 注意：sign_type 必须参与签名——网关 reconstruct 的待验串含 sign_type，漏掉会稳定报 isv.invalid-signature（2026-12-17 实测）
function alipay_sign_content(array $params) {
    $filtered = [];
    foreach ($params as $k => $v) {
        if ($k === 'sign' || $v === '' || $v === null) continue;
        $filtered[(string)$k] = (string)$v;
    }
    ksort($filtered, SORT_STRING);
    $pairs = [];
    foreach ($filtered as $k => $v) $pairs[] = $k . '=' . $v;
    return implode('&', $pairs);
}

// 签名：附入 sign(base64) 与 sign_type=RSA2，返回完整参数数组
function alipay_sign(array $params) {
    // sign_type 必须先落参数表再算签名串，否则“签的时候没有、发的时候有”会导致网关验签失败
    $params['sign_type'] = 'RSA2';
    $content = alipay_sign_content($params);
    $signature = '';
    if (!openssl_sign($content, $signature, alipay_private_key_resource(), OPENSSL_ALGO_SHA256)) {
        throw new RuntimeException('支付宝签名失败');
    }
    $params['sign'] = base64_encode($signature);
    return $params;
}

// 通用 RSA2 内容验签：页面回跳与 API 响应共用密钥处理，但签名原文分别构造
function alipay_verify_content_signature($content, $signature, $publicKey = null) {
    if (!is_string($content) || !is_string($signature) || $signature === '') return false;
    $defaultKey = getenv('ALIPAY_VERIFY_KEY_OVERRIDE') ?: ALIPAY_ALIPAY_PUBLIC_KEY;
    $pem = alipay_public_key_pem($publicKey !== null ? $publicKey : $defaultKey);
    $pub = openssl_pkey_get_public($pem);
    if ($pub === false) return false;
    $decoded = base64_decode($signature, true);
    return $decoded !== false && openssl_verify($content, $decoded, $pub, OPENSSL_ALGO_SHA256) === 1;
}

// 验签：$publicKey 可传 Base64 或 PEM（默认用支付宝公钥常量；环境变量 ALIPAY_VERIFY_KEY_OVERRIDE 仅用于集成测试注入应用公钥自验）；缺参/验签失败一律 false
function alipay_verify(array $params, $publicKey = null) {
    if (!isset($params['sign']) || !is_string($params['sign']) || $params['sign'] === '') return false;
    return alipay_verify_content_signature(alipay_sign_content($params), $params['sign'], $publicKey);
}

// API 响应签名原文是响应节点的原始 JSON，而非页面回跳的 k=v& 参数串；提取时兼容字符串内括号与转义
function alipay_response_payload($body, $rootNode) {
    if (!is_string($body) || $body === '') return null;
    $data = json_decode($body, true);
    if (!is_array($data) || !isset($data[$rootNode], $data['sign']) || !is_array($data[$rootNode]) || !is_string($data['sign'])) return null;
    $needle = '"'.$rootNode.'"';
    $rootIndex = strpos($body, $needle);
    if ($rootIndex === false || $rootIndex !== strrpos($body, $needle)) return null;
    $start = strpos($body, '{', $rootIndex + strlen($needle));
    if ($start === false) return null;
    $depth = 0; $inString = false; $escaped = false; $end = null;
    $length = strlen($body);
    for ($i = $start; $i < $length; $i++) {
        $char = $body[$i];
        if ($inString) {
            if ($escaped) $escaped = false;
            elseif ($char === '\\') $escaped = true;
            elseif ($char === '"') $inString = false;
            continue;
        }
        if ($char === '"') { $inString = true; continue; }
        if ($char === '{') $depth++;
        elseif ($char === '}') {
            $depth--;
            if ($depth === 0) { $end = $i; break; }
            if ($depth < 0) return null;
        }
    }
    if ($end === null) return null;
    $source = substr($body, $start, $end - $start + 1);
    $response = json_decode($source, true);
    if (!is_array($response) || $response != $data[$rootNode]) return null;
    return ['response'=>$response, 'sign_source'=>$source, 'sign'=>$data['sign']];
}

function alipay_verify_api_response($body, $rootNode) {
    $payload = alipay_response_payload($body, $rootNode);
    if (!$payload || !alipay_verify_content_signature($payload['sign_source'], $payload['sign'])) return null;
    return $payload['response'];
}

// 网关地址：环境变量 ALIPAY_GATEWAY_OVERRIDE 仅用于集成测试注入不可达地址，正常运行取 secrets.php 的 ALIPAY_GATEWAY
function alipay_gateway() {
    $override = getenv('ALIPAY_GATEWAY_OVERRIDE');
    return (is_string($override) && $override !== '') ? $override : ALIPAY_GATEWAY;
}

// 向网关发送同一签名请求（GET）：curl 失败或响应含 invalid-signature 返回 false，否则返回响应体
function alipay_gateway_probe(array $params) {
    $url = alipay_gateway() . '?' . http_build_query($params);
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 15,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
    ]);
    $body = curl_exec($ch);
    if ($body === false) {
        // phpStudy 环境若缺 CA 报错可回退关闭校验（仅限沙箱）
        $err = curl_error($ch);
        curl_close($ch);
        error_log('alipay_gateway_probe curl: ' . $err . '，回退关闭 SSL 校验（仅限沙箱）');
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => 0,
        ]);
        $body = curl_exec($ch);
        if ($body === false) { curl_close($ch); return false; }
    }
    curl_close($ch);
    return (string)$body;
}

// 预检：向网关发送同一签名请求，invalid-signature 时换新时间戳重签重试
// 返回：通过的最终参数数组（含最终 timestamp/sign）；全部失败返回 null
function alipay_signed_request_with_retry(array $baseParams, int $maxAttempts = 8): ?array {
    for ($attempt = 0; $attempt < $maxAttempts; $attempt++) {
        if ($attempt > 0) usleep(300000);
        $params = $baseParams;
        $params['timestamp'] = date('Y-m-d H:i:s');
        $params = alipay_sign($params);
        $body = alipay_gateway_probe($params);
        if ($body !== false && strpos($body, 'invalid-signature') === false) return $params;
    }
    return null;
}

// 主动查询交易（alipay.trade.query）：验签并核对订单后返回状态+金额；失败/错单返回 null
function alipay_query_trade($orderNo) {
    $params = [
        'app_id' => ALIPAY_SANDBOX_APP_ID,
        'method' => 'alipay.trade.query',
        'format' => 'JSON',
        'charset' => 'utf-8',
        'sign_type' => 'RSA2',
        'timestamp' => date('Y-m-d H:i:s'),
        'version' => '1.0',
        'biz_content' => json_encode(['out_trade_no' => $orderNo], JSON_UNESCAPED_UNICODE),
    ];
    $params = alipay_sign($params);
    $override = PHP_SAPI === 'cli' ? getenv('ALIPAY_QUERY_RESPONSE_OVERRIDE') : false;
    if (is_string($override) && $override !== '') {
        $body = $override; // 仅集成测试注入完整签名响应，不真调外网
    } else {
        // 沙箱网关仅支持 GET；TLS 证书与主机名强制校验
        $ch = curl_init(ALIPAY_GATEWAY . '?' . http_build_query($params));
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);
        $body = curl_exec($ch);
        if ($body === false) { $error = curl_error($ch); curl_close($ch); error_log('alipay_query_trade curl: ' . $error); return null; }
        curl_close($ch);
    }
    $response = alipay_verify_api_response($body, 'alipay_trade_query_response');
    if (!is_array($response) || ($response['code'] ?? '') !== '10000') {
        error_log('alipay_query_trade verify failed order_no=' . $orderNo);
        return null;
    }
    if (!isset($response['out_trade_no']) || !is_string($response['out_trade_no']) || !hash_equals((string)$orderNo, $response['out_trade_no'])) {
        error_log('alipay_query_trade order mismatch');
        return null;
    }
    $tradeStatus = $response['trade_status'] ?? '';
    return ['trade_status'=>is_string($tradeStatus) ? $tradeStatus : '', 'total_amount'=>$response['total_amount'] ?? null];
}

// 主动查单补单：不依赖 notify/return 回调，凭订单号向网关反查，确认已付款才走 change_order('pay')
// 返回 ['status'=>paid|pending|mismatch|query_failed|not_pending|blocked|disabled, 'message'=>面向用户的说明]
// 用于：支付页「我已付款」按钮、cron 对账兜底（回调丢失/本地 localhost 收不到回调时救单）
function alipay_confirm_payment(array $order) {
    if (!defined('ALIPAY_SANDBOX_APP_ID') || ALIPAY_SANDBOX_APP_ID === '') {
        return ['status' => 'disabled', 'message' => '支付宝沙箱未配置'];
    }
    $orderNo = (string)($order['order_no'] ?? '');
    if ($orderNo === '' || empty($order['id'])) {
        return ['status' => 'query_failed', 'message' => '订单信息不完整'];
    }
    if ((string)($order['status'] ?? '') !== 'pending') {
        return ['status' => 'not_pending', 'message' => '订单当前状态：' . status_name((string)$order['status'])];
    }
    $trade = alipay_query_trade($orderNo);
    if (!is_array($trade)) {
        log_warn('pay_sync_query_failed', ['order_no' => $orderNo, 'user_id' => $order['user_id'] ?? null]);
        return ['status' => 'query_failed', 'message' => '暂未查到支付结果，请稍后重试或联系管理员'];
    }
    $tradeStatus = (string)($trade['trade_status'] ?? '');
    if ($tradeStatus !== 'TRADE_SUCCESS' && $tradeStatus !== 'TRADE_FINISHED') {
        return ['status' => 'pending', 'message' => '支付未完成（当前状态：' . $tradeStatus . '）'];
    }
    if (!order_payment_amount_matches($order, $trade['total_amount'] ?? null)) {
        log_error('pay_sync_amount_mismatch', ['order_no' => $orderNo, 'user_id' => $order['user_id'] ?? null, 'queried' => $trade['total_amount'] ?? null, 'payable_cents' => order_payable_cents($order)]);
        return ['status' => 'mismatch', 'message' => '支付金额与订单应付不一致，请暂停重复付款并联系管理员核查'];
    }
    try {
        change_order((int)$order['id'], (int)$order['user_id'], 'pay', ['payment_method' => 'alipay_sandbox']);
    } catch (DomainException $e) {
        log_error('pay_sync_rejected', ['order_no' => $orderNo, 'user_id' => $order['user_id'] ?? null, 'reason' => $e->getMessage()]);
        return ['status' => 'blocked', 'message' => '支付已确认但单据无法置为已支付：' . $e->getMessage()];
    }
    log_info('pay_sync_success', ['order_no' => $orderNo, 'user_id' => $order['user_id'] ?? null]);
    return ['status' => 'paid', 'message' => '支付成功，订单已进入待发货状态'];
}

// 构造 alipay.trade.refund 请求参数（签名路径与 alipay_query_trade 一致）：供退款函数与测试断言共用
function alipay_refund_params($outTradeNo, $refundAmountCents, $outRequestNo) {
    $params = [
        'app_id' => ALIPAY_SANDBOX_APP_ID,
        'method' => 'alipay.trade.refund',
        'format' => 'JSON',
        'charset' => 'utf-8',
        'sign_type' => 'RSA2',
        'timestamp' => date('Y-m-d H:i:s'),
        'version' => '1.0',
        'biz_content' => json_encode([
            'out_trade_no' => (string)$outTradeNo,
            'refund_amount' => money((int)$refundAmountCents),
            'out_request_no' => (string)$outRequestNo,
        ], JSON_UNESCAPED_UNICODE),
    ];
    return alipay_sign($params);
}

// 沙箱退款（alipay.trade.refund）：fund_change=Y 视为成功；失败返回 false 并记日志（不做预检重试，网关恢复后由 cron 重扫）
function alipay_trade_refund($outTradeNo, $refundAmountCents, $outRequestNo) {
    $params = alipay_refund_params($outTradeNo, $refundAmountCents, $outRequestNo);
    $ch = curl_init(alipay_gateway() . '?' . http_build_query($params));
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 10,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
    ]);
    $body = curl_exec($ch);
    if ($body === false) {
        $err = curl_error($ch);
        curl_close($ch);
        error_log('alipay_trade_refund curl: ' . $err);
        return false;
    }
    curl_close($ch);
    $data = json_decode($body, true);
    $response = $data['alipay_trade_refund_response'] ?? null;
    if (!is_array($response) || (isset($response['code']) && $response['code'] !== '10000') || ($response['fund_change'] ?? '') !== 'Y') {
        error_log('alipay_trade_refund failed: ' . substr((string)$body, 0, 500));
        return false;
    }
    return true;
}
