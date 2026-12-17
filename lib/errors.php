<?php
// ===== 统一错误页与全局兜底（2026-12-17 P2-3）=====
// 目标：任何 404 / 403 / 500 都给出同一套「深空极光」样式的友好页面，而不是 Apache 默认页或半截 PHP 白屏。
// 约束：本文件不依赖数据库、不依赖会话（DB 挂了也要能出页）；CLI（测试套件）下全部跳过。
if (!defined('ERROR_PAGE_SKIP')) define('ERROR_PAGE_SKIP', false);

// 当前请求属于后台还是前台：决定 CSS 相对路径与「返回」按钮指向
if (!function_exists('error_page_scope')) {
    function error_page_scope() {
        $script = (string)($_SERVER['SCRIPT_NAME'] ?? '');
        $redirect = (string)($_SERVER['REDIRECT_URL'] ?? '');
        if (strpos($script, '/admin/') !== false || strpos($redirect, '/admin/') !== false) return 'admin';
        return 'site';
    }
}

if (!function_exists('error_page_copy')) {
    // 状态码 → 标题 / 说明 / 建议动作（文案统一在这里维护）
    function error_page_copy($code) {
        switch ((int)$code) {
            case 403:
                return ['无访问权限', '这个操作需要更高的权限，或者页面已经失效。', '如果确认自己应该有权限，请联系超级管理员分配对应权限。'];
            case 404:
                return ['页面不存在', '要访问的地址可能已被删除、改名，或者链接本身写错了。', '可以回首页重新找入口，或检查地址栏里的路径。'];
            case 503:
                return ['服务暂时不可用', '后台依赖的服务正在重启或维护中。', '稍等几十秒再刷新即可；若长时间不恢复，检查 MySQL 服务是否在运行。'];
            default:
                return ['服务器开小差了', '这一步没有执行完，页面无法继续加载。', '刷新重试通常就能恢复；反复出现时请把时间点告诉管理员，便于查错误日志。'];
        }
    }
}

if (!function_exists('error_page_html')) {
    // 生成整页 HTML：$code 决定文案，$override 可覆盖说明（如「数据库未连接」）
    function error_page_html($code, $override = '') {
        $code = (int)$code;
        $scope = error_page_scope();
        $base = $scope === 'admin' ? '../' : '';
        list($title, $message, $hint) = error_page_copy($code);
        if ($override !== '') $message = $override;
        $homeUrl = $scope === 'admin' ? 'index.php' : 'index.php';
        $homeLabel = $scope === 'admin' ? '返回后台首页' : '返回商城首页';
        $codeText = $code > 0 ? (string)$code : 'ERR';
        $safe = function ($s) {
            return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
        };
        return '<!DOCTYPE html><html lang="zh-CN" class="sky-root"><head><meta charset="UTF-8">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1.0">'
            . '<title>' . $safe($title) . ' - 惠蒙优选</title>'
            . '<link rel="stylesheet" href="' . $base . 'css/style.css">'
            . '<link rel="stylesheet" href="' . $base . 'css/sky-theme.css?v=26">'
            . '</head><body class="sky-bg err-page">'
            . '<canvas id="sky-canvas" data-density="low" aria-hidden="true"></canvas>'
            . '<main class="err-card" role="main">'
            . '<div class="err-code">' . $safe($codeText) . '</div>'
            . '<h1 class="err-title">' . $safe($title) . '</h1>'
            . '<p class="err-msg">' . $safe($message) . '</p>'
            . '<p class="err-hint">' . $safe($hint) . '</p>'
            . '<div class="err-actions">'
            . '<a class="err-btn err-btn--primary" href="' . $safe($homeUrl) . '">' . $safe($homeLabel) . '</a>'
            . '<a class="err-btn" href="javascript:history.length>1?history.back():location.href=\'' . $safe($homeUrl) . '\'">返回上一页</a>'
            . '</div></main>'
            . '<script src="' . $base . 'js/sky.js?v=10" defer></script>'
            . '</body></html>';
    }
}

if (!function_exists('error_page_render')) {
    // 直接输出错误页并终止；AJAX（要 JSON）时改回 JSON，避免前端解析 HTML 失败
    function error_page_render($code, $override = '', $exit = true) {
        if (PHP_SAPI === 'cli') return;
        $code = (int)$code;
        $wantsJson = (($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') !== '')
            || stripos((string)($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json') !== false;
        if (!headers_sent()) {
            http_response_code($code > 0 ? $code : 500);
            if ($wantsJson) {
                header('Content-Type: application/json; charset=utf-8');
                echo json_encode(['success' => false, 'code' => $code, 'message' => error_page_copy($code)[1]], JSON_UNESCAPED_UNICODE);
                if ($exit) exit;
                return;
            }
            header('Content-Type: text/html; charset=utf-8');
        }
        echo error_page_html($code, $override);
        if ($exit) exit;
    }
}

if (!function_exists('error_log_exception')) {
    // 统一记录到 PHP 错误日志（含请求路径、管理员/用户标识），不把堆栈暴露给页面
    function error_log_exception($e, $kind = 'exception') {
        $who = '';
        if (isset($_SESSION['admin']['id'])) $who = 'admin#' . (int)$_SESSION['admin']['id'];
        elseif (isset($_SESSION['user_id'])) $who = 'user#' . (int)$_SESSION['user_id'];
        error_log(sprintf('[%s] %s %s %s: %s in %s:%d %s',
            date('Y-m-d H:i:s'),
            $kind,
            (string)($_SERVER['REQUEST_METHOD'] ?? '-'),
            (string)($_SERVER['REQUEST_URI'] ?? '-'),
            $e instanceof Throwable ? $e->getMessage() : (string)$e,
            $e instanceof Throwable ? $e->getFile() : '-',
            $e instanceof Throwable ? $e->getLine() : 0,
            $who
        ));
    }
}

if (!function_exists('error_register_handlers')) {
    // 注册全局兜底：未捕获异常 → 500 页；致命错误（内存/语法/编译级）→ 关闭阶段补一张 500 页
    function error_register_handlers() {
        if (PHP_SAPI === 'cli' || ERROR_PAGE_SKIP) return;
        if (!defined('ERROR_HANDLERS_REGISTERED')) {
            define('ERROR_HANDLERS_REGISTERED', true);
            set_exception_handler(function ($e) {
                error_log_exception($e, 'uncaught');
                // 业务异常（DomainException）本应被页面自己 catch；漏到这里仍按 500 处理，但把原因显给用户
                $override = $e instanceof DomainException ? (string)$e->getMessage() : '';
                error_page_render(500, $override);
            });
            register_shutdown_function(function () {
                $err = error_get_last();
                if (!$err) return;
                $fatalTypes = [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR];
                if (!in_array($err['type'], $fatalTypes, true)) return;
                error_log(sprintf('[%s] fatal %s:%d %s', date('Y-m-d H:i:s'), $err['file'], $err['line'], $err['message']));
                // 已经输出过正常内容（例如下载流）就不再插入错误页，避免污染响应体
                if (headers_sent() && ob_get_length() > 0) return;
                error_page_render(500, '服务处理这一步时出错了，已记录到错误日志。', false);
            });
        }
    }
}
