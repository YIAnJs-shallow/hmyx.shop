<?php
/**
 * 历史测试库自动清理（默认只演练，加 --execute 才真正 DROP）
 *
 * 背景：tests/integration.php 每次运行都会 CREATE DATABASE shop_test_<时间戳>_<随机>，
 * 跑完不自动删库，长期堆积会占满磁盘。本脚本按「保留天数」清理，并对每个库做三重安全校验。
 *
 * 用法（CLI）：
 *   php scripts/cleanup_test_databases.php                      # 演练，只列出将要删除的库
 *   php scripts/cleanup_test_databases.php --days=30            # 同默认，显式指定保留 30 天
 *   php scripts/cleanup_test_databases.php --days=30 --execute  # 真正删除
 *   php scripts/cleanup_test_databases.php --keep=shop_test_20261116_181439_bef85e  # 排除指定库
 *
 * 安全校验（任一不满足即跳过）：
 *   1) 库名必须严格匹配 shop_test_YYYYMMDD_HHMMSS_xxxxxx 或带 _restore 后缀
 *   2) 不能是当前业务库（config/db.php 的 $db_name），也不能是系统库
 *   3) 必须「不在使用中」：information_schema.PROCESSLIST 里没有任何连接挂着这个库
 *   4) 必须能取到创建时间且已超过保留天数；取不到创建时间的一律跳过（宁可留，不可误删）
 *
 * 退出码：0 = 正常（含无需清理）；1 = 连接/执行失败
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$options = getopt('', ['days::', 'execute', 'keep::', 'prefix::', 'help']);
if (isset($options['help'])) {
    echo "用法: php scripts/cleanup_test_databases.php [--days=30] [--execute] [--keep=db1,db2] [--prefix=shop_test_]\n";
    exit(0);
}

$retentionDays = isset($options['days']) && $options['days'] !== false ? (int)$options['days'] : 30;
$execute = isset($options['execute']);
$prefix = isset($options['prefix']) && is_string($options['prefix']) ? $options['prefix'] : 'shop_test_';
$keepList = [];
if (isset($options['keep']) && is_string($options['keep']) && $options['keep'] !== '') {
    $keepList = array_filter(array_map('trim', explode(',', $options['keep'])));
}
if ($retentionDays < 0) {
    fwrite(STDERR, "ERROR: --days 不能为负数\n");
    exit(1);
}

require dirname(__DIR__) . '/config/db.php'; // 提供 $conn 与 $db_name（业务库名，永远跳过）
require dirname(__DIR__) . '/lib/sql.php';

$appDb = isset($db_name) ? (string)$db_name : '';
$systemDbs = ['information_schema', 'mysql', 'performance_schema', 'sys'];
$logDir = dirname(__DIR__) . '/storage/logs';
if (!is_dir($logDir)) @mkdir($logDir, 0755, true);
$logFile = $logDir . '/db-cleanup.log';
function cleanup_log($logFile, $line) {
    @file_put_contents($logFile, '[' . date('Y-m-d H:i:s') . '] ' . $line . PHP_EOL, FILE_APPEND | LOCK_EX);
}

$namePattern = '/^' . preg_quote($prefix, '/') . '\d{8}_\d{6}_[0-9a-f]{6}(_restore)?$/D';

// 1) 列出候选库
$dbs = [];
$result = $conn->query("SELECT SCHEMA_NAME FROM information_schema.SCHEMATA WHERE SCHEMA_NAME LIKE '" . $conn->real_escape_string($prefix) . "%'");
while ($row = $result->fetch_row()) $dbs[] = $row[0];

// 2) 创建时间（取该库内最早的表创建时间作为近似建库时间）
$createdMap = [];
$createdResult = $conn->query("SELECT TABLE_SCHEMA, MIN(CREATE_TIME) AS created, ROUND(SUM(data_length+index_length)/1024/1024, 2) AS mb
    FROM information_schema.TABLES WHERE TABLE_SCHEMA LIKE '" . $conn->real_escape_string($prefix) . "%'
    GROUP BY TABLE_SCHEMA");
while ($row = $createdResult->fetch_assoc()) {
    $createdMap[$row['TABLE_SCHEMA']] = ['created' => $row['created'], 'mb' => $row['mb']];
}

// 3) 正在被连接使用的库（排除本脚本自己的连接）
$inUse = [];
$selfId = (int)$conn->thread_id;
$pl = $conn->query('SELECT ID, DB FROM information_schema.PROCESSLIST WHERE DB IS NOT NULL');
while ($row = $pl->fetch_assoc()) {
    if ((int)$row['ID'] === $selfId) continue;
    $inUse[$row['DB']] = true;
}

$now = time();
$plan = [];
$skipped = [];
$totalMb = 0.0;
foreach ($dbs as $name) {
    if (in_array($name, $systemDbs, true) || ($appDb !== '' && strcasecmp($name, $appDb) === 0)) {
        $skipped[] = [$name, '业务库/系统库，永不清理'];
        continue;
    }
    if (!preg_match($namePattern, $name)) {
        $skipped[] = [$name, '库名不符合测试库命名规则'];
        continue;
    }
    if (in_array($name, $keepList, true)) {
        $skipped[] = [$name, '在 --keep 保留名单内'];
        continue;
    }
    if (isset($inUse[$name])) {
        $skipped[] = [$name, '当前有连接在使用'];
        continue;
    }
    $created = $createdMap[$name]['created'] ?? null;
    if (!$created) {
        $skipped[] = [$name, '取不到创建时间，跳过（避免误删）'];
        continue;
    }
    $createdTs = strtotime($created);
    if ($createdTs === false) {
        $skipped[] = [$name, '创建时间无法解析'];
        continue;
    }
    $ageDays = (int)floor(($now - $createdTs) / 86400);
    if ($ageDays < $retentionDays) {
        $skipped[] = [$name, sprintf('仅 %d 天，未满 %d 天保留期', $ageDays, $retentionDays)];
        continue;
    }
    $mb = (float)($createdMap[$name]['mb'] ?? 0);
    $totalMb += $mb;
    $plan[] = ['name' => $name, 'created' => $created, 'age' => $ageDays, 'mb' => $mb];
}

printf("测试库清理%s · 保留 %d 天 · 候选 %d 个 · 跳过 %d 个 · 可释放 %.2f MB\n",
    $execute ? '（执行模式）' : '（演练模式，未删除任何库）', $retentionDays, count($plan), count($skipped), $totalMb);
foreach ($plan as $item) {
    printf("  DROP %-42s 创建于 %s（%d 天前，%.2f MB）\n", $item['name'], $item['created'], $item['age'], $item['mb']);
}
if ($skipped) {
    echo "跳过明细：\n";
    foreach ($skipped as $s) printf("  - %-42s %s\n", $s[0], $s[1]);
}

if (!$plan) {
    cleanup_log($logFile, sprintf('dry=%d days=%d candidates=0 skipped=%d', $execute ? 0 : 1, $retentionDays, count($skipped)));
    echo "没有需要清理的测试库。\n";
    exit(0);
}

if (!$execute) {
    cleanup_log($logFile, sprintf('dry=1 days=%d candidates=%d mb=%.2f', $retentionDays, count($plan), $totalMb));
    echo "演练结束：确认无误后加 --execute 执行删除。\n";
    exit(0);
}

$dropped = 0;
$failed = 0;
foreach ($plan as $item) {
    $sql = 'DROP DATABASE IF EXISTS `' . str_replace('`', '``', $item['name']) . '`';
    try {
        if ($conn->query($sql)) {
            $dropped++;
            cleanup_log($logFile, 'dropped=' . $item['name'] . ' age=' . $item['age'] . 'd mb=' . $item['mb']);
        } else {
            $failed++;
            cleanup_log($logFile, 'failed=' . $item['name'] . ' error=' . $conn->error);
        }
    } catch (Throwable $e) {
        $failed++;
        cleanup_log($logFile, 'failed=' . $item['name'] . ' error=' . $e->getMessage());
    }
}
printf("清理完成：成功 %d 个，失败 %d 个，释放约 %.2f MB。日志：%s\n", $dropped, $failed, $totalMb, $logFile);
cleanup_log($logFile, sprintf('summary dropped=%d failed=%d mb=%.2f', $dropped, $failed, $totalMb));
exit($failed > 0 ? 1 : 0);
