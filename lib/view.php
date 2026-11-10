<?php
// 轻量 PHP 模板层：原生 PHP 语法，零依赖，防目录穿越

function view_render($template, array $vars = []) {
    $viewsDir = __DIR__ . '/../views';
    $file = $viewsDir . '/' . $template . '.php';
    $realFile = realpath($file);
    $realViewsDir = realpath($viewsDir);

    if ($realFile === false || strpos($realFile, $realViewsDir) !== 0) {
        throw new RuntimeException('模板不存在或路径非法: ' . $template);
    }

    extract($vars, EXTR_SKIP);
    ob_start();
    include $realFile;
    return ob_get_clean();
}

function view_escape($value) {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}
