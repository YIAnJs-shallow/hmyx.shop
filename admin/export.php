<?php
// 数据导出（CSV）：订单 / 商品 / 用户 / 审计日志
// 约定：
//   1) 导出内容与列表页当前筛选保持一致（status / q / action / from / to）；
//   2) 每次导出都写一条审计日志（含类型、条数、筛选条件）；
//   3) 输出带 UTF-8 BOM，Excel 直接双击打开不乱码。
require __DIR__ . '/inc/auth.php';
require_once __DIR__ . '/inc/forms.php';

$type = (string)($_GET['type'] ?? '');
$allowed = [
    'orders'  => 'order.view',
    'products'=> 'product.view',
    'users'   => 'user.view',
    'audit'   => 'audit.view',
];
if (!isset($allowed[$type])) {
    http_response_code(400);
    exit('不支持的导出类型。');
}
require_permission($allowed[$type]);

$filters = [];
$rows = [];
$header = [];

switch ($type) {
    case 'orders':
        $states = ['all' => '全部订单', 'pending' => '待付款', 'paid' => '待发货', 'shipped' => '已发货', 'completed' => '已完成', 'cancelled' => '已取消'];
        $status = (string)($_GET['status'] ?? 'paid');
        if (!isset($states[$status])) $status = 'paid';
        $where = '1=1';
        $params = [];
        if ($status !== 'all') { $where .= ' AND o.status=?'; $params[] = $status; }
        $filters = ['状态' => $states[$status]];
        $statusText = ['pending' => '待付款', 'paid' => '待发货', 'shipped' => '已发货', 'completed' => '已完成', 'cancelled' => '已取消'];
        $rows = rows('SELECT o.id, o.order_no, o.created_at, o.status, o.payment_method, o.total_amount, o.discount_amount,
                             o.member_discount_cents, o.points_discount_cents, o.paid_cents, o.receiver_name, o.receiver_phone,
                             o.receiver_address, o.shipped_at, o.completed_at, u.username
                      FROM orders o LEFT JOIN users u ON u.id = o.user_id
                      WHERE ' . $where . ' ORDER BY o.id DESC LIMIT 50000', $params);
        $header = ['订单ID', '订单号', '下单时间', '状态', '支付方式', '订单金额(元)', '优惠(元)', '会员折扣(元)', '积分抵扣(元)', '实付(元)', '收货人', '电话', '收货地址', '发货时间', '完成时间', '下单用户'];
        $out = [];
        foreach ($rows as $r) {
            $out[] = [
                $r['id'], $r['order_no'], $r['created_at'], $statusText[$r['status']] ?? $r['status'], $r['payment_method'],
                number_format((float)$r['total_amount'], 2, '.', ''),
                number_format((float)$r['discount_amount'], 2, '.', ''),
                number_format(((int)$r['member_discount_cents']) / 100, 2, '.', ''),
                number_format(((int)$r['points_discount_cents']) / 100, 2, '.', ''),
                number_format(((int)$r['paid_cents']) / 100, 2, '.', ''),
                $r['receiver_name'], $r['receiver_phone'], $r['receiver_address'], $r['shipped_at'], $r['completed_at'], $r['username'],
            ];
        }
        $rows = $out;
        break;

    case 'products':
        $q = trim((string)($_GET['q'] ?? ''));
        $where = '1=1';
        $params = [];
        if ($q !== '') { $qLike = like_contains($q); $where .= ' AND (p.title LIKE ? OR p.brand LIKE ?)'; $params[] = $qLike; $params[] = $qLike; }
        $filters = $q === '' ? [] : ['关键词' => $q];
        $rows = rows('SELECT p.id, p.title, p.brand, p.price, p.stock, p.status, p.audit_status, p.created_at, c.category_name, s.shop_name
                      FROM products p
                      LEFT JOIN categories c ON c.id = p.category_id
                      LEFT JOIN shops s ON s.id = p.shop_id
                      WHERE ' . $where . ' ORDER BY p.id DESC LIMIT 50000', $params);
        $header = ['商品ID', '商品名称', '品牌', '分类', '店铺', '价格(元)', '库存', '上下架', '审核状态', '创建时间'];
        $out = [];
        foreach ($rows as $r) {
            $out[] = [
                $r['id'], $r['title'], $r['brand'], $r['category_name'], $r['shop_name'],
                number_format((float)$r['price'], 2, '.', ''), $r['stock'],
                ((int)$r['status'] === 1 ? '上架' : '下架'),
                $r['audit_status'], $r['created_at'],
            ];
        }
        $rows = $out;
        break;

    case 'users':
        $q = trim((string)($_GET['q'] ?? ''));
        $where = '1=1';
        $params = [];
        if ($q !== '') { $qLike = like_contains($q); $where .= ' AND (u.username LIKE ? OR u.email LIKE ?)'; $params[] = $qLike; $params[] = $qLike; }
        $filters = $q === '' ? [] : ['关键词' => $q];
        $rows = rows('SELECT u.id, u.username, u.email, u.phone, u.role, u.points, u.created_at,
                             (SELECT COUNT(*) FROM orders o WHERE o.user_id = u.id) AS order_count,
                             (SELECT COALESCE(SUM(o.paid_cents),0) FROM orders o WHERE o.user_id = u.id) AS paid_cents
                      FROM users u WHERE ' . $where . ' ORDER BY u.id DESC LIMIT 50000', $params);
        $header = ['用户ID', '用户名', '邮箱', '手机号', '身份', '积分', '注册时间', '订单数', '累计实付(元)'];
        $roleText = ['user' => '买家', 'merchant' => '商户', 'admin' => '管理员'];
        $out = [];
        foreach ($rows as $r) {
            $out[] = [
                $r['id'], $r['username'], $r['email'], $r['phone'], $roleText[$r['role']] ?? $r['role'], $r['points'], $r['created_at'],
                $r['order_count'], number_format(((int)$r['paid_cents']) / 100, 2, '.', ''),
            ];
        }
        $rows = $out;
        break;

    case 'audit':
        $where = '1=1';
        $params = [];
        if (!is_super_admin()) { $where .= ' AND admin_id=?'; $params[] = (int)$_SESSION['admin']['id']; }
        $action = trim((string)($_GET['action'] ?? ''));
        if ($action !== '') { $where .= ' AND action=?'; $params[] = $action; $filters['操作标识'] = $action; }
        foreach (['from' => '>=', 'to' => '<='] as $key => $op) {
            $date = (string)($_GET[$key] ?? '');
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date)) {
                $where .= ' AND created_at ' . $op . ' ?';
                $params[] = $date . ($key === 'from' ? ' 00:00:00' : ' 23:59:59');
                $filters[$key === 'from' ? '起始日期' : '结束日期'] = $date;
            }
        }
        if (!is_super_admin()) $filters['范围'] = '仅本人操作';
        $rows = rows('SELECT id, created_at, username, action, target_type, target_id, status, ip, detail
                      FROM admin_audit_logs WHERE ' . $where . ' ORDER BY id DESC LIMIT 50000', $params);
        $header = ['日志ID', '时间', '管理员', '操作', '对象类型', '对象ID', '结果', 'IP', '详情'];
        $out = [];
        foreach ($rows as $r) $out[] = [$r['id'], $r['created_at'], $r['username'], $r['action'], $r['target_type'], $r['target_id'], $r['status'], $r['ip'], $r['detail']];
        $rows = $out;
        break;
}

$fileLabel = ['orders' => '订单', 'products' => '商品', 'users' => '用户', 'audit' => '审计日志'][$type];
$fileName = 'huimeng-' . $type . '-' . date('Ymd-His') . '.csv';

audit_log('data.export', $type, '', ['rows' => count($rows), 'filters' => $filters], 'success');

if (!headers_sent()) {
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . $fileName . '"');
    header('Pragma: no-cache');
    header('Expires: 0');
}

$fh = fopen('php://output', 'w');
fwrite($fh, "\xEF\xBB\xBF"); // UTF-8 BOM，Excel 打开不乱码
fputcsv($fh, $header);
foreach ($rows as $line) fputcsv($fh, array_map(static function ($v) { return $v === null ? '' : (string)$v; }, $line));
fclose($fh);
exit;
