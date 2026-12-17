<?php
require_once __DIR__ . '/auth.php'; // 直接访问本文件时也走 IP 白名单等入口守卫
// 函数全部加 function_exists 守卫：测试套件会在同一进程里多次 include 后台页面，require 重复加载不应致命
if (!function_exists('admin_form')) {
    function admin_form($action, $id, $label, $extra = '') {
        return '<form method="post" class="inline">'.csrf_field().'<input type="hidden" name="id" value="'.(int)$id.'">'.$extra.'<button name="action" value="'.h($action).'">'.h($label).'</button></form>';
    }
}
if (!function_exists('admin_transaction')) {
    function admin_transaction($fn) {
        global $conn;
        $conn->begin_transaction();
        try { $fn(); $conn->commit(); $_SESSION['admin_notice']='操作成功'; }
        catch (Throwable $e) { $conn->rollback(); audit_log('operation.failed', '', '', ['reason'=>$e instanceof DomainException ? $e->getMessage() : 'database_error'], 'failure'); if (!($e instanceof DomainException)) error_log($e); $_SESSION['admin_notice']=$e instanceof DomainException ? $e->getMessage() : '操作未完成，请重试'; }
    }
}
if (!function_exists('admin_pagination')) {
    function admin_pagination($page, $count) {
        echo '<nav class="tabs">';
        foreach (['上一页'=>$page-1,'下一页'=>$page+1] as $label=>$number) if ($number>0 && ($number-1)*20<$count) echo '<a href="?'.h(http_build_query(array_merge($_GET,['page'=>$number]))).'">'.$label.'</a> ';
        echo '第 '.(int)$page.' 页 · 共 '.(int)$count.' 条</nav>';
    }
}

/**
 * 统一空态组件：列表无数据时代替“表格里一行暂无数据”的写法，直接输出
 * @param string $title 主文案，例如“还没有待处理的退款申请”
 * @param string $hint  补充说明（可空）
 * @param string $href  可选的操作链接地址
 * @param string $label 链接文案（配合 $href 使用）
 */
if (!function_exists('admin_empty_state')) {
    function admin_empty_state($title, $hint = '', $href = '', $label = '') {
        echo '<div class="admin-empty" role="status"><div class="admin-empty__icon" aria-hidden="true">◌</div>'
            . '<div class="admin-empty__title">' . h($title) . '</div>';
        if ($hint !== '') echo '<div class="admin-empty__hint">' . h($hint) . '</div>';
        if ($href !== '' && $label !== '') echo '<a class="admin-empty__link" href="' . h($href) . '">' . h($label) . '</a>';
        echo '</div>';
    }
}
