<?php
// 数据库备份 / 恢复（mysqldump + mysql 客户端）
// 说明：
//   1) 备份文件落在 storage/backups/（该目录用 .htaccess 禁直连，只能通过后台页面下载）；
//   2) 连接参数从 config/db.php 同一份私有配置读取（优先环境变量），密码写进临时 defaults-extra-file，
//      避免出现在命令行参数里被其他进程看到；
//   3) 恢复会先自动生成一份 safety-before-restore-*.sql，出问题还能退回去。
require_once __DIR__ . '/shop.php';

function backup_dir() {
    $dir = dirname(__DIR__) . '/storage/backups';
    if (!is_dir($dir)) @mkdir($dir, 0775, true);
    if (is_dir($dir) && !is_file($dir . '/.htaccess')) {
        @file_put_contents($dir . '/.htaccess', "Require all denied\nDeny from all\n");
    }
    return $dir;
}

// 优先用与服务器同版本的 MySQL 客户端（8.0.30），找不到再退回 phpstudy 自带的 8.0.12
function backup_bin($name) {
    $candidates = [
        'C:/Program Files/MySQL/MySQL Server 8.0/bin/' . $name . '.exe',
        'E:/e2/phpstudy/phpstudy_pro/Extensions/MySQL8.0.12/bin/' . $name . '.exe',
        'D:/phpstudy_pro/Extensions/MySQL8.0.12/bin/' . $name . '.exe',
    ];
    foreach ($candidates as $path) {
        if (is_file($path)) return $path;
    }
    return $name; // 退化到 PATH
}

function backup_connection_params() {
    $projectRoot = dirname(__DIR__);
    $localPath = dirname(dirname($projectRoot)) . '/private/' . basename($projectRoot) . '/database.local.php';
    $local = is_file($localPath) ? require $localPath : [];
    return [
        'host' => getenv('DB_HOST') ?: ($local['host'] ?? '127.0.0.1'),
        'port' => (int)(getenv('DB_PORT') ?: ($local['port'] ?? 3306)),
        'user' => getenv('DB_USER') ?: ($local['user'] ?? 'root'),
        'pass' => getenv('DB_PASSWORD') !== false ? getenv('DB_PASSWORD') : ($local['password'] ?? ''),
        'db'   => getenv('DB_NAME') ?: ($local['database'] ?? 'my_web_db'),
    ];
}

function backup_write_option_file(array $p) {
    $path = tempnam(sys_get_temp_dir(), 'hmyy');
    $content = "[client]\nuser=" . $p['user'] . "\npassword=\"" . str_replace('"', '\"', $p['pass']) . "\"\nhost=" . $p['host'] . "\nport=" . $p['port'] . "\ndefault-character-set=utf8mb4\n";
    file_put_contents($path, $content);
    @chmod($path, 0600);
    return $path;
}

// 合法备份文件名（防目录穿越）
function backup_safe_name($name) {
    return is_string($name) && preg_match('/^[A-Za-z0-9._-]+\.sql$/D', $name) === 1 && strpos($name, '..') === false;
}

function backup_create($prefix = 'backup') {
    $p = backup_connection_params();
    $dir = backup_dir();
    $name = $prefix . '-' . date('Ymd-His') . '.sql';
    $target = $dir . '/' . $name;
    $errFile = $dir . '/.last-error.log';
    $cnf = backup_write_option_file($p);
    $cmd = '"' . backup_bin('mysqldump') . '" --defaults-extra-file="' . $cnf . '"'
        . ' --single-transaction --quick --skip-lock-tables --routines --triggers --hex-blob'
        . ' ' . escapeshellarg($p['db'])
        . ' > ' . escapeshellarg($target) . ' 2> ' . escapeshellarg($errFile);
    $output = [];
    $code = 0;
    exec($cmd, $output, $code);
    @unlink($cnf);

    clearstatcache(true, $target);
    $size = is_file($target) ? (int)filesize($target) : 0;
    $err = is_file($errFile) ? trim((string)file_get_contents($errFile)) : '';

    if ($code !== 0 || $size < 1024) {
        @unlink($target);
        $msg = $err !== '' ? $err : ('mysqldump 退出码 ' . $code);
        throw new RuntimeException('备份失败：' . mb_substr($msg, 0, 300));
    }
    return ['name' => $name, 'path' => $target, 'size' => $size];
}

function backup_restore($path, $dbName = null) {
    if (!is_file($path)) throw new RuntimeException('备份文件不存在');
    $p = backup_connection_params();
    if ($dbName) $p['db'] = $dbName;
    $errFile = dirname($path) . '/.last-error.log';
    $cnf = backup_write_option_file($p);
    $cmd = '"' . backup_bin('mysql') . '" --defaults-extra-file="' . $cnf . '"'
        . ' --default-character-set=utf8mb4 ' . escapeshellarg($p['db'])
        . ' < ' . escapeshellarg($path) . ' 2> ' . escapeshellarg($errFile);
    $output = [];
    $code = 0;
    exec($cmd, $output, $code);
    @unlink($cnf);
    $err = is_file($errFile) ? trim((string)file_get_contents($errFile)) : '';
    if ($code !== 0) {
        throw new RuntimeException('恢复失败：' . mb_substr($err !== '' ? $err : ('mysql 退出码 ' . $code), 0, 300));
    }
    return true;
}

function backup_files() {
    $dir = backup_dir();
    $list = [];
    foreach ((array)glob($dir . '/*.sql') as $path) {
        $list[] = [
            'name' => basename($path),
            'size' => (int)filesize($path),
            'time' => date('Y-m-d H:i:s', (int)filemtime($path)),
            'restorable' => strpos(basename($path), 'backup-') === 0,
        ];
    }
    usort($list, static function ($a, $b) { return strcmp($b['name'], $a['name']); });
    return $list;
}

function backup_human_size($bytes) {
    if ($bytes >= 1048576) return number_format($bytes / 1048576, 2) . ' MB';
    if ($bytes >= 1024) return number_format($bytes / 1024, 1) . ' KB';
    return $bytes . ' B';
}
