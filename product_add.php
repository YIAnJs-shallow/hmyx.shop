<?php
require_once __DIR__ . '/lib/security.php';

require_once 'config/db.php';

require_once __DIR__ . '/lib/shop.php';

require_once __DIR__ . '/lib/risk_check.php';
if (($_SESSION['role'] ?? '') === 'admin') { header('Location: admin/login.php', true, 303); exit; }
$db = isset($pdo) ? $pdo : (isset($conn) ? $conn : null);

if (!$db) {
    die("<div style='text-align:center; padding:50px;'>未检测到数据库连接对象</div>");
}

if (!isset($_SESSION['user_id'])) {
    login_redirect(current_page_url());
}

$user_id = $_SESSION['user_id'];
$role = $_SESSION['role'] ?? 'user';

// ==================== 1. 身份分流：管理员 或 商户 才可发布商品 ====================
$is_admin = ($role === 'admin');
$shop = null;

if (!$is_admin) {
    // 非管理员则必须是商户（存在店铺记录）
    if ($db instanceof PDO) {
        $stmt = $db->prepare("SELECT * FROM shops WHERE user_id = ? LIMIT 1");
        $stmt->execute([$user_id]);
        $shop = $stmt->fetch(PDO::FETCH_ASSOC);
    } elseif ($db instanceof mysqli) {
        $stmt = $db->prepare("SELECT * FROM shops WHERE user_id = ? LIMIT 1");
        if ($stmt) {
            $stmt->bind_param("i", $user_id);
            $stmt->execute();
            $res = $stmt->get_result();
            $shop = $res ? $res->fetch_assoc() : null;
        }
    }
    if (!$shop || $role !== 'merchant' || (int)$shop['status'] !== 1) {
        echo "<script>alert('请先申请成为入驻商户后再发布商品'); location.href='shop_manage.php';</script>";
        exit();
    }
}

// 管理员发布的商品 shop_id 为 NULL（平台自营）；商户发布的绑定本店
$shop_id = $shop ? intval($shop['id']) : null;

// ==================== 2. 查询分类（顶级 + 二级树状） ====================
$categories = [];
try {
    $cat_sql = "SELECT c1.id AS main_id, c1.category_name AS main_name,
                       c2.id AS sub_id, c2.category_name AS sub_name
                FROM categories c1
                LEFT JOIN categories c2 ON c2.parent_id = c1.id
                WHERE c1.parent_id = 0
                ORDER BY c1.sort_order ASC, c1.id ASC, c2.id ASC";
    if ($db instanceof PDO) {
        $rows = $db->query($cat_sql)->fetchAll(PDO::FETCH_ASSOC);
    } elseif ($db instanceof mysqli) {
        $res = $db->query($cat_sql);
        $rows = $res ? $res->fetch_all(MYSQLI_ASSOC) : [];
    } else {
        $rows = [];
    }
    foreach ($rows as $row) {
        $m_id = $row['main_id'];
        if (!isset($categories[$m_id])) {
            $categories[$m_id] = ['name' => $row['main_name'], 'subs' => []];
        }
        if (!empty($row['sub_id'])) {
            $categories[$m_id]['subs'][] = ['id' => $row['sub_id'], 'name' => $row['sub_name']];
        }
    }
} catch (Exception $e) {}

$msg = '';
$msg_type = 'success';
$back_url = $is_admin ? 'admin.php' : 'product_list.php';

// ==================== 3. 处理表单提交 ====================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $title = trim($_POST['title'] ?? '');
    $brand = mb_substr(canonical_brand($_POST['brand'] ?? ''), 0, 50);
    $material = mb_substr(trim($_POST['material'] ?? ''), 0, 50);
    $category_id = intval($_POST['category_id'] ?? 0);
    $price = floatval($_POST['price'] ?? 0);
    $stock = intval($_POST['stock'] ?? 0);
    $detail = trim($_POST['detail'] ?? '');
    $status = (($_POST['submit_action'] ?? 'publish') === 'draft') ? 0 : 1;
    $image_url = '';

    // 未选分类则置 NULL 以满足外键约束
    $category_id_val = ($category_id > 0) ? $category_id : null;

    // PHP7.3 mysqlnd 下 bind_param 混合 NULL 会破坏 'd' 类型参数，价格改用字符串绑定
    $price_str = number_format($price, 2, '.', '');

    // 限时特价与限购：解析并校验（特价<原价、结束>开始、三者须同时填写）
    $flash_cents = null; $flash_start = null; $flash_end = null; $limit_per_user = 0;
    try {
        list($flash_cents, $flash_start, $flash_end, $limit_per_user) = parse_flash_fields((int)round($price * 100), $_POST);
    } catch (DomainException $e) {
        $msg = $e->getMessage(); $msg_type = 'error';
    }

    // 解析规格行：整行留空则忽略（沿用默认规格），只要填写就必须完整（名称/价格/库存）
    $sku_rows = [];
    $sku_invalid = false;
    $sku_names = $_POST['sku_name'] ?? [];
    foreach ($sku_names as $i => $raw_name) {
        $name = trim((string)$raw_name);
        $price_raw = (string)($_POST['sku_price'][$i] ?? '');
        $stock_raw = (string)($_POST['sku_stock'][$i] ?? '');
        if ($name === '' && $price_raw === '' && $stock_raw === '') continue;
        if ($name === '' || mb_strlen($name) > 100 || !preg_match('/^\d+(?:\.\d{1,2})?$/D', $price_raw) || (float)$price_raw <= 0 || !preg_match('/^\d+$/D', $stock_raw)) {
            $sku_invalid = true; break;
        }
        // 规格图（可选）：未上传或上传失败均存 NULL，展示时回退商品主图
        $sku_image = null;
        if (isset($_FILES['sku_image']) && ($_FILES['sku_image']['error'][$i] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            try {
                $sku_image = save_image_upload([
                    'error' => $_FILES['sku_image']['error'][$i],
                    'size' => $_FILES['sku_image']['size'][$i],
                    'tmp_name' => $_FILES['sku_image']['tmp_name'][$i],
                ]);
            } catch (DomainException $e) { $sku_image = null; }
        }
        $parts = explode('.', $price_raw);
        $sku_rows[] = ['name' => $name, 'price_cents' => (int)$parts[0] * 100 + (int)str_pad($parts[1] ?? '', 2, '0'), 'stock' => (int)$stock_raw, 'image_url' => $sku_image];
    }

    // 开通拼团（仅商户、仅无规格商品）：四字段解析校验，全空表示不开通
    $group_fields = [null, null, null, null];
    if (!$is_admin) {
        try {
            $group_fields = parse_group_buy_fields((int)round($price * 100), $_POST, empty($sku_rows));
        } catch (DomainException $e) {
            $msg = $e->getMessage(); $msg_type = 'error';
        }
    }

    // 处理图片上传
    if (isset($_FILES['image']) && $_FILES['image']['error'] !== UPLOAD_ERR_NO_FILE) {
        try { $image_url = save_image_upload($_FILES['image']); }
        catch (DomainException $e) { $msg = $e->getMessage(); $msg_type = 'error'; }
    }

    // 风控预检（商户提交审核时）：block 拒绝保存并展示原因，warn 由保存成功分支写审核预警备注
    $riskPrecheck = (!$is_admin && $status === 1)
        ? risk_check_product(['title' => $title, 'detail' => $detail, 'price' => $price, 'category_id' => $category_id_val, 'image_url' => $image_url, 'id' => null])
        : null;

    if ($msg_type !== 'error') {
        if ($sku_invalid) {
            $msg = '每个规格行须完整填写名称、大于零的价格（最多两位小数）与非负整数库存！';
            $msg_type = 'error';
        } elseif ($price <= 0 || $price > 99999999.99 || $stock < 0 || $stock > 100000000 || !preg_match('/^\d+(?:\.\d{1,2})?$/D', (string)($_POST['price'] ?? '')) || !preg_match('/^\d+$/D', (string)($_POST['stock'] ?? ''))) {
            $msg = '价格须大于零且最多两位小数，库存须为非负整数！';
            $msg_type = 'error';
        } elseif (empty($title) || mb_strlen($title) > 100) {
            $msg = '请填写商品名称！';
            $msg_type = 'error';
        } elseif ($riskPrecheck !== null && $riskPrecheck['risk_level'] === 'block') {
            $msg = '商品未通过风控预检：' . implode('；', $riskPrecheck['reasons']);
            $msg_type = 'error';
        } else {
            try {
                // 商品与规格同事务写入，避免出现"有商品无规格"的半成品
                if ($db instanceof PDO) $db->beginTransaction(); else $db->begin_transaction();
                // 审核策略：管理员发布直接通过；商家发布需管理员审核
                $audit_status = $is_admin ? 'approved' : 'pending';
                if ($db instanceof PDO) {
                    $stmt = $db->prepare("INSERT INTO products (shop_id, title, category_id, price, stock, detail, image_url, status, audit_status, flash_price_cents, flash_start, flash_end, limit_per_user, brand, material) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
                    $stmt->execute([$shop_id, $title, $category_id_val, $price, $stock, $detail, $image_url, $status, $audit_status, $flash_cents, $flash_start, $flash_end, $limit_per_user, $brand, $material]);
                    $ok = $stmt->rowCount() > 0;
                } elseif ($db instanceof mysqli) {
                    $stmt = $db->prepare("INSERT INTO products (shop_id, title, category_id, price, stock, detail, image_url, status, audit_status, flash_price_cents, flash_start, flash_end, limit_per_user, brand, material) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
                    if (!$stmt) throw new Exception('SQL 预处理失败');
                    $stmt->bind_param("isissisisississ", $shop_id, $title, $category_id_val, $price_str, $stock, $detail, $image_url, $status, $audit_status, $flash_cents, $flash_start, $flash_end, $limit_per_user, $brand, $material);
                    $exec_ok = $stmt->execute();
                    $ok = $exec_ok && $stmt->affected_rows > 0;
                    if (!$exec_ok) $mysqli_err = $stmt->error;
                }

                // 预检 warn 需要新商品 id 写预警备注：主表 INSERT 后立即取自增 id（后续规格写入会覆盖 insert_id）
                $newProductId = !empty($ok) ? (int)($db instanceof PDO ? $db->lastInsertId() : (int)$db->insert_id) : 0;

                if (!empty($ok) && $sku_rows) {
                    if ($db instanceof PDO) {
                        $stmt = $db->prepare("INSERT INTO product_skus (product_id, sku_name, price_cents, stock, image_url) VALUES (?, ?, ?, ?, ?)");
                        foreach ($sku_rows as $row) $stmt->execute([$newProductId, $row['name'], $row['price_cents'], $row['stock'], $row['image_url']]);
                    } elseif ($db instanceof mysqli) {
                        $stmt = $db->prepare("INSERT INTO product_skus (product_id, sku_name, price_cents, stock, image_url) VALUES (?, ?, ?, ?, ?)");
                        if (!$stmt) throw new Exception('SQL 预处理失败');
                        $pid = $newProductId; $nm = ''; $pc = 0; $st = 0; $im = null;
                        $stmt->bind_param("isiis", $pid, $nm, $pc, $st, $im);
                        foreach ($sku_rows as $row) { $nm = $row['name']; $pc = $row['price_cents']; $st = $row['stock']; $im = $row['image_url']; $stmt->execute(); }
                        $stmt->close();
                    }
                }

                if (!empty($ok)) {
                    $db->commit();
                    // 拼团活动：上架发布且填写了拼团字段时创建（展示仍受商品在售与审核通过约束）
                    if (!$is_admin && $status === 1 && $group_fields[0] !== null) {
                        group_buy_save($newProductId, $group_fields[0], $group_fields[1], $group_fields[2], $group_fields[3]);
                    }
                    // 风控预警：warn 级别正常保存，原因写入审核日志备注供审核中心展示
                    if ($riskPrecheck !== null && $riskPrecheck['risk_level'] === 'warn') risk_log_warn($newProductId, $riskPrecheck['reasons']);
                    if ($status === 0) {
                        $status_tip = '商品已暂存为草稿！';
                    } elseif ($audit_status === 'pending') {
                        $status_tip = '商品提交成功，请等待管理员审核后自动上架！';
                    } else {
                        $status_tip = '商品发布成功！';
                    }
                    echo "<script>alert('{$status_tip}'); location.href='{$back_url}';</script>";
                    exit();
                } else {
                    if ($db instanceof PDO) $db->rollBack(); else $db->rollback();
                    $msg = '保存失败，请重试' . (isset($mysqli_err) ? '（' . $mysqli_err . '）' : '');
                    $msg_type = 'error';
                }
            } catch (Exception $e) {
                if ($db instanceof PDO) $db->rollBack(); else $db->rollback();
                $msg = '保存失败：' . $e->getMessage();
                $msg_type = 'error';
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="zh-CN" class="sky-root">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>发布新商品</title>
    <link href="assets/vendor/bootstrap5/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="assets/vendor/bootstrap-icons/bootstrap-icons.css">
    <!-- 深空星空皮肤（2026-12-17 与登录页统一背景） -->
    <link rel="stylesheet" href="css/sky-theme.css?v=26">
    <style>
        body { background-color: #f8f9fa; }
        .main-container { max-width: 760px; margin: 20px auto 40px; }
        .card { border: none; border-radius: 12px; box-shadow: 0 4px 12px rgba(0,0,0,0.05); }
    </style>
</head>
<body class="sky-bg">
<canvas id="sky-canvas" data-density="low" aria-hidden="true"></canvas>

<div class="container main-container">
    <!-- 顶部导航 -->
    <div class="d-flex justify-content-between align-items-center mb-3">
        <a href="<?= $back_url ?>" class="btn btn-outline-secondary btn-sm">
            <i class="bi bi-arrow-left"></i> 返回<?= $is_admin ? '商品管理' : '商品列表' ?>
        </a >
        <span class="text-muted small">
            <?= $is_admin ? '平台管理员 · 发布商品' : htmlspecialchars($shop['shop_name']) . ' · 发布新商品' ?>
        </span>
    </div>

    <div class="card p-4">
        <h5 class="fw-bold text-dark mb-4"><i class="bi bi-plus-circle text-success me-2"></i>发布新商品</h5>

        <?php if ($msg): ?>
            <div class="alert alert-<?= $msg_type === 'error' ? 'danger' : 'success' ?> alert-dismissible fade show"><?= htmlspecialchars($msg) ?><button type="button" class="btn-close" data-bs-dismiss="alert"></button></div>
        <?php endif; ?>

        <form action="product_add.php" method="POST" enctype="multipart/form-data"><?php echo csrf_field(); ?>
            <div class="mb-3">
                <label class="form-label fw-bold small">商品名称 <span class="text-danger">*</span></label>
                <input type="text" name="title" class="form-control" placeholder="请输入商品名称" required>
            </div>

            <div class="row g-3 mb-3">
                <div class="col-md-6">
                    <label class="form-label fw-bold small">品牌</label>
                    <input type="text" name="brand" maxlength="50" class="form-control" placeholder="选填，如 云感" list="brand-options">
                    <datalist id="brand-options">
                    <?php foreach (rows("SELECT DISTINCT brand FROM products WHERE brand <> '' ORDER BY brand") as $b): ?>
                        <option value="<?php echo h($b['brand']); ?>">
                    <?php endforeach; ?>
                    </datalist>
                </div>
                <div class="col-md-6">
                    <label class="form-label fw-bold small">材质</label>
                    <input type="text" name="material" maxlength="50" class="form-control" placeholder="选填，如 纯棉">
                </div>
            </div>

            <div class="mb-3">
                <label class="form-label fw-bold small">所属分类</label>
                <select name="category_id" class="form-select">
                    <option value="">-- 请选择商品所属分类（可不选）--</option>
                    <?php foreach ($categories as $main_cat): ?>
                        <optgroup label="【<?= htmlspecialchars($main_cat['name']) ?>】">
                            <?php foreach ($main_cat['subs'] as $sub): ?>
                                <option value="<?= $sub['id'] ?>">└─ <?= htmlspecialchars($sub['name']) ?></option>
                            <?php endforeach; ?>
                        </optgroup>
                    <?php endforeach; ?>
                </select>
                <small class="text-muted">未选择分类的商品将作为"未分类"商品保存</small>
            </div>

            <div class="row g-3 mb-3">
                <div class="col-md-6">
                    <label class="form-label fw-bold small">商品价格（元）</label>
                    <input type="number" step="0.01" min="0.01" required name="price" value="0.00" class="form-control" placeholder="0.00">
                </div>
                <div class="col-md-6">
                    <label class="form-label fw-bold small">库存数量</label>
                    <input type="number" min="0" name="stock" value="100" class="form-control">
                </div>
            </div>

            <div class="mb-3">
                <label class="form-label fw-bold small">商品规格（多规格）</label>
                <small class="text-muted d-block mb-2">每个规格一行：名称 / 价格（元）/ 库存 / 规格图（可选）；全部留空则仅使用上方默认规格，填写任意一格即须整行完整。</small>
                <div id="sku-rows">
                    <div class="row g-2 mb-2 sku-row">
                        <div class="col-3"><input type="text" name="sku_name[]" class="form-control" placeholder="规格名称，如 500ml 装"></div>
                        <div class="col-2"><input type="number" step="0.01" min="0.01" name="sku_price[]" class="form-control" placeholder="价格（元）"></div>
                        <div class="col-2"><input type="number" min="0" name="sku_stock[]" class="form-control" placeholder="库存"></div>
                        <div class="col-3"><input type="file" name="sku_image[]" accept="image/*" class="form-control" title="规格图（可选）"></div>
                        <div class="col-2"><button type="button" class="btn btn-outline-danger w-100 sku-remove">删除规格</button></div>
                    </div>
                </div>
                <button type="button" id="sku-add" class="btn btn-outline-secondary btn-sm">+ 添加规格</button>
            </div>

            <div class="row g-3 mb-3">
                <div class="col-md-3">
                    <label class="form-label fw-bold small">限时特价（元）</label>
                    <input type="number" step="0.01" min="0.01" name="flash_price" class="form-control" placeholder="可空，须低于原价">
                </div>
                <div class="col-md-3">
                    <label class="form-label fw-bold small">特价开始时间</label>
                    <input type="datetime-local" name="flash_start" class="form-control">
                </div>
                <div class="col-md-3">
                    <label class="form-label fw-bold small">特价结束时间</label>
                    <input type="datetime-local" name="flash_end" class="form-control">
                </div>
                <div class="col-md-3">
                    <label class="form-label fw-bold small">限购件数</label>
                    <input type="number" min="0" name="limit_per_user" value="0" class="form-control" placeholder="0 表示不限购">
                </div>
            </div>
            <small class="text-muted d-block mb-3">特价与起止时间须同时填写；活动期间展示价与结算价均用特价。</small>

            <?php if (!$is_admin): ?>
            <div class="mb-3 p-3" style="background:#fff8f1;border-radius:8px;">
                <label class="form-label fw-bold small">开通拼团（可选）</label>
                <div class="row g-2">
                    <div class="col-md-3"><input type="number" step="0.01" min="0.01" name="group_price" class="form-control" placeholder="团购价（元），须低于原价"></div>
                    <div class="col-md-3"><input type="number" min="2" max="10" name="group_size" class="form-control" placeholder="成团人数（2-10）"></div>
                    <div class="col-md-3"><input type="number" min="0" name="group_max_groups" value="0" class="form-control" placeholder="总团数上限，0 不限"></div>
                    <div class="col-md-3"><input type="number" min="1" max="72" name="group_duration_hours" value="3" class="form-control" placeholder="成团时限（小时）"></div>
                </div>
                <small class="text-muted d-block mt-2">四项填写团购价与成团人数即开通；拼团仅支持无规格商品，买家自动匹配成团，超时未成团自动退款。</small>
            </div>
            <?php endif; ?>

            <div class="mb-3">
                <label class="form-label fw-bold small">商品主图</label>
                <input type="file" name="image" accept="image/*" class="form-control">
                <small class="text-muted">支持 JPG / PNG / GIF / WEBP，不上传则无主图</small>
            </div>

            <div class="mb-4">
                <label class="form-label fw-bold small">商品详情描述</label>
                <textarea name="detail" rows="4" class="form-control" style="resize: vertical;" placeholder="请输入商品的详细介绍..."></textarea>
            </div>

            <div class="d-flex gap-3">
                <button type="submit" name="submit_action" value="publish" class="btn btn-primary flex-grow-1 py-2 fw-bold">
                    <i class="bi bi-rocket-takeoff"></i> 确认发布商品
                </button>
                <button type="submit" name="submit_action" value="draft" class="btn btn-warning py-2 fw-bold" style="min-width: 140px;">
                    <i class="bi bi-save"></i> 保存为草稿
                </button>
            </div>
        </form>
    </div>
</div>

<script src="assets/vendor/bootstrap5/bootstrap.bundle.min.js"></script>
<script>
(function () {
    var rows = document.getElementById('sku-rows');
    document.getElementById('sku-add').addEventListener('click', function () {
        var clone = rows.querySelector('.sku-row').cloneNode(true);
        clone.querySelectorAll('input').forEach(function (input) { input.value = ''; });
        rows.appendChild(clone);
    });
    rows.addEventListener('click', function (e) {
        if (e.target.classList.contains('sku-remove')) {
            if (rows.querySelectorAll('.sku-row').length > 1) e.target.closest('.sku-row').remove();
        }
    });
})();
</script>
<script src="js/sky.js?v=10" defer></script>
</body>
</html>
