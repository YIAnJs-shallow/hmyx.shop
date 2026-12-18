<?php
// 站内「豆包」导购客服：圆球点开即对话，前端 fetch 到这里（POST message，返回 JSON）
// 安全口径：CSRF 校验（同 email_login_code.php 的 JSON 版）+ IP 限流 + 输入长度/清洗 + 输出纯文本转义在前端做
require_once __DIR__ . '/lib/security.php';
require_once 'config/db.php';
require_once __DIR__ . '/lib/sql.php';   // one()/query() 原语（限流桶与 db 查询都要用）
require_once __DIR__ . '/lib/llm.php';

header('Content-Type: application/json; charset=utf-8');

function doubao_json($success, $message, $reply = '') {
    echo json_encode(['success' => $success, 'message' => $message, 'reply' => $reply], JSON_UNESCAPED_UNICODE);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    doubao_json(false, '请求方式不正确');
}

$token = $_POST['csrf_token'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
if (!is_string($token) || !hash_equals(csrf_token(), $token)) {
    http_response_code(403);
    doubao_json(false, '页面已过期，请刷新后重试。');
}

// 每 IP 10 分钟 30 条：模型单次约 10~20 秒，限流主要防刷费用
if (!rate_limit_hit('doubao-chat:' . client_rate_ip(), 30, 600)) {
    doubao_json(false, '聊得有点快，歇几分钟再来找我～');
}
// 全站每日总闸（防被刷爆余额）：LLM_DAILY_MAX 条/天，默认 300；LLM_ENABLED=0 可一键关掉 AI
$aiEnabled = !(defined('LLM_ENABLED') && (string)LLM_ENABLED === '0');
if (!$aiEnabled) doubao_json(false, '豆包正在维护，先用顶部搜索找商品～');
$dailyMax = defined('LLM_DAILY_MAX') ? (int)LLM_DAILY_MAX : 300;
if ($dailyMax > 0 && !rate_limit_hit('doubao-chat-day:' . date('Ymd'), $dailyMax, 86400)) {
    error_log('doubao_chat: daily cap reached (' . $dailyMax . ')');
    doubao_json(false, '今天问豆包的人有点多，明天再来吧～');
}

$message = trim((string)($_POST['message'] ?? ''));
// 控制字符与超长输入一律拒绝（前端也做了 200 字上限，这里是后端兜底）
$message = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', '', $message);
if (!is_string($message) || $message === '') doubao_json(false, '说点什么吧～');
if (mb_strlen($message) > 200) doubao_json(false, '一次最多 200 字，长问题可以拆开问。');

$system = implode("\n", [
    '你是「惠蒙优选」商城的导购客服机器人，名字叫豆包。',
    '规则：',
    '1. 只聊与该商城购物相关的事：怎么挑商品、规格参数、尺寸/材质/适用场景、下单与支付、物流时效、退换货与退款规则、优惠与发票这类常识性咨询。',
    '2. 你拿不到实时数据：具体订单号、退款进度、库存数量、物流到哪了、账户余额，一律不要编造，统一回答「这个我查不到，请到『我的订单』或『售后中心』查看」，可以顺带说页面在哪。',
    '3. 不承诺价格、不承诺发货时间、不承诺赔付金额，涉及金额与责任时引导用户走平台售后流程。',
    '4. 语气口语、简短，中文回答，一般不超过 120 字；能用 1-2 句话讲清就不要展开成清单。',
    '5. 与购物无关的话题（写代码、闲聊八卦、其他平台的事）礼貌拒答，一句话带回购物场景。',
]);

$reply = llm_chat([
    ['role' => 'system', 'content' => $system],
    ['role' => 'user', 'content' => $message],
], 0.3);

if ($reply === null || $reply === '') {
    doubao_json(false, '豆包这会儿连不上，先用顶部搜索找商品，稍后再问我～');
}
if (mb_strlen($reply) > 800) $reply = mb_substr($reply, 0, 800) . '…';
doubao_json(true, 'ok', $reply);
