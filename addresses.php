<?php
require_once __DIR__ . '/lib/security.php';

require_once __DIR__.'/lib/shop.php';
require_once __DIR__.'/lib/geocoding.php';
$db = isset($pdo) ? $pdo : (isset($conn) ? $conn : null);

if (!$db) {
    die("<div style='text-align:center; padding:50px;'>未检测到数据库连接对象</div>");
}

if (!isset($_SESSION['user_id'])) {
    login_redirect(current_page_url());
}

$user_id = $_SESSION['user_id'];
$message = '';
$error = '';

// ==================== 1. 处理 AJAX 删除地址请求 ====================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'delete') {
    header('Content-Type: application/json; charset=utf-8');
    $conn->begin_transaction();
    try {
        one('SELECT id FROM users WHERE id=? FOR UPDATE', [(int)$user_id]);
        $address_id=(int)($_POST['address_id'] ?? 0);
        $address=one('SELECT * FROM user_addresses WHERE id=? AND user_id=?',[$address_id,(int)$user_id]);
        if (!$address) throw new DomainException('地址不存在或无权操作');
        query('DELETE FROM user_addresses WHERE id=? AND user_id=?',[$address_id,(int)$user_id]);
        if ($address['is_default']) query('UPDATE user_addresses SET is_default=1 WHERE user_id=? ORDER BY id DESC LIMIT 1',[(int)$user_id]);
        $conn->commit(); echo json_encode(['status'=>1,'msg'=>'地址已删除']);
    } catch (Throwable $e) {
        $conn->rollback(); if (!($e instanceof DomainException)) error_log($e);
        echo json_encode(['status'=>0,'msg'=>$e instanceof DomainException?$e->getMessage():'删除失败，请稍后再试']);
    }
    exit;
}

// ==================== 2. 后端逆地理地址解析接口 ====================
// 高德 Web服务 Key：优先读环境变量 AMAP_KEY，其次读 Web 根目录外的私有配置文件。
// 申请地址：https://console.amap.com/dev/key/app
$AMAP_KEY = getenv('AMAP_KEY') ?: '';
$secretsPath = project_private_config_dir() . '/secrets.php';
if ($AMAP_KEY === '' && is_file($secretsPath)) {
    require_once $secretsPath;
    $AMAP_KEY = defined('AMAP_KEY') ? AMAP_KEY : '';
}

// GCJ-02（高德/火星坐标，即地图瓦片坐标系）转 WGS-84（GPS 坐标）
function gcj02ToWgs84($lng, $lat) {
    $a = 6378245.0;
    $ee = 0.00669342162296594323;

    $transformLat = function ($x, $y) {
        $ret = -100.0 + 2.0 * $x + 3.0 * $y + 0.2 * $y * $y + 0.1 * $x * $y + 0.2 * sqrt(abs($x));
        $ret += (20.0 * sin(6.0 * $x * M_PI) + 20.0 * sin(2.0 * $x * M_PI)) * 2.0 / 3.0;
        $ret += (20.0 * sin($y * M_PI) + 40.0 * sin($y / 3.0 * M_PI)) * 2.0 / 3.0;
        $ret += (160.0 * sin($y / 12.0 * M_PI) + 320 * sin($y * M_PI / 30.0)) * 2.0 / 3.0;
        return $ret;
    };
    $transformLng = function ($x, $y) {
        $ret = 300.0 + $x + 2.0 * $y + 0.1 * $x * $x + 0.1 * $x * $y + 0.1 * sqrt(abs($x));
        $ret += (20.0 * sin(6.0 * $x * M_PI) + 20.0 * sin(2.0 * $x * M_PI)) * 2.0 / 3.0;
        $ret += (20.0 * sin($x * M_PI) + 40.0 * sin($x / 3.0 * M_PI)) * 2.0 / 3.0;
        $ret += (150.0 * sin($x / 12.0 * M_PI) + 300.0 * sin($x / 30.0 * M_PI)) * 2.0 / 3.0;
        return $ret;
    };

    $dLat = $transformLat($lng - 105.0, $lat - 35.0);
    $dLng = $transformLng($lng - 105.0, $lat - 35.0);
    $radLat = $lat / 180.0 * M_PI;
    $magic = sin($radLat);
    $magic = 1 - $ee * $magic * $magic;
    $sqrtMagic = sqrt($magic);
    $dLat = ($dLat * 180.0) / (($a * (1 - $ee)) / ($magic * $sqrtMagic) * M_PI);
    $dLng = ($dLng * 180.0) / ($a / $sqrtMagic * cos($radLat) * M_PI);
    return [$lng - $dLng, $lat - $dLat];
}

// HTTP GET 并返回 JSON 数组（失败返回 null）
// 本机 Web SAPI（7.4.3）的 php.ini 未配 curl.cainfo，默认校验必失败，故显式给根证书；仍失败再回退一次不校验
function httpGetJson($url, $provider) {
    $ca = '';
    foreach ([(string)ini_get('curl.cainfo'), (string)ini_get('openssl.cafile'), dirname(__DIR__, 2) . '/private/certs/cacert.pem'] as $p) {
        if ($p !== '' && is_file($p)) { $ca = $p; break; }
    }
    $do = function (bool $verify) use ($url, $ca) {
        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 3);
        curl_setopt($ch, CURLOPT_TIMEOUT, 6);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, $verify);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, $verify ? 2 : 0);
        if ($verify && $ca !== '') curl_setopt($ch, CURLOPT_CAINFO, $ca);
        curl_setopt($ch, CURLOPT_USERAGENT, 'Mozilla/5.0 (Windows NT 10.0; Win64; x64)');
        $response = curl_exec($ch);
        $out = [
            'body' => $response,
            'errno' => curl_errno($ch),
            'error' => preg_replace('/[\r\n]+/', ' ', curl_error($ch)),
            'http' => (int)curl_getinfo($ch, CURLINFO_HTTP_CODE),
        ];
        curl_close($ch);
        return $out;
    };
    $r = $do(true);
    if ($r['body'] === false && in_array($r['errno'], [51, 60, 77], true)) $r = $do(false); // 证书链问题才回退
    if ($r['body'] === false) {
        error_log('reverse_geocode_request_failed provider='.$provider.' errno='.$r['errno'].' http='.$r['http'].' error='.substr($r['error'], 0, 200));
        return null;
    }
    return json_decode($r['body'], true);
}

// 地址联想：代理高德输入提示（Key 只留在服务端，前端拿不到）
if (isset($_GET['action']) && $_GET['action'] === 'place_suggest') {
    header('Content-Type: application/json; charset=utf-8');
    // 只读接口：先释放会话锁，避免 curl 期间阻塞同一用户的其他请求
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
    if (!rate_limit_hit('geo-tips:' . client_rate_ip(), RATE_GEO_TIPS_MAX, RATE_GEO_TIPS_WINDOW)) {
        echo json_encode(['status' => 0, 'msg' => '操作过于频繁，请稍后再试'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $kw = trim((string)($_GET['keywords'] ?? ''));
    if (mb_strlen($kw) < 2 || mb_strlen($kw) > 30) {
        echo json_encode(['status' => 0, 'msg' => '请输入 2 至 30 个字的地址关键词'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $tips = [];
    if (!empty($AMAP_KEY)) {
        $tipUrl = 'https://restapi.amap.com/v3/assistant/inputtips?key=' . urlencode($AMAP_KEY)
            . '&keywords=' . urlencode($kw) . '&city=%E9%95%BF%E6%B2%99&citylimit=true&datatype=all';
        $res = httpGetJson($tipUrl, 'amap_tips');
        if ($res && isset($res['status']) && $res['status'] !== '1') {
            error_log('amap_status_not_ok provider=amap_tips infocode=' . ($res['infocode'] ?? '') . ' info=' . substr((string)($res['info'] ?? ''), 0, 100));
        }
        if ($res && isset($res['status']) && $res['status'] === '1' && !empty($res['tips']) && is_array($res['tips'])) {
            foreach ($res['tips'] as $tip) {
                if (!is_array($tip)) continue;
                $loc = $tip['location'] ?? '';
                if (!is_string($loc) || strpos($loc, ',') === false) continue;
                $pair = explode(',', $loc, 2);
                $tlng = floatval($pair[0]);
                $tlat = floatval($pair[1]);
                if (!is_finite($tlat) || !is_finite($tlng) || $tlat == 0 || $tlng == 0) continue;
                $name = is_string($tip['name'] ?? '') ? $tip['name'] : '';
                $addr = is_string($tip['address'] ?? '') ? $tip['address'] : '';
                $dist = is_string($tip['district'] ?? '') ? $tip['district'] : '';
                if ($name === '' && $addr === '') continue;
                $tips[] = ['name' => $name, 'address' => $addr, 'district' => $dist, 'lat' => $tlat, 'lng' => $tlng];
                if (count($tips) >= 8) break;
            }
        }
    }
    echo json_encode(['status' => $tips ? 1 : 0, 'tips' => $tips, 'msg' => $tips ? '' : '没有匹配的地址，换个关键词试试'], JSON_UNESCAPED_UNICODE);
    exit;
}

// IP 定位兜底：浏览器定位禁用 geolocation 时使用（城市级精度，无需授权）
if (isset($_GET['action']) && $_GET['action'] === 'ip_locate') {
    header('Content-Type: application/json; charset=utf-8');
    // 只读接口：先释放会话锁，避免 curl 期间阻塞同一用户的其他请求
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
    // 高德配额保护：IP 定位单独一个桶，不与逆地理互相挤占
    if (!rate_limit_hit('geo-locate:' . client_rate_ip(), RATE_GEO_LOCATE_MAX, RATE_GEO_LOCATE_WINDOW)) {
        echo json_encode(['status' => 0, 'msg' => '操作过于频繁，请稍后再试'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $result = ['status' => 0, 'msg' => '未能通过 IP 定位，请手动填写地址'];
    if (!empty($AMAP_KEY)) {
        $res = httpGetJson("https://restapi.amap.com/v3/ip?key=" . urlencode($AMAP_KEY), 'amap_ip');
        if ($res && isset($res['status']) && $res['status'] !== '1') {
            error_log('amap_status_not_ok provider=amap_ip infocode=' . ($res['infocode'] ?? '') . ' info=' . substr((string)($res['info'] ?? ''), 0, 100));
        }
        if ($res && isset($res['status']) && $res['status'] === '1' && !empty($res['province'])) {
            $province = is_string($res['province']) ? $res['province'] : '';
            $city = is_string($res['city'] ?? '') ? $res['city'] : '';
            $text = trim($province . $city);
            if ($text !== '') {
                $suffix = '（IP定位到城市，请补充详细地址）';
                if (mb_strlen($text) + mb_strlen($suffix) > 255) $text = mb_substr($text, 0, 255 - mb_strlen($suffix));
                $result = ['status' => 1, 'precision' => 'city', 'address' => $text . $suffix];
            }
        }
    }
    echo json_encode($result, JSON_UNESCAPED_UNICODE);
    exit;
}

if (isset($_GET['action']) && $_GET['action'] === 'parse_geo') {
    header('Content-Type: application/json; charset=utf-8');
    // 只读接口：先释放会话锁，避免 curl 期间阻塞同一用户的其他请求
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
    // 高德配额保护：逆地理解析单独一个桶
    if (!rate_limit_hit('geo-regeo:' . client_rate_ip(), RATE_GEO_REGEO_MAX, RATE_GEO_REGEO_WINDOW)) {
        echo json_encode(['status' => 0, 'msg' => '操作过于频繁，请稍后再试'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $lat = floatval($_GET['lat'] ?? 0);
    $lng = floatval($_GET['lng'] ?? 0);

    if (!is_finite($lat) || !is_finite($lng) || $lat < -90 || $lat > 90 || $lng < -180 || $lng > 180 || ($lat == 0 && $lng == 0)) {
        echo json_encode(['status' => 0, 'msg' => '经纬度无效']);
        exit;
    }

    // 解析优先级：1) 高德（填了 Key 且坐标系一致最精准）2) BigDataCloud（免费无 Key，国内可访问）
    $formatted = '';

    if (!empty($AMAP_KEY)) {
        $apiUrl = "https://restapi.amap.com/v3/geocode/regeo?output=json&location={$lng},{$lat}&key={$AMAP_KEY}&extensions=base";
        $res = httpGetJson($apiUrl, 'amap');
        if ($res && isset($res['status']) && $res['status'] !== '1') {
            error_log('amap_status_not_ok provider=amap infocode=' . ($res['infocode'] ?? '') . ' info=' . substr((string)($res['info'] ?? ''), 0, 100));
        }

        if ($res && isset($res['status']) && $res['status'] === '1' && !empty($res['regeocode']['formatted_address'])) {
            $formatted = $res['regeocode']['formatted_address'];
            // 拼接最近 POI / 商圈，提升辨识度
            $poi = $res['regeocode']['addressComponent']['building']['name'] ?? '';
            if (is_array($poi)) $poi = '';
            $neighborhood = $res['regeocode']['addressComponent']['neighborhood']['name'] ?? '';
            if (is_array($neighborhood)) $neighborhood = '';
            $landmark = $poi ?: $neighborhood;
            if ($landmark) {
                $formatted .= " ({$landmark}附近)";
            }
        }
    }

    if ($formatted === '') {
        // BigDataCloud 免费接口（无需 Key）。注意：该接口使用 WGS-84，先从 GCJ-02 转换
        list($wgs_lng, $wgs_lat) = gcj02ToWgs84($lng, $lat);
        $apiUrl = "https://api.bigdatacloud.net/data/reverse-geocode-client?latitude={$wgs_lat}&longitude={$wgs_lng}&localityLanguage=zh";
        $res = httpGetJson($apiUrl, 'bigdatacloud');

        $formatted = reverse_geocode_address_suggestion($res);
    }

    if ($formatted !== '') {
        echo json_encode(['status' => 1, 'address' => $formatted]);
        exit;
    }

    echo json_encode(['status' => 0, 'reason' => 'address_unavailable', 'msg' => '未能解析详细地址，请手动补充']);
    exit;
}

// ==================== 3. 处理新增 / 编辑地址提交 ====================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $edit_id=(int)($_POST['edit_id'] ?? 0);
    $receiver_name=trim($_POST['receiver_name'] ?? '');
    $receiver_phone=trim($_POST['receiver_phone'] ?? '');
    $receiver_address=trim($_POST['receiver_address'] ?? '');
    $is_default=isset($_POST['is_default']) ? 1 : 0;
    $conn->begin_transaction();
    try {
        if (!$receiver_name || mb_strlen($receiver_name)>50 || !preg_match('/^[0-9+ -]{6,20}$/D',$receiver_phone) || mb_strlen($receiver_address)<5 || mb_strlen($receiver_address)>255) throw new DomainException('请填写有效的收货人、联系电话及详细地址（5 至 255 字）');
        [$addr_type, $pickup_point] = address_normalize_type($_POST['addr_type'] ?? 'home', $_POST['pickup_point'] ?? '');
        one('SELECT id FROM users WHERE id=? FOR UPDATE',[(int)$user_id]);
        $existing=$edit_id ? one('SELECT * FROM user_addresses WHERE id=? AND user_id=?',[$edit_id,(int)$user_id]) : null;
        if ($edit_id && !$existing) throw new DomainException('地址不存在或无权修改');
        if (!one('SELECT id FROM user_addresses WHERE user_id=? AND is_default=1',[(int)$user_id])) $is_default=1;
        if ($existing && $existing['is_default']) $is_default=1;
        if ($is_default) query('UPDATE user_addresses SET is_default=0 WHERE user_id=?',[(int)$user_id]);
        if ($edit_id) query('UPDATE user_addresses SET receiver_name=?,receiver_phone=?,receiver_address=?,addr_type=?,pickup_point=?,is_default=? WHERE id=? AND user_id=?',[$receiver_name,$receiver_phone,$receiver_address,$addr_type,$pickup_point,$is_default,$edit_id,(int)$user_id]);
        else query('INSERT INTO user_addresses(user_id,receiver_name,receiver_phone,receiver_address,addr_type,pickup_point,is_default) VALUES(?,?,?,?,?,?,?)',[(int)$user_id,$receiver_name,$receiver_phone,$receiver_address,$addr_type,$pickup_point,$is_default]);
        $conn->commit(); header('Location: addresses.php?saved=1',true,303); exit;
    } catch (Throwable $e) {
        $conn->rollback(); if (!($e instanceof DomainException)) error_log($e);
        $error=$e instanceof DomainException?$e->getMessage():'保存失败，请稍后再试';
    }
}
if (isset($_GET['saved'])) $message='收货地址已保存';

// ==================== 4. 查询已保存地址列表 ====================
$addresses = [];
try {
    if ($db instanceof PDO) {
        $stmt = $db->prepare("SELECT * FROM user_addresses WHERE user_id = ? ORDER BY is_default DESC, id DESC");
        $stmt->execute([$user_id]);
        $addresses = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } elseif ($db instanceof mysqli) {
        $stmt = $db->prepare("SELECT * FROM user_addresses WHERE user_id = ? ORDER BY is_default DESC, id DESC");
        if ($stmt) {
            $stmt->bind_param("i", $user_id);
            $stmt->execute();
            $result = $stmt->get_result();
            $addresses = $result ? $result->fetch_all(MYSQLI_ASSOC) : [];
        }
    }
} catch (Exception $e) {}
?>
<!DOCTYPE html>
<html lang="zh-CN" class="sky-root">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>收货地址管理</title>
    <link href="assets/vendor/bootstrap5/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="assets/vendor/bootstrap-icons/bootstrap-icons.css">
    <!-- 深空星空皮肤（2026-12-17 与登录页统一背景） -->
    <link rel="stylesheet" href="css/sky-theme.css?v=26">
    <link rel="stylesheet" href="assets/vendor/leaflet/leaflet.css" />
    <style>
        body { background-color: #f8f9fa; }
        .main-container { max-width: 800px; margin: 20px auto 40px; }
        .card { border: none; border-radius: 12px; box-shadow: 0 4px 12px rgba(0,0,0,0.05); }
        .map-wrapper { position: relative; width: 100%; }
        #map-container {
            width: 100%;
            height: 350px;
            border-radius: 8px;
            border: 1px solid #dee2e6;
            margin-top: 10px;
            z-index: 1;
        }
        .btn-locate {
            position: absolute;
            bottom: 20px;
            right: 20px;
            z-index: 1000;
            background-color: #ffffff;
            border: 1px solid #ced4da;
            box-shadow: 0 2px 6px rgba(0,0,0,0.2);
            border-radius: 50px;
            padding: 6px 14px;
            font-size: 13px;
            font-weight: 500;
            color: #333;
        }
        .btn-locate:hover { background-color: #f8f9fa; color: #0d6efd; }
    </style>
</head>
<body class="sky-bg">
<canvas id="sky-canvas" data-density="low" aria-hidden="true"></canvas>

<div class="container main-container">
    <!-- 返回个人中心导航 -->
    <div class="d-flex justify-content-between align-items-center mb-3">
        <a href="user_center.php" class="btn btn-outline-secondary btn-sm">
            <i class="bi bi-arrow-left"></i> 返回个人中心
        </a >
        <span class="text-muted small">收货地址管理</span>
    </div>

    <?php if ($message): ?>
        <div class="alert alert-success alert-dismissible fade show"><?= htmlspecialchars($message) ?><button type="button" class="btn-close" data-bs-dismiss="alert"></button></div>
    <?php endif; ?>
    <?php if ($error): ?>
        <div class="alert alert-danger alert-dismissible fade show"><?= htmlspecialchars($error) ?><button type="button" class="btn-close" data-bs-dismiss="alert"></button></div>
    <?php endif; ?>

    <div class="card p-4 mb-4" id="form-card">
        <div class="d-flex justify-content-between align-items-center mb-3">
            <h5 class="fw-bold text-dark mb-0" id="form-title">📍 新增收货地址</h5>
            <button type="button" class="btn btn-sm btn-link text-decoration-none text-muted d-none" id="btn-cancel-edit" onclick="resetForm()">
                <i class="bi bi-x-circle"></i> 取消编辑
            </button>
        </div>

        <form action="addresses.php" method="POST" id="address-form"><?php echo csrf_field(); ?>
            <input type="hidden" name="edit_id" id="edit_id" value="0">

            <div class="mb-3">
                <label class="form-label text-muted small">收货人姓名</label>
                <input type="text" name="receiver_name" id="receiver_name" class="form-control" placeholder="请输入收货人姓名" required maxlength="50">
            </div>

            <div class="mb-3">
                <label class="form-label text-muted small">联系电话</label>
                <input type="text" name="receiver_phone" id="receiver_phone" class="form-control" placeholder="请输入手机号码" required maxlength="20">
            </div>

            <div class="mb-3">
                <label class="form-label text-muted small">详细地址</label>
                <div class="position-relative">
                    <input type="text" id="detail_address" name="receiver_address" class="form-control" placeholder="输入 2 个字可联想地址，如“金岸公寓”" maxlength="255" autocomplete="off" required>
                    <div id="addr-suggest" class="list-group position-absolute w-100 shadow-sm d-none" style="z-index:1050;max-height:280px;overflow:auto"></div>
                </div>
                <small class="text-muted mt-1 d-block">输入 2 个字以上可联想地址（↑↓ 选择、回车确认），选中后地图会定位到该点</small>
            </div>

            <div class="mb-3">
                <label class="form-label text-muted small">地址类型</label>
                <div>
                    <div class="form-check form-check-inline">
                        <input class="form-check-input" type="radio" name="addr_type" value="home" id="addrTypeHome" checked onchange="togglePickup()">
                        <label class="form-check-label" for="addrTypeHome">快递到家</label>
                    </div>
                    <div class="form-check form-check-inline">
                        <input class="form-check-input" type="radio" name="addr_type" value="pickup" id="addrTypePickup" onchange="togglePickup()">
                        <label class="form-check-label" for="addrTypePickup">村级自提点</label>
                    </div>
                </div>
            </div>

            <div class="mb-3" id="pickup-point-group">
                <label class="form-label text-muted small">自提点名称（选"村级自提点"必填，2 至 60 字）</label>
                <input type="text" name="pickup_point" id="pickup_point" class="form-control" placeholder="如：柳林村村口小卖部（王叔代收）" maxlength="60">
            </div>

            <div class="mb-3">
                <div class="map-wrapper">
                    <div id="map-container"></div>
                    <button type="button" class="btn btn-locate" onclick="getCurrentLocation()">
                        <i class="bi bi-geo-alt-fill text-danger"></i> 自动定位（也可直接拖动标记 / 点击地图选点）
                    </button>
                </div>
                <div id="loc-status" class="small mt-2" role="status" aria-live="polite"></div>
                <small class="text-muted mt-1 d-block"><i class="bi bi-info-circle"></i> 提示：桌面端自动定位只能到街区级，建议直接搜索地址或拖动指针到具体楼栋。</small>
            </div>

            <div class="form-check mb-3">
                <input class="form-check-input" type="checkbox" name="is_default" value="1" id="isDefault">
                <label class="form-check-label text-secondary" for="isDefault">设为默认地址</label>
            </div>

            <button type="submit" class="btn btn-primary px-4 py-2" id="submit-btn">保存新地址</button>
        </form>
    </div>

    <div class="card p-4">
        <h5 class="fw-bold mb-3 text-dark">已有收货地址</h5>
        
        <!-- 同级删除/修改局部提示 -->
        <div id="list-alert-area"></div>

        <?php if (empty($addresses)): ?>
            <p class="text-muted mb-0" id="no-address-msg">暂无保存的收货地址</p >
            <div class="list-group list-group-flush" id="address-list"></div>
        <?php else: ?>
            <div class="list-group list-group-flush" id="address-list">
                <?php foreach ($addresses as $addr): ?>
                    <div class="list-group-item d-flex justify-content-between align-items-center px-0 py-3" id="address-item-<?= $addr['id'] ?>">
                        <div>
                            <div class="fw-bold">
                                <?= htmlspecialchars($addr['receiver_name']) ?> 
                                <span class="text-muted ms-2 fw-normal"><?= htmlspecialchars($addr['receiver_phone']) ?></span>
                                <?php if (!empty($addr['is_default'])): ?>
                                    <span class="badge bg-danger ms-2">默认</span>
                                <?php endif; ?>
                                <?php if (($addr['addr_type'] ?? 'home') === 'pickup'): ?>
                                    <span class="badge bg-success ms-2">自提点</span>
                                <?php endif; ?>
                            </div>
                            <div class="text-secondary small mt-1"><?= htmlspecialchars($addr['receiver_address']) ?><?= ($addr['addr_type'] ?? 'home') === 'pickup' && $addr['pickup_point'] !== '' ? ' · 自提点：' . htmlspecialchars($addr['pickup_point']) : '' ?></div>
                        </div>

                        <div class="btn-group">
                            <!-- 编辑按钮 -->
                            <button type="button" class="btn btn-outline-primary btn-sm me-2" onclick="editAddress(<?= htmlspecialchars(json_encode($addr)) ?>)">
                                <i class="bi bi-pencil"></i> 编辑
                            </button>

                            <!-- 无刷新删除按钮 -->
                            <button type="button" class="btn btn-outline-danger btn-sm" onclick="deleteAddress(<?= $addr['id'] ?>)">
                                <i class="bi bi-trash"></i> 删除
                            </button>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>
</div>

<script src="assets/vendor/leaflet/leaflet.js"></script>
<script>
let map = null;
let marker = null;
let geoSeq = 0;        // 逆地理请求序号：只认最后一次请求的响应
let geoAbort = null;   // 上一次逆地理请求的 AbortController
let dragTimer = null;  // dragend 防抖
let accuracyCircle = null; // 定位精度圈：直观展示浏览器报告的误差半径

window.onload = function() {
    initMap(28.1123, 112.9889);
    // 用户手动改动地址后，取消"自动填入"标记，避免被下次选点覆盖
    const addrInput = document.getElementById('detail_address');
    if (addrInput) addrInput.addEventListener('input', clearAddressAutoFilled);
    bindAddressSuggest();
    applyLastLoc(); // 有上次校准/搜索的位置就直接落点，否则保持默认中心
};

// 初始化地图；Leaflet 未加载或初始化异常时降级为纯手填，不白屏、不抛错
function initMap(lat, lng) {
    try {
        if (typeof L === 'undefined') throw new Error('Leaflet not loaded');
        map = L.map('map-container', { zoomControl: true, attributionControl: false }).setView([lat, lng], 17);

        // 高德瓦片图层
        L.tileLayer('https://webrd0{s}.is.autonavi.com/appmaptile?lang=zh_cn&size=1&scale=1&style=8&x={x}&y={y}&z={z}', {
            subdomains: ['1', '2', '3', '4'],
            maxZoom: 19,
            minZoom: 3
        }).addTo(map);

        ensureMarker(lat, lng);

        map.on('click', function (e) {
            if (!ensureMarker(e.latlng.lat, e.latlng.lng)) return;
            marker.setLatLng(e.latlng);
            clearAccuracyCircle(); // 手动选点，取消上一次定位的精度圈
            parseBackendAddress(e.latlng.lat, e.latlng.lng, { overwrite: shouldOverwriteAddress(), save: true });
        });

        // 不再自动定位：有线/无GPS环境会得到偏差很大的IP估算位置，由用户点击按钮或拖动地图选点
        setTimeout(() => { if (map) map.invalidateSize(); }, 300);
    } catch (err) {
        map = null;
        marker = null;
        setLocStatus('地图组件加载失败，请手动填写地址', 'error');
    }
}

// 确保指针 Marker 存在（未创建则创建并绑定拖动事件）；地图不可用返回 false
function ensureMarker(lat, lng) {
    if (!map) return false;
    if (marker) return true;
    try {
        marker = L.marker([lat, lng], { draggable: true }).addTo(map);
        marker.on('dragend', function () {
            clearTimeout(dragTimer);
            dragTimer = setTimeout(function () {
                if (!marker) return;
                const pos = marker.getLatLng();
                clearAccuracyCircle(); // 手动校准，取消上一次定位的精度圈
                parseBackendAddress(pos.lat, pos.lng, { overwrite: shouldOverwriteAddress(), save: true });
            }, 400);
        });
        return true;
    } catch (err) {
        marker = null;
        return false;
    }
}

function outsideChina(lat, lng) {
    return lng < 72.004 || lng > 137.8347 || lat < 0.8293 || lat > 55.8271;
}

function wgs84ToGcj02(lat, lng) {
    if (outsideChina(lat, lng)) return [lat, lng];
    const a = 6378245.0;
    const ee = 0.00669342162296594323;
    const transformLat = (x, y) => {
        let value = -100.0 + 2.0 * x + 3.0 * y + 0.2 * y * y + 0.1 * x * y + 0.2 * Math.sqrt(Math.abs(x));
        value += (20.0 * Math.sin(6.0 * x * Math.PI) + 20.0 * Math.sin(2.0 * x * Math.PI)) * 2.0 / 3.0;
        value += (20.0 * Math.sin(y * Math.PI) + 40.0 * Math.sin(y / 3.0 * Math.PI)) * 2.0 / 3.0;
        return value + (160.0 * Math.sin(y / 12.0 * Math.PI) + 320.0 * Math.sin(y * Math.PI / 30.0)) * 2.0 / 3.0;
    };
    const transformLng = (x, y) => {
        let value = 300.0 + x + 2.0 * y + 0.1 * x * x + 0.1 * x * y + 0.1 * Math.sqrt(Math.abs(x));
        value += (20.0 * Math.sin(6.0 * x * Math.PI) + 20.0 * Math.sin(2.0 * x * Math.PI)) * 2.0 / 3.0;
        value += (20.0 * Math.sin(x * Math.PI) + 40.0 * Math.sin(x / 3.0 * Math.PI)) * 2.0 / 3.0;
        return value + (150.0 * Math.sin(x / 12.0 * Math.PI) + 300.0 * Math.sin(x / 30.0 * Math.PI)) * 2.0 / 3.0;
    };
    const dLat = transformLat(lng - 105.0, lat - 35.0);
    const dLng = transformLng(lng - 105.0, lat - 35.0);
    const radLat = lat / 180.0 * Math.PI;
    const magic = 1 - ee * Math.sin(radLat) * Math.sin(radLat);
    const sqrtMagic = Math.sqrt(magic);
    return [lat + (dLat * 180.0) / ((a * (1 - ee)) / (magic * sqrtMagic) * Math.PI), lng + (dLng * 180.0) / (a / sqrtMagic * Math.cos(radLat) * Math.PI)];
}

function showLocationHint(message) {
    const input = document.getElementById('detail_address');
    input.placeholder = message;
    if (input.value.startsWith('正在')) input.value = '';
}

// ===== 位置记忆：记住上次手动校准/搜索选中的点，下次打开直接落点 =====
var LOC_MEM_KEY = 'hm_last_loc_v1';
var LOC_MEM_MAX_AGE = 30 * 24 * 3600 * 1000;

function saveLastLoc(lat, lng, addr) {
    try {
        localStorage.setItem(LOC_MEM_KEY, JSON.stringify({
            lat: lat, lng: lng, addr: addr || '', ts: Date.now()
        }));
    } catch (e) {}
}

function readLastLoc() {
    try {
        var raw = localStorage.getItem(LOC_MEM_KEY);
        if (!raw) return null;
        var o = JSON.parse(raw);
        if (!o || !isFinite(o.lat) || !isFinite(o.lng)) return null;
        if (Date.now() - (o.ts || 0) > LOC_MEM_MAX_AGE) return null;
        return o;
    } catch (e) { return null; }
}

function clearLastLoc() {
    try { localStorage.removeItem(LOC_MEM_KEY); } catch (e) {}
}

function applyLastLoc() {
    var last = readLastLoc();
    if (!last || !map || typeof L === 'undefined') return;
    try {
        map.setView([last.lat, last.lng], 17);
        if (ensureMarker(last.lat, last.lng) && marker) marker.setLatLng([last.lat, last.lng]);
    } catch (e) { return; }
    var input = document.getElementById('detail_address');
    if (input && input.value.trim() === '' && last.addr) {
        input.value = last.addr;
        markAddressAutoFilled();
    }
    setLocStatus('已载入你上次使用的位置' + (last.addr ? '：' + last.addr : '') + '　', 'info');
    var box = document.getElementById('loc-status');
    if (box) {
        var a = document.createElement('a');
        a.href = '#';
        a.className = 'ms-1';
        a.textContent = '不是这里？清除记忆';
        a.addEventListener('click', function (ev) {
            ev.preventDefault();
            clearLastLoc();
            setLocStatus('已清除位置记忆，下次将重新定位', 'info');
        });
        box.appendChild(a);
    }
}

// ===== 地址联想（高德输入提示，走服务端代理）=====
var suggestSeq = 0;
var suggestTimer = null;
var suggestItems = [];
var suggestIndex = -1;

function closeSuggest() {
    var box = document.getElementById('addr-suggest');
    if (!box) return;
    box.classList.add('d-none');
    box.innerHTML = '';
    suggestItems = [];
    suggestIndex = -1;
}

function paintSuggestActive() {
    var box = document.getElementById('addr-suggest');
    if (!box) return;
    var nodes = box.querySelectorAll('.list-group-item');
    for (var i = 0; i < nodes.length; i++) {
        nodes[i].classList.toggle('active', i === suggestIndex);
    }
}

function fetchSuggest(kw) {
    var seq = ++suggestSeq;
    var box = document.getElementById('addr-suggest');
    fetch('addresses.php?action=place_suggest&keywords=' + encodeURIComponent(kw), { headers: { 'X-Requested-With': 'fetch' } })
        .then(function (res) { return parseJsonResponse(res); })
        .then(function (data) {
            if (seq !== suggestSeq || !box) return;
            if (!data || data.status !== 1 || !data.tips || !data.tips.length) { closeSuggest(); return; }
            suggestItems = data.tips;
            suggestIndex = -1;
            box.innerHTML = '';
            data.tips.forEach(function (t, i) {
                var item = document.createElement('button');
                item.type = 'button';
                item.className = 'list-group-item list-group-item-action py-2';
                var main = document.createElement('div');
                main.className = 'small fw-semibold';
                main.textContent = t.name || t.address || '未命名地点';
                item.appendChild(main);
                var subText = [t.district, t.address].filter(function (v) { return v; }).join(' ');
                if (subText) {
                    var sub = document.createElement('div');
                    sub.className = 'text-muted';
                    sub.style.fontSize = '12px';
                    sub.textContent = subText;
                    item.appendChild(sub);
                }
                item.addEventListener('mousedown', function (e) {
                    e.preventDefault();
                    chooseSuggest(i);
                });
                box.appendChild(item);
            });
            box.classList.remove('d-none');
        })
        .catch(function () { closeSuggest(); });
}

function chooseSuggest(i) {
    var t = suggestItems[i];
    if (!t) return;
    var input = document.getElementById('detail_address');
    var text = (t.district || '') + (t.name || '') + (t.address ? '（' + t.address + '）' : '');
    if (!text) text = t.name || '';
    input.value = text.slice(0, 255);
    markAddressAutoFilled();
    closeSuggest();
    if (map) {
        map.setView([t.lat, t.lng], 17);
        if (ensureMarker(t.lat, t.lng) && marker) marker.setLatLng([t.lat, t.lng]);
    }
    clearAccuracyCircle();
    setLocStatus('已定位到：' + (t.name || t.address) + '，请补充门牌号', 'success');
    saveLastLoc(t.lat, t.lng, input.value);
}

function bindAddressSuggest() {
    var input = document.getElementById('detail_address');
    var box = document.getElementById('addr-suggest');
    if (!input || !box) return;

    input.addEventListener('input', function () {
        var kw = input.value.trim();
        clearTimeout(suggestTimer);
        if (kw.length < 2) { closeSuggest(); return; }
        suggestTimer = setTimeout(function () { fetchSuggest(kw); }, 300);
    });

    input.addEventListener('keydown', function (e) {
        if (box.classList.contains('d-none')) return;
        if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
            e.preventDefault();
            var n = suggestItems.length;
            if (!n) return;
            suggestIndex = (e.key === 'ArrowDown')
                ? (suggestIndex + 1) % n
                : (suggestIndex - 1 + n) % n;
            paintSuggestActive();
        } else if (e.key === 'Enter') {
            if (suggestIndex >= 0 && suggestItems[suggestIndex]) {
                e.preventDefault();
                chooseSuggest(suggestIndex);
            }
        } else if (e.key === 'Escape') {
            closeSuggest();
        }
    });

    document.addEventListener('click', function (e) {
        if (box.contains(e.target) || e.target === input) return;
        closeSuggest();
    });
}

// ===== 定位状态提示（写进可见的 #loc-status，不再只改 placeholder）=====
function setLocStatus(msg, kind, linkHref) {
    const box = document.getElementById('loc-status');
    if (!box) return;
    box.className = 'small mt-2';
    box.textContent = '';
    if (!msg) return;
    const tones = { info: 'text-secondary', success: 'text-success', warn: 'text-warning', error: 'text-danger' };
    box.classList.add(tones[kind] || 'text-secondary');
    box.appendChild(document.createTextNode(msg));
    if (linkHref) {
        const a = document.createElement('a');
        a.href = linkHref;
        a.className = 'ms-1';
        a.textContent = '重新登录';
        box.appendChild(a);
    }
}

// 输入框是否允许被地图选点覆盖：
// 空 / 仍停在"正在…"中间态 / 上一次就是自动填入的 → 允许；用户手打的或编辑带入的原地址 → 不允许
function shouldOverwriteAddress() {
    const input = document.getElementById('detail_address');
    if (!input) return false;
    const v = input.value.trim();
    if (v === '' || v.indexOf('正在') === 0) return true;
    return input.dataset.locFilled === '1';
}

function markAddressAutoFilled() {
    const input = document.getElementById('detail_address');
    if (input) input.dataset.locFilled = '1';
}

function clearAddressAutoFilled() {
    const input = document.getElementById('detail_address');
    if (input) input.dataset.locFilled = '';
}

// 统一解析后端 JSON：被 303 到登录页或返回 HTML，一律判定为登录过期
function parseJsonResponse(res) {
    const ct = (res.headers && res.headers.get('content-type')) || '';
    // 303 被 fetch 自动跟随到登录页 → 判定登录过期
    if (res.redirected) {
        const err = new Error('session_expired');
        err.sessionExpired = true;
        throw err;
    }
    if (!res.ok) {
        const err = new Error('http_' + res.status);
        throw err;
    }
    // 接口恒返回 JSON，拿到 HTML 基本就是被重定向到了登录页
    if (ct.indexOf('json') === -1) {
        const err = new Error('session_expired');
        err.sessionExpired = true;
        throw err;
    }
    return res.json();
}

function handleLocError(err) {
    if (!err || err.name === 'AbortError') return;
    if (err.sessionExpired) {
        setLocStatus('登录已过期，请重新登录后再操作', 'error', 'user_login.php');
        return;
    }
    setLocStatus('网络异常，请稍后重试或手动填写地址', 'warn');
}

// 精度圈：半径 = 浏览器报告的 accuracy，偏多大一眼可见
function drawAccuracyCircle(lat, lng, accuracy) {
    clearAccuracyCircle();
    if (!map || typeof L === 'undefined' || !accuracy || accuracy <= 0 || accuracy > 5000) return;
    try {
        accuracyCircle = L.circle([lat, lng], {
            radius: accuracy,
            color: '#dc3545',
            weight: 1,
            opacity: 0.6,
            fillColor: '#dc3545',
            fillOpacity: 0.08,
            interactive: false
        }).addTo(map);
    } catch (e) {
        accuracyCircle = null;
    }
}

function clearAccuracyCircle() {
    if (accuracyCircle && map) {
        try { map.removeLayer(accuracyCircle); } catch (e) {}
    }
    accuracyCircle = null;
}

// 把某个点应用到地图上（记忆点复用）
function showSavedPoint(last) {
    if (map) {
        map.setView([last.lat, last.lng], 17);
        if (ensureMarker(last.lat, last.lng) && marker) marker.setLatLng([last.lat, last.lng]);
    }
    clearAccuracyCircle();
    const input = document.getElementById('detail_address');
    if (input && last.addr && shouldOverwriteAddress()) {
        input.value = last.addr;
        markAddressAutoFilled();
    }
    setLocStatus('已使用你上次校准的位置' + (last.addr ? '：' + last.addr : ''), 'success');
    const box = document.getElementById('loc-status');
    if (box) {
        const a = document.createElement('a');
        a.href = '#';
        a.className = 'ms-1';
        a.textContent = '重新定位';
        a.addEventListener('click', function (ev) {
            ev.preventDefault();
            getCurrentLocation(true);
        });
        box.appendChild(a);
    }
}

// 获取定位：有校准记忆就用记忆，没有才走浏览器定位（forceBrowser=true 强制重新定位）
function getCurrentLocation(forceBrowser) {
    if (!forceBrowser) {
        const last = readLastLoc();
        if (last) { showSavedPoint(last); return; }
    }
    setLocStatus('正在获取当前位置…', 'info');
    if (!navigator.geolocation) {
        setLocStatus('浏览器不支持自动定位，正在尝试网络定位…', 'warn');
        ipLocateFallback();
        return;
    }
    navigator.geolocation.getCurrentPosition(
        function (position) {
            const [lat, lng] = wgs84ToGcj02(position.coords.latitude, position.coords.longitude);
            if (map) {
                map.setView([lat, lng], 17);
                if (ensureMarker(lat, lng) && marker) marker.setLatLng([lat, lng]);
            }
            const acc = Math.round(position.coords.accuracy || 0);
            if (acc > 300) {
                setLocStatus('当前为网络定位，精度约 ' + acc + ' 米，仅供参考 —— 红色圆圈是误差范围，请拖动标记校准到准确位置', 'warn');
            } else if (acc > 0) {
                setLocStatus('已获取浏览器定位，精度约 ' + acc + ' 米', 'success');
            } else {
                setLocStatus('已获取浏览器定位（浏览器未返回精度信息）', 'info');
            }
            drawAccuracyCircle(lat, lng, acc);
            // 用户主动点按钮，允许覆盖输入框
            parseBackendAddress(lat, lng, { overwrite: true, save: false }); // 浏览器定位不可信，不写入记忆
        },
        function (error) {
            const messages = { 1: '未获定位授权', 2: '浏览器定位服务不可用', 3: '定位超时' };
            setLocStatus((messages[error.code] || '浏览器定位失败') + '，正在尝试网络定位…', 'warn');
            ipLocateFallback(error);
        },
        { enableHighAccuracy: false, timeout: 10000, maximumAge: 300000 }
    );
}

// IP 定位兜底：只在输入框允许覆盖时填入，绝不覆盖用户已有内容
function ipLocateFallback() {
    const input = document.getElementById('detail_address');
    fetch('addresses.php?action=ip_locate', { headers: { 'X-Requested-With': 'fetch' } })
        .then(function (res) { return parseJsonResponse(res); })
        .then(function (data) {
            if (data && data.status === 1 && typeof data.address === 'string' && data.address !== '') {
                if (shouldOverwriteAddress()) {
                    input.value = data.address;
                    markAddressAutoFilled();
                    setLocStatus('已定位到城市（精度有限），请补充详细地址', 'info');
                } else {
                    setLocStatus('网络定位结果：' + data.address + '（未覆盖你已填写的内容）', 'info');
                }
            } else {
                setLocStatus(data && data.msg ? data.msg : '无法自动定位，请手动填写地址', 'warn');
            }
        })
        .catch(handleLocError);
}

// 请求失败时不要把输入框留在"正在解析…"中间态
function clearPendingPlaceholder(input, overwrite) {
    if (overwrite && input && input.value === '正在解析附近地址…') input.value = '';
}

// 后端解析逆地理地址；opts.overwrite=false 时不覆盖用户已填内容
function parseBackendAddress(lat, lng, opts) {
    const input = document.getElementById('detail_address');
    const overwrite = !opts || opts.overwrite !== false;
    const allowSave = !!(opts && opts.save); // 只有用户亲自选的点才写入位置记忆
    const seq = ++geoSeq;

    if (geoAbort) {
        try { geoAbort.abort(); } catch (e) {}
    }
    geoAbort = (typeof AbortController !== 'undefined') ? new AbortController() : null;

    if (overwrite) {
        input.value = '正在解析附近地址…';
        clearAddressAutoFilled();
    } else {
        setLocStatus('正在解析该点地址…', 'info');
    }

    const query = new URLSearchParams({ action: 'parse_geo', lat: String(lat), lng: String(lng) });
    fetch('addresses.php?' + query.toString(), geoAbort ? { signal: geoAbort.signal } : {})
        .then(function (res) { return parseJsonResponse(res); })
        .then(function (data) {
            if (seq !== geoSeq) return; // 有更新的请求，丢弃这次结果
            if (data && data.status === 1 && typeof data.address === 'string' && data.address.trim() !== '') {
                if (overwrite) {
                    input.value = data.address;
                    markAddressAutoFilled();
                    if (allowSave) saveLastLoc(lat, lng, data.address); // 记住用户亲自选过的点
                    setLocStatus('已按地图选点填入地址，请补充门牌号', 'success');
                } else {
                    setLocStatus('该点地址：' + data.address + '（如需使用请先清空输入框再点选）', 'info');
                }
            } else {
                clearPendingPlaceholder(input, overwrite);
                setLocStatus(data && data.msg ? data.msg : '未能解析详细地址，请手动补充', 'warn');
            }
        })
        .catch(function (err) {
            if (seq !== geoSeq) return;
            clearPendingPlaceholder(input, overwrite);
            handleLocError(err);
        });
}

// 自提点名称输入框随地址类型显隐（村级自提点必填）
function togglePickup() {
    var isPickup = document.getElementById('addrTypePickup').checked;
    var group = document.getElementById('pickup-point-group');
    if (group) group.style.display = isPickup ? '' : 'none';
    if (!isPickup) document.getElementById('pickup_point').value = '';
}

// 填入数据进入编辑模式
function editAddress(data) {
    document.getElementById('edit_id').value = data.id;
    document.getElementById('receiver_name').value = data.receiver_name;
    document.getElementById('receiver_phone').value = data.receiver_phone;
    document.getElementById('detail_address').value = data.receiver_address;
    clearAddressAutoFilled(); // 编辑带入的是用户原地址，地图选点不得直接覆盖
    document.getElementById('isDefault').checked = parseInt(data.is_default) === 1;
    var isPickup = data.addr_type === 'pickup';
    document.getElementById('addrTypeHome').checked = !isPickup;
    document.getElementById('addrTypePickup').checked = isPickup;
    document.getElementById('pickup_point').value = data.pickup_point || '';
    togglePickup();

    document.getElementById('form-title').innerText = "✏️ 修改收货地址";
    document.getElementById('submit-btn').innerText = "保存修改";
    document.getElementById('btn-cancel-edit').classList.remove('d-none');

    // 平滑滚动到表单顶部
    document.getElementById('form-card').scrollIntoView({ behavior: 'smooth' });
}

// 取消编辑，还原表单
function resetForm() {
    document.getElementById('edit_id').value = "0";
    document.getElementById('address-form').reset();
    clearAddressAutoFilled();
    clearAccuracyCircle();
    setLocStatus('');
    document.getElementById('form-title').innerText = "📍 新增收货地址";
    document.getElementById('submit-btn').innerText = "保存新地址";
    document.getElementById('btn-cancel-edit').classList.add('d-none');
}

// AJAX 无刷新删除
function deleteAddress(addressId) {
    if (!confirm('确定要删除这个地址吗？')) {
        return;
    }

    const formData = new FormData();
    formData.append('csrf_token', <?php echo json_encode(csrf_token()); ?>);
    formData.append('action', 'delete');
    formData.append('address_id', addressId);
    formData.append('is_ajax', '1');

    fetch('addresses.php', {
        method: 'POST',
        headers: { 'X-Requested-With': 'fetch' },
        body: formData
    })
    .then(res => {
        if (!res.ok) throw new Error('网络响应异常');
        return res.json();
    })
    .then(data => {
        if (data.status === 1) {
            const alertArea = document.getElementById('list-alert-area');
            if (alertArea) {
                alertArea.innerHTML = `
                    <div class="alert alert-success alert-dismissible fade show py-2 mb-3" role="alert">
                        <i class="bi bi-check-circle-fill me-1"></i> ${data.msg}
                        <button type="button" class="btn-close py-2" data-bs-dismiss="alert"></button>
                    </div>
                `;
            }

            const targetItem = document.getElementById(`address-item-${addressId}`);
            if (targetItem) {
                targetItem.remove();
            }

            const list = document.getElementById('address-list');
            if (list && list.children.length === 0) {
                list.insertAdjacentHTML('beforebegin', '<p class="text-muted mb-0" id="no-address-msg">暂无保存的收货地址</p >');
            }
        } else {
            alert(data.msg || '删除失败，请重试');
        }
    })
    .catch(err => {
        alert('请求失败，请稍后重试');
    });
}
</script>

<script src="assets/vendor/bootstrap5/bootstrap.bundle.min.js"></script>
<script src="js/sky.js?v=10" defer></script>
</body>
</html>