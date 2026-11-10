<?php
// 分级日志：JSON Lines 格式，按天切分，写到 Web 根外的 private 目录

if (!defined('REQUEST_ID')) { define('REQUEST_ID', bin2hex(random_bytes(4))); }

function log_write($level, $message, array $ctx = []) {
    $logDir = dirname(__DIR__, 3) . '/private/my_project/logs';
    if (!is_dir($logDir)) {
        @mkdir($logDir, 0755, true);
        if (!is_dir($logDir)) return;
    }
    $file = $logDir . '/app-' . date('Y-m-d') . '.log';
    $line = json_encode([
        'ts' => date('Y-m-d H:i:s'),
        'level' => $level,
        'rid' => REQUEST_ID,
        'msg' => $message,
        'ctx' => $ctx
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
    @file_put_contents($file, $line, FILE_APPEND | LOCK_EX);
}

function log_info($message, array $ctx = []) {
    log_write('info', $message, $ctx);
}

function log_warn($message, array $ctx = []) {
    log_write('warn', $message, $ctx);
}

function log_error($message, array $ctx = []) {
    log_write('error', $message, $ctx);
}
