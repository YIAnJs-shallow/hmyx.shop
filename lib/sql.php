<?php
// SQL 原语（自 lib/shop.php 拆出，逻辑逐字未改）



function query($sql, $params = []) {
    global $conn;
    $start = microtime(true);
    $stmt = $conn->prepare($sql);
    if ($params) {
        $types = '';
        foreach ($params as $p) $types .= is_int($p) ? 'i' : 's';
        $stmt->bind_param($types, ...$params);
    }
    $stmt->execute();
    $elapsed = (microtime(true) - $start) * 1000;
    if ($elapsed >= 500 && function_exists('log_warn')) {
        log_warn('slow_sql', ['sql' => mb_substr($sql, 0, 200), 'ms' => (int)$elapsed]);
    }
    return $stmt;
}


function rows($sql, $params = []) { return query($sql, $params)->get_result()->fetch_all(MYSQLI_ASSOC); }


function one($sql, $params = []) { return query($sql, $params)->get_result()->fetch_assoc(); }
