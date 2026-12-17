<?php
// 站点设置：site_settings 键值表（k/v）。
// 设计要点：
//   1) 首次调用自动建表（CREATE TABLE IF NOT EXISTS），无需手工执行 SQL；
//   2) 键缺失时回落到 settings_defaults() 里的代码默认值，所以即使表是空的，站点也照常运行；
//   3) 每个请求只查一次表（进程内缓存），避免同一页面多次调用产生重复查询。
require_once __DIR__ . '/shop.php';

function settings_defaults() {
    return [
        // 键                => 默认值
        'site_name'          => '惠蒙优选',
        'site_slogan'        => '好货精选',
        'footer_text'        => '惠蒙优选 · 精选好物，安心选购',
        'support_email'      => 'support@huimeng.example',
        'support_phone'      => '400-000-0000',
        'service_hours'      => '周一至周日 9:00-21:00',
    ];
}

// 表就绪状态 + 数据缓存（同一请求内只做一次）
$GLOBALS['__site_settings_cache'] = null;
$GLOBALS['__site_settings_ready'] = null;

function settings_table_ready() {
    if ($GLOBALS['__site_settings_ready'] !== null) return $GLOBALS['__site_settings_ready'];
    try {
        query('CREATE TABLE IF NOT EXISTS site_settings (
            k VARCHAR(60) NOT NULL PRIMARY KEY,
            v TEXT NULL,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
        $GLOBALS['__site_settings_ready'] = true;
    } catch (Throwable $e) {
        error_log('site_settings 初始化失败: ' . $e->getMessage());
        $GLOBALS['__site_settings_ready'] = false;
    }
    return $GLOBALS['__site_settings_ready'];
}

function settings_all() {
    if ($GLOBALS['__site_settings_cache'] !== null) return $GLOBALS['__site_settings_cache'];
    $all = settings_defaults();
    if (settings_table_ready()) {
        try {
            foreach (rows('SELECT k, v FROM site_settings') as $row) {
                if (array_key_exists($row['k'], $all)) $all[$row['k']] = (string)$row['v'];
            }
        } catch (Throwable $e) {
            error_log('site_settings 读取失败: ' . $e->getMessage());
        }
    }
    $GLOBALS['__site_settings_cache'] = $all;
    return $all;
}

function setting($key, $default = null) {
    $all = settings_all();
    if (array_key_exists($key, $all)) return $all[$key];
    return $default === null ? '' : $default;
}

// 批量保存（仅允许 settings_defaults() 中声明过的键，避免被写入任意键）
function setting_save(array $pairs) {
    if (!settings_table_ready()) throw new DomainException('设置表不可用，请检查数据库权限');
    $allowed = settings_defaults();
    $saved = 0;
    foreach ($pairs as $k => $v) {
        if (!array_key_exists($k, $allowed)) continue;
        $v = is_string($v) ? trim($v) : (string)$v;
        if (mb_strlen($v) > 500) throw new DomainException('「' . $k . '」内容过长（上限 500 字）');
        query('INSERT INTO site_settings (k, v) VALUES (?, ?) ON DUPLICATE KEY UPDATE v = VALUES(v)', [$k, $v]);
        $saved++;
    }
    $GLOBALS['__site_settings_cache'] = null; // 让同一请求内的后续读取拿到新值
    return $saved;
}
