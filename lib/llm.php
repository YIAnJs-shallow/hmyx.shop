<?php
// 统一大模型对话客户端（2026-12-18 接入站内「豆包」圆球客服）
// 为什么单独一层：方舟官方直连（ARK_API_URL）在本机实测两个口径都不可用——
//   /api/coding/v3 报「Your account does not have a valid CodingPlan subscription」；
//   /api/v3 报「model or endpoint does not exist or you do not have access」（未开通模型/无推理接入点）。
// 因此改为「方舟直连优先、聚合网关兜底」的可切换链路：密钥与模型名全部落在 secrets.php，
// 换供应商只改配置不改代码；两个都拿到不到就返回 null，页面优雅降级（不抛错、不白屏）。
require_once __DIR__ . '/image_search.php'; // 复用 secrets 加载与 ARK 常量
if (!defined('LLM_API_URL')) define('LLM_API_URL', 'https://www.dmxapi.cn/v1/chat/completions');
if (!defined('LLM_CHAT_MODEL')) define('LLM_CHAT_MODEL', 'doubao-seed-2-0-pro-260215');
if (!defined('LLM_TIMEOUT')) define('LLM_TIMEOUT', 45);

// phpStudy 运行时缺系统 CA（Web SAPI 下 curl 报 unable to get local issuer certificate），显式指定本机 CA
function llm_ca_file() {
    static $cache = null;
    if ($cache !== null) return $cache;
    $path = dirname(dirname(dirname(__DIR__))) . '/private/certs/cacert.pem';
    $cache = is_file($path) ? $path : '';
    return $cache;
}

// 通用 JSON POST：返回 ['code'=>int,'body'=>string,'err'=>string]
function llm_post_json($url, $apiKey, array $payload, $timeout) {
    $ch = curl_init($url);
    $opts = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Authorization: Bearer ' . $apiKey],
        CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE),
        CURLOPT_TIMEOUT => $timeout,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
    ];
    $ca = llm_ca_file();
    if ($ca !== '') $opts[CURLOPT_CAINFO] = $ca;
    curl_setopt_array($ch, $opts);
    $body = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    return ['code' => $code, 'body' => (string)$body, 'err' => (string)$err];
}

// 从 OpenAI 兼容响应里取正文
function llm_extract_content($body) {
    $data = json_decode((string)$body, true);
    if (!is_array($data)) return null;
    $content = $data['choices'][0]['message']['content'] ?? null;
    if (is_string($content) && trim($content) !== '') return trim($content);
    return null;
}

// 单轮对话：$messages 为 OpenAI 风格消息数组；全部供应商失败返回 null
function llm_chat(array $messages, $temperature = 0.3) {
    if (getenv('LLM_CHAT_FAIL') === '1') return null;                            // 测试注入：模拟全部失败
    $override = getenv('LLM_CHAT_OVERRIDE');                                     // 测试注入：固定回复文本
    if (is_string($override) && trim($override) !== '') return trim($override);

    $providers = [];
    if (defined('LLM_API_KEY') && is_string(LLM_API_KEY) && trim(LLM_API_KEY) !== '') {
        $providers[] = ['url' => LLM_API_URL, 'key' => LLM_API_KEY, 'model' => LLM_CHAT_MODEL];
    }
    if (defined('ARK_API_KEY') && is_string(ARK_API_KEY) && trim(ARK_API_KEY) !== '') {
        $providers[] = ['url' => ARK_API_URL, 'key' => ARK_API_KEY, 'model' => defined('ARK_MODEL_GUIDE') ? ARK_MODEL_GUIDE : 'doubao-seed-2.1-pro'];
    }
    foreach ($providers as $p) {
        $payload = ['model' => $p['model'], 'messages' => $messages, 'temperature' => $temperature];
        $r = llm_post_json($p['url'], $p['key'], $payload, LLM_TIMEOUT);
        $content = $r['code'] === 200 ? llm_extract_content($r['body']) : null;
        if ($content !== null) return $content;
        error_log('llm_chat fail model=' . $p['model'] . ' http=' . $r['code'] . ' err=' . $r['err'] . ' body=' . mb_substr($r['body'], 0, 200));
    }
    return null;
}
