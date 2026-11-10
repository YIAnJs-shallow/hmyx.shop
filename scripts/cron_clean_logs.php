<?php
// 定时清理日志：删除修改时间超过 14 天的 app-*.log

$logDir = __DIR__ . '/../../../private/my_project/logs';
if (!is_dir($logDir)) {
    echo "日志目录不存在: $logDir\n";
    exit(0);
}

$deleted = 0;
$cutoff = time() - 14 * 86400;

foreach (glob($logDir . '/app-*.log') as $file) {
    if (filemtime($file) < $cutoff) {
        if (unlink($file)) {
            $deleted++;
            echo "已删除: " . basename($file) . "\n";
        }
    }
}

echo "共删除 $deleted 个过期日志文件\n";
