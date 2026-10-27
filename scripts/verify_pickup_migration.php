<?php
// 自提点迁移只读核验：不执行任何 DDL/DML，供正式迁移前后及权限最小化复核使用
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__.'/../lib/shop.php';

$columns = rows("SELECT COLUMN_NAME,COLUMN_TYPE,IS_NULLABLE,COLUMN_DEFAULT FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='user_addresses' AND COLUMN_NAME IN ('addr_type','pickup_point')");
$definitions = [];
foreach ($columns as $column) $definitions[$column['COLUMN_NAME']] = $column;
$addressCount = (int)one('SELECT COUNT(*) AS n FROM user_addresses')['n'];
$count = count($definitions);
$valid = $count === 0;
if ($count === 2) {
    $valid = isset($definitions['addr_type'], $definitions['pickup_point'])
        && $definitions['addr_type']['COLUMN_TYPE'] === "enum('home','pickup')"
        && $definitions['addr_type']['IS_NULLABLE'] === 'NO'
        && $definitions['addr_type']['COLUMN_DEFAULT'] === 'home'
        && $definitions['pickup_point']['COLUMN_TYPE'] === 'varchar(60)'
        && $definitions['pickup_point']['IS_NULLABLE'] === 'NO'
        && $definitions['pickup_point']['COLUMN_DEFAULT'] === '';
}
$databaseName = one('SELECT DATABASE() AS db')['db'];
echo 'database='.$databaseName.PHP_EOL;
echo 'pickup_columns='.$count.'/2'.PHP_EOL;
echo 'address_rows='.$addressCount.PHP_EOL;
if ($count === 2) {
    $legacyHome = (int)one("SELECT COUNT(*) AS n FROM user_addresses WHERE addr_type='home' AND pickup_point=''")['n'];
    echo 'home_with_empty_pickup='.$legacyHome.PHP_EOL;
    echo 'definitions_valid='.($valid ? 'yes' : 'no').PHP_EOL;
}
if ($count !== 0 && $count !== 2) fwrite(STDERR, "Partial migration detected\n");
exit($valid ? 0 : 1);
