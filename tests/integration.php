<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
// 权限预检：uploads/ 不可写时图片上传相关断言会以「代码 bug」形式假失败（沙箱常见），最早失败、零副作用
if (!is_writable(__DIR__.'/../uploads')) {
    fwrite(STDERR, "ERROR: uploads/ 不可写，请用完整权限运行，否则图片相关断言会假失败\n");
    exit(1);
}
// 禁发真实邮件（send_mail 测试注入口，子进程经环境继承同样生效）：防止测试假邮箱触发真实 SMTP 投递、退信灌入真实发件邮箱
putenv('SHOP_MAIL_DISABLE=1');
ob_start(); // Session fixtures must be created before test output is flushed.
require_once __DIR__.'/../lib/shop.php';
$source = $db_name;
$testDb = 'shop_test_'.date('Ymd_His').'_'.bin2hex(random_bytes(3));
query("CREATE DATABASE `$testDb` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$tables = rows('SHOW TABLES');
query('SET FOREIGN_KEY_CHECKS=0');
foreach ($tables as $record) {
    $table = array_values($record)[0];
    $definition = one('SHOW CREATE TABLE `'.str_replace('`','``',$table).'`')['Create Table'];
    $conn->select_db($testDb); query($definition); $conn->select_db($source);
}
$conn->select_db($testDb); query('SET FOREIGN_KEY_CHECKS=1');
query('ALTER TABLE products DROP COLUMN audit_status');
query("INSERT INTO categories(category_name,parent_id) VALUES('旧库测试分类',0)"); $legacyCategory=(int)$conn->insert_id;
query("INSERT INTO products(title,price,stock,category_id,status) VALUES('旧库测试商品','9.90',1,?,1)",[$legacyCategory]); $legacyProduct=(int)$conn->insert_id;
require __DIR__.'/../scripts/migrate.php';
require __DIR__.'/../scripts/migrate.php';
$assertions = 0;
function check($value,$message) { global $assertions; if (!$value) throw new RuntimeException('FAIL: '.$message); $assertions++; echo 'PASS: '.$message."\n"; }
function rejects($fn,$message) { try { $fn(); } catch (DomainException $e) { check(true,$message); return; } throw new RuntimeException('FAIL: '.$message); }
function insert_user($name,$role) { global $conn; query('INSERT INTO users(username,password,role) VALUES(?,?,?)',[$name,password_hash('TestShop2026!',PASSWORD_DEFAULT),$role]); return (int)$conn->insert_id; }
require_once __DIR__.'/../lib/admin_auth.php';
check(count(rows('SELECT id FROM admin_roles'))===5,'RBAC roles seeded idempotently');
check(count(rows('SELECT id FROM admin_permissions'))===16,'RBAC permissions seeded idempotently');
query("INSERT INTO admin_users(username,password,role_id,is_super) SELECT 'qa_super',?,id,1 FROM admin_roles WHERE role_code='super'",[password_hash(bin2hex(random_bytes(20)),PASSWORD_DEFAULT)]);
$superId=(int)$conn->insert_id;
query("INSERT INTO admin_users(username,password,role_id) SELECT 'qa_operator',?,id FROM admin_roles WHERE role_code='order_manager'",[password_hash(bin2hex(random_bytes(20)),PASSWORD_DEFAULT)]);
$operatorId=(int)$conn->insert_id;
$_SESSION['admin']=['id'=>$operatorId];refresh_admin_session();
check(admin_has_permission('order.ship') && !admin_has_permission('admin.manage'),'job role has only assigned permissions');
query('UPDATE admin_users SET status=? WHERE id=?',['disabled',$operatorId]);refresh_admin_session();check(!is_admin_logged_in(),'disabled admin immediately loses session');
query('UPDATE admin_users SET status=? WHERE id=?',['active',$operatorId]);
check(admin_safe_next_url('https://example.com/orders.php')==='' && admin_safe_next_url('../orders.php')==='','admin redirects reject external and traversal paths');
check(validate_admin_password('short','operator')!=='' && validate_admin_password(bin2hex(random_bytes(12)).'Aa!','operator')==='','admin password policy enforced');
$_SESSION['admin']=['id'=>$superId];refresh_admin_session();
audit_log('test.audit','test','1',['text'=>str_repeat('中文',300)],'success',true);
$audit=one("SELECT detail FROM admin_audit_logs WHERE action='test.audit'");check(json_decode($audit['detail'],true)!==null,'long audit detail remains valid JSON');
try { query("INSERT INTO admin_users(username,password,role_id,is_super) SELECT 'qa_duplicate_super','unused',id,1 FROM admin_roles WHERE role_code='super'"); throw new RuntimeException('second super accepted'); } catch(mysqli_sql_exception $e) {check($e->getCode()===1062,'only one super administrator allowed');}
$auditColumn=one("SELECT COLUMN_TYPE,IS_NULLABLE,COLUMN_DEFAULT FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='products' AND COLUMN_NAME='audit_status'");
check($auditColumn && $auditColumn['COLUMN_TYPE']==="enum('pending','approved','rejected')" && $auditColumn['IS_NULLABLE']==='NO' && $auditColumn['COLUMN_DEFAULT']==='approved','legacy audit status column restored');
check(one('SELECT audit_status FROM products WHERE id=?',[$legacyProduct])['audit_status']==='approved','legacy product remains approved');
check((int)one("SELECT COUNT(*) AS n FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='products' AND INDEX_NAME='idx_audit_status'")['n']===1,'legacy audit status index restored');
$buyer=insert_user('qa_buyer','user'); $other=insert_user('qa_other','user'); $merchant=insert_user('qa_merchant','merchant'); $admin=insert_user('qa_admin','admin');
query("INSERT INTO shops(user_id,shop_name,contact_phone,status) VALUES(?,'QA Shop','13800000000',1)",[$merchant]); $shop=(int)$conn->insert_id;
query("INSERT INTO user_addresses(user_id,receiver_name,receiver_phone,receiver_address,is_default) VALUES(?,'测试买家','13800000000','测试省测试市测试地址',1)",[$buyer]); $address=(int)$conn->insert_id;
query("INSERT INTO categories(category_name,parent_id) VALUES('测试分类',0)"); $category=(int)$conn->insert_id;
query("INSERT INTO products(title,price,stock,category_id,status,audit_status) VALUES('平台测试商品','19.90',10,?,1,'approved')",[$category]); $p1=(int)$conn->insert_id;
query("INSERT INTO products(title,price,stock,category_id,shop_id,status,audit_status) VALUES('店铺测试商品','30.10',10,?,?,1,'approved')",[$category,$shop]); $p2=(int)$conn->insert_id;
$_SESSION=['user_id'=>$buyer,'role'=>'user'];
check(!verify_account_password('123456',password_hash('different-password',PASSWORD_DEFAULT)),'wrong hash password rejected');
check(verify_account_password('TestShop2026!',password_hash('TestShop2026!',PASSWORD_DEFAULT)),'hash password accepted');
check(!verify_account_password('old-exact-password','old-exact-password'),'legacy plaintext password rejected');
check(account_password_needs_reset('old-exact-password'),'legacy plaintext password requires reset');
check(cents('19.90')===1990 && money(3001)==='30.01','integer money arithmetic');
rejects(function(){ quantity(-1); },'negative quantity rejected');
rejects(function(){ quantity('1.5'); },'fractional quantity rejected');
query('INSERT INTO cart(user_id,product_id,quantity) VALUES(?,?,2),(?,?,1)',[$buyer,$p1,$buyer,$p2]);
rejects(function()use($other,$p1,$address){create_orders($other,$p1,1,$address,'wrong-owner');},'foreign address rejected');
$ids=create_orders($buyer,0,1,$address,'test-checkout');
check(count($ids)===2,'cross-shop checkout splits orders');
check(create_orders($buyer,0,1,$address,'test-checkout')===$ids,'checkout retry is idempotent');
check((int)one('SELECT stock FROM products WHERE id=?',[$p1])['stock']===8,'stock reserved once');
check((int)one('SELECT COUNT(*) AS n FROM cart WHERE user_id=?',[$buyer])['n']===0,'ordered cart entries removed');
$platform=one('SELECT * FROM orders WHERE id=?',[(int)$ids[0]]);
check($platform['total_amount']==='39.80','server prices used for total');
rejects(function()use($buyer,$p1,$address){create_orders($buyer,$p1,999,$address,'too-many');},'overselling rejected');
check((int)one('SELECT COUNT(*) AS n FROM orders')['n']===2,'failed checkout leaves no partial order');
rejects(function()use($ids,$other){change_order((int)$ids[0],$other,'cancel');},'foreign buyer cannot cancel');
change_order((int)$ids[0],$buyer,'cancel');
check((int)one('SELECT stock FROM products WHERE id=?',[$p1])['stock']===10,'cancellation restores inventory');
rejects(function()use($ids,$buyer){change_order((int)$ids[0],$buyer,'cancel');},'repeat cancellation cannot inflate stock');

// ===== 村级自提点（2026-10-25，毕设"信息平台+按村集单"定位配套）=====
check((int)one("SELECT COUNT(*) AS n FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='user_addresses' AND COLUMN_NAME IN ('addr_type','pickup_point')")['n']===2,'pickup address columns exist');
[$pt1,$pp1]=address_normalize_type('pickup',' 柳林村村口小卖部 ');
check($pt1==='pickup' && $pp1==='柳林村村口小卖部','pickup type keeps trimmed point name');
rejects(function(){address_normalize_type('pickup','  ');},'pickup without point name rejected');
rejects(function(){address_normalize_type('pickup',str_repeat('点',61));},'oversized pickup point name rejected');
[$pt2,$pp2]=address_normalize_type('home','某自提点');
check($pt2==='home' && $pp2==='','home type clears pickup point');
[$pt3,$pp3]=address_normalize_type('bogus','某自提点');
check($pt3==='home' && $pp3==='','invalid addr_type normalized to home');
query("INSERT INTO user_addresses(user_id,receiver_name,receiver_phone,receiver_address,addr_type,pickup_point,is_default) VALUES(?,'测试买家','13800000000','测试省柳林县柳林乡柳林村','pickup','柳林村村口小卖部',0)",[$buyer]); $pickupAddress=(int)$conn->insert_id;
$pickupIds=create_orders($buyer,$p1,1,$pickupAddress,'pickup-ship-text');
$pickupOrder=one('SELECT receiver_address FROM orders WHERE id=?',[(int)$pickupIds[0]]);
check(strpos($pickupOrder['receiver_address'],'【自提点】')===0,'pickup order snapshot carries pickup flag');
change_order((int)$pickupIds[0],$buyer,'cancel');
check(strpos(file_get_contents(__DIR__.'/../addresses.php'),'address_normalize_type')!==false && strpos(file_get_contents(__DIR__.'/../checkout.php'),'【自提点】')!==false,'address pickup type wired into save and checkout rendering');
// ===== 自提点两表结构、索引与约束（2026-11-14 补，只读 information_schema）=====
// 1. 库名隔离：防止 select_db 静默失败导致所有断言查正式库
check(substr(one("SELECT DATABASE() AS d")['d'],0,10)==='shop_test_','test database is isolated shop_test_*');
// 2. pickup_points 必需列（子集匹配：加列不失败，少列/改名失败）
check((int)one("SELECT COUNT(*) AS n FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='pickup_points' AND COLUMN_NAME IN ('id','name','address','contact_person','contact_phone','status','access_token','ip_whitelist','created_at','updated_at')")['n']===10,'pickup_points has 10 required columns');
// 3. uk_token 唯一索引，且列是 access_token
check((int)one("SELECT COUNT(*) AS n FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='pickup_points' AND INDEX_NAME='uk_token' AND NON_UNIQUE=0 AND COLUMN_NAME='access_token'")['n']===1,'uk_token unique on access_token');
// 4. idx_status 普通索引，且列是 status
check((int)one("SELECT COUNT(*) AS n FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='pickup_points' AND INDEX_NAME='idx_status' AND NON_UNIQUE=1 AND COLUMN_NAME='status'")['n']===1,'idx_status non-unique on status');
// 5. order_pickups 必需列（12 个）
check((int)one("SELECT COUNT(*) AS n FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='order_pickups' AND COLUMN_NAME IN ('id','order_id','pickup_point_id','pickup_code','status','arrived_at','notified_at','delivery_mode','completed_at','completed_by','notes','created_at')")['n']===12,'order_pickups has 12 required columns');
// 6. uk_order 唯一索引 + idx_point_status 复合索引列序
check((int)one("SELECT COUNT(*) AS n FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='order_pickups' AND INDEX_NAME='uk_order' AND NON_UNIQUE=0 AND COLUMN_NAME='order_id'")['n']===1,'uk_order unique on order_id');
check(one("SELECT GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX) AS c FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='order_pickups' AND INDEX_NAME='idx_point_status'")['c']==='pickup_point_id,status,arrived_at','idx_point_status covers 3 columns in order');
// 7. 两个外键必须核到 REFERENCED_TABLE_NAME 与 REFERENCED_COLUMN_NAME
check((int)one("SELECT COUNT(*) AS n FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='order_pickups' AND ((CONSTRAINT_NAME='fk_op_order' AND REFERENCED_TABLE_NAME='orders' AND REFERENCED_COLUMN_NAME='id') OR (CONSTRAINT_NAME='fk_op_point' AND REFERENCED_TABLE_NAME='pickup_points' AND REFERENCED_COLUMN_NAME='id'))")['n']===2,'order_pickups foreign keys point to correct targets');
// 8. orders 与 user_addresses 的 pickup_point_id 均存在且可空（order_pickups 的该列是 NOT NULL，不在此条）
check((int)one("SELECT COUNT(*) AS n FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND COLUMN_NAME='pickup_point_id' AND TABLE_NAME IN ('orders','user_addresses') AND IS_NULLABLE='YES'")['n']===2,'orders and user_addresses pickup_point_id nullable');
$shopOrder=(int)$ids[1];
putenv('SHOP_DEMO_PAYMENT=0');
rejects(function()use($shopOrder,$buyer){change_order($shopOrder,$buyer,'pay');},'payment disabled unless explicitly enabled');
putenv('SHOP_DEMO_PAYMENT=1'); change_order($shopOrder,$buyer,'pay');
rejects(function()use($shopOrder,$buyer){change_order($shopOrder,$buyer,'pay');},'duplicate payment rejected');
$_SESSION['role']='merchant';
rejects(function()use($shopOrder,$other){change_order($shopOrder,$other,'ship',['express_company'=>'测试快递','express_no'=>'TEST12345']);},'another merchant cannot ship');
change_order($shopOrder,$merchant,'ship',['express_company'=>'测试快递','express_no'=>'TEST12345']);
$_SESSION['role']='user'; change_order($shopOrder,$buyer,'receive');
check(one('SELECT status FROM orders WHERE id=?',[$shopOrder])['status']==='completed','pay ship receive complete');
$item=one('SELECT * FROM order_items WHERE order_id=?',[$shopOrder]);
$firstReviewId=create_review($buyer,(int)$item['id'],5,'测试购买评价');
check((int)one('SELECT COUNT(*) AS n FROM reviews WHERE product_id=?',[$p2])['n']===1,'review persists against purchased item');
rejects(function()use($buyer,$item){create_review($buyer,(int)$item['id'],5,'重复评价');},'duplicate review prevented');
$refund=(int)create_orders($buyer,$p2,1,$address,'refund-order')[0]; change_order($refund,$buyer,'pay'); change_order($refund,$buyer,'refund',['reason'=>'测试未发货退款']);
$_SESSION['role']='merchant';
rejects(function()use($refund,$merchant){change_order($refund,$merchant,'ship',['express_company'=>'测试','express_no'=>'TEST54321']);},'refund request blocks shipment');
change_order($refund,$merchant,'refund_approve');
check(one('SELECT status FROM orders WHERE id=?',[$refund])['status']==='cancelled','demo refund closes order');
check((int)one('SELECT stock FROM products WHERE id=?',[$p2])['stock']===9,'refund restores reserved inventory once');
$_SESSION['role']='user';
$afterSaleRejected=(int)create_orders($buyer,$p2,1,$address,'after-sale-reject')[0]; change_order($afterSaleRejected,$buyer,'pay');
$_SESSION['role']='merchant'; change_order($afterSaleRejected,$merchant,'ship',['express_company'=>'测试快递','express_no'=>'TEST98765']);
$_SESSION['role']='user'; change_order($afterSaleRejected,$buyer,'receive');
rejects(function()use($afterSaleRejected,$other){change_order($afterSaleRejected,$other,'after_sale',['reason'=>'无权申请']);},'foreign buyer cannot request after-sale');
change_order($afterSaleRejected,$buyer,'after_sale',['reason'=>'商品与描述不符']);
rejects(function()use($afterSaleRejected,$buyer){change_order($afterSaleRejected,$buyer,'after_sale',['reason'=>'重复申请']);},'duplicate after-sale request rejected');
$_SESSION['role']='merchant'; change_order($afterSaleRejected,$merchant,'after_sale_reject');
check(one('SELECT status FROM after_sale_requests WHERE order_id=?',[$afterSaleRejected])['status']==='rejected','merchant can reject after-sale request');
check((int)one('SELECT stock FROM products WHERE id=?',[$p2])['stock']===8,'rejected after-sale does not restore stock');
$_SESSION['role']='user';
$afterSaleApproved=(int)create_orders($buyer,$p2,1,$address,'after-sale-approved')[0]; change_order($afterSaleApproved,$buyer,'pay');
$_SESSION['role']='merchant'; change_order($afterSaleApproved,$merchant,'ship',['express_company'=>'测试快递','express_no'=>'TEST76543']);
$_SESSION['role']='user'; change_order($afterSaleApproved,$buyer,'receive'); change_order($afterSaleApproved,$buyer,'after_sale',['reason'=>'商品存在质量问题']);
$_SESSION['role']='merchant';
rejects(function()use($afterSaleApproved,$other){change_order($afterSaleApproved,$other,'after_sale_approve');},'another merchant cannot approve after-sale');
change_order($afterSaleApproved,$merchant,'after_sale_approve');
check(one('SELECT status FROM after_sale_requests WHERE order_id=?',[$afterSaleApproved])['status']==='approved','merchant can approve after-sale request');
change_order($afterSaleApproved,$merchant,'after_sale_receive');
check(one('SELECT status FROM after_sale_requests WHERE order_id=?',[$afterSaleApproved])['status']==='refunded','demo after-sale refund completes after receipt');
check((int)one('SELECT stock FROM products WHERE id=?',[$p2])['stock']===8,'approved after-sale restores stock once');
rejects(function()use($afterSaleApproved,$merchant){change_order($afterSaleApproved,$merchant,'after_sale_receive');},'repeat after-sale receipt cannot inflate stock');
$_SESSION['role']='user';
$afterSaleOnline=(int)create_orders($buyer,$p2,1,$address,'after-sale-online')[0]; change_order($afterSaleOnline,$buyer,'pay'); query("UPDATE orders SET payment_method='online',paid_cents=1990 WHERE id=?",[$afterSaleOnline]);
$_SESSION['role']='merchant'; change_order($afterSaleOnline,$merchant,'ship',['express_company'=>'测试快递','express_no'=>'TEST65432']);
$_SESSION['role']='user'; change_order($afterSaleOnline,$buyer,'receive'); change_order($afterSaleOnline,$buyer,'after_sale',['reason'=>'线上支付退货退款']);
$_SESSION['role']='merchant'; change_order($afterSaleOnline,$merchant,'after_sale_approve');
rejects(function()use($afterSaleOnline,$merchant){change_order($afterSaleOnline,$merchant,'after_sale_receive');},'online after-sale refund without channel keys stays retryable');
check(one('SELECT status FROM after_sale_requests WHERE order_id=?',[$afterSaleOnline])['status']==='refund_failed','online-payment after-sale goes through channel refund (failure kept retryable)');
check((int)one('SELECT stock FROM products WHERE id=?',[$p2])['stock']===7,'online-payment after-sale does not restore stock until channel refund succeeds');
$_SESSION['role']='user';
$expired=(int)create_orders($buyer,$p1,1,$address,'expired-order')[0];
query('UPDATE orders SET created_at=NOW()-INTERVAL 4 HOUR WHERE id=?',[$expired]); expire_orders($buyer); expire_orders($buyer);
check(one('SELECT status FROM orders WHERE id=?',[$expired])['status']==='cancelled','expired order cancelled');
check((int)one('SELECT stock FROM products WHERE id=?',[$p1])['stock']===10,'expiry restores stock once');
query("UPDATE products SET audit_status='pending' WHERE id=?",[$p1]);
rejects(function()use($buyer,$p1,$address){create_orders($buyer,$p1,1,$address,'unapproved');},'unapproved product cannot be purchased');
query("UPDATE products SET audit_status='approved' WHERE id=?",[$p1]);
query('INSERT INTO favorites(user_id,product_id) VALUES(?,?)',[$buyer,$p1]);
check((int)one('SELECT COUNT(*) AS n FROM favorites WHERE user_id=?',[$buyer])['n']===1,'favorites persist');
// ===== SKU 商品规格：默认规格兼容、双规格分扣、抢最后一件、取消回补 =====
query("INSERT INTO products(title,price,stock,category_id,status,audit_status) VALUES('SKU测试商品','50.00',99,?,1,'approved')",[$category]); $pSku=(int)$conn->insert_id;
query('INSERT INTO product_skus(product_id,sku_name,price_cents,stock) VALUES(?,?,?,?),(?,?,?,?)',[$pSku,'规格甲',1000,5,$pSku,'规格乙',2000,1]);
$skuA=(int)one('SELECT id FROM product_skus WHERE product_id=? AND sku_name=?',[$pSku,'规格甲'])['id'];
$skuB=(int)one('SELECT id FROM product_skus WHERE product_id=? AND sku_name=?',[$pSku,'规格乙'])['id'];
$legacyOrder=(int)create_orders($buyer,$p1,1,$address,'sku-legacy')[0];
$legacyItem=one('SELECT * FROM order_items WHERE order_id=?',[$legacyOrder]);
change_order($legacyOrder,$buyer,'cancel');
check($legacyItem['sku_id']===null && $legacyItem['sku_name']===null,'single-spec product keeps default behavior');
$skuOrder=(int)create_orders($buyer,$pSku,2,$address,'sku-order',0,$skuA)[0];
$skuItem=one('SELECT * FROM order_items WHERE order_id=?',[$skuOrder]);
check((int)one('SELECT stock FROM product_skus WHERE id=?',[$skuA])['stock']===3 && (int)one('SELECT stock FROM product_skus WHERE id=?',[$skuB])['stock']===1 && (int)$skuItem['sku_id']===$skuA && $skuItem['sku_name']==='规格甲' && $skuItem['price']==='10.00','dual-spec checkout deducts only the selected SKU');
$raceWinner=(int)create_orders($buyer,$pSku,1,$address,'sku-race-winner',0,$skuB)[0];
$raceLost=false;
try { create_orders($buyer,$pSku,1,$address,'sku-race-loser',0,$skuB); } catch (DomainException $e) { $raceLost=true; }
check($raceLost && (int)one('SELECT stock FROM product_skus WHERE id=?',[$skuB])['stock']===0 && (int)one('SELECT COUNT(*) AS n FROM order_items WHERE sku_id=?',[$skuB])['n']===1,'concurrent buy of last SKU item allows only one order');
change_order($raceWinner,$buyer,'cancel'); change_order($skuOrder,$buyer,'cancel');
check((int)one('SELECT stock FROM product_skus WHERE id=?',[$skuA])['stock']===5 && (int)one('SELECT stock FROM product_skus WHERE id=?',[$skuB])['stock']===1 && (int)one('SELECT stock FROM products WHERE id=?',[$pSku])['stock']===99,'cancellation restores stock to the matching SKU');
// ===== SKU 规格图片：下单快照、无图 NULL、清除后回退商品主图 =====
query("UPDATE product_skus SET image_url='uploads/sku-a.jpg' WHERE id=?",[$skuA]);
$imgOrder=(int)create_orders($buyer,$pSku,1,$address,'sku-image-order',0,$skuA)[0];
$imgItem=one('SELECT * FROM order_items WHERE order_id=?',[$imgOrder]);
check($imgItem['sku_image']==='uploads/sku-a.jpg','sku image url snapshotted into order_items');
$noImgOrder=(int)create_orders($buyer,$pSku,1,$address,'sku-noimage-order',0,$skuB)[0];
$noImgItem=one('SELECT * FROM order_items WHERE order_id=?',[$noImgOrder]);
check($noImgItem['sku_image']===null,'sku without image snapshots NULL');
change_order($imgOrder,$buyer,'cancel'); change_order($noImgOrder,$buyer,'cancel');
query("UPDATE products SET image_url='uploads/main.jpg' WHERE id=?",[$pSku]);
query("UPDATE product_skus SET image_url=NULL WHERE id=?",[$skuA]);
$clearedOrder=(int)create_orders($buyer,$pSku,1,$address,'sku-cleared-order',0,$skuA)[0];
$clearedItem=one('SELECT i.*,COALESCE(i.sku_image,i.product_image,p.image_url) AS display_image FROM order_items i LEFT JOIN products p ON p.id=i.product_id WHERE i.order_id=?',[$clearedOrder]);
check($clearedItem['sku_image']===null && $clearedItem['display_image']==='uploads/main.jpg','cleared sku image falls back to product main image');
change_order($clearedOrder,$buyer,'cancel');
// ===== 售后退货物流：已发货申请售后→批准→买家填退货单→商户确认收货（SKU 只回补一次、订单联动置已完成） =====
query("INSERT INTO products(title,price,stock,category_id,shop_id,status,audit_status) VALUES('售后SKU商品','20.00',9,?,?,1,'approved')",[$category,$shop]); $pAfterSale=(int)$conn->insert_id;
query('INSERT INTO product_skus(product_id,sku_name,price_cents,stock) VALUES(?,?,?,?)',[$pAfterSale,'售后规格',2000,3]);
$skuAfterSale=(int)$conn->insert_id;
$_SESSION=['user_id'=>$buyer,'role'=>'user'];
$afterSaleShipOrder=(int)create_orders($buyer,$pAfterSale,1,$address,'after-sale-ship',0,$skuAfterSale)[0]; change_order($afterSaleShipOrder,$buyer,'pay');
$_SESSION['role']='merchant'; change_order($afterSaleShipOrder,$merchant,'ship',['express_company'=>'测试快递','express_no'=>'SHIP111222']);
$_SESSION['role']='user'; change_order($afterSaleShipOrder,$buyer,'after_sale',['reason'=>'七天内申请退货退款']);
$_SESSION['role']='merchant'; change_order($afterSaleShipOrder,$merchant,'after_sale_approve');
$_SESSION['role']='user';
rejects(function()use($afterSaleShipOrder,$other){change_order($afterSaleShipOrder,$other,'after_sale_ship',['return_express_company'=>'测试快递','return_express_no'=>'RET123456']);},'foreign buyer cannot submit return logistics');
change_order($afterSaleShipOrder,$buyer,'after_sale_ship',['return_express_company'=>'测试快递','return_express_no'=>'RET123456']);
$shipRequest=one('SELECT * FROM after_sale_requests WHERE order_id=?',[$afterSaleShipOrder]);
check($shipRequest['return_express_company']==='测试快递' && $shipRequest['return_express_no']==='RET123456','buyer can submit return express after approval');
$_SESSION['role']='merchant'; change_order($afterSaleShipOrder,$merchant,'after_sale_receive');
check((int)one('SELECT stock FROM product_skus WHERE id=?',[$skuAfterSale])['stock']===3 && (int)one('SELECT stock FROM products WHERE id=?',[$pAfterSale])['stock']===9 && one('SELECT status FROM orders WHERE id=?',[$afterSaleShipOrder])['status']==='cancelled','return receipt restores SKU stock exactly once and closes refunded order as cancelled');
rejects(function()use($afterSaleShipOrder,$merchant){change_order($afterSaleShipOrder,$merchant,'after_sale_receive');},'repeat return receipt rejected after status change');
rejects(function()use($afterSaleRejected,$buyer){change_order($afterSaleRejected,$buyer,'after_sale_ship',['return_express_company'=>'测试快递','return_express_no'=>'RET000001']);},'return logistics rejected after after-sale refusal');
// 已完成订单同样可走售后全流程（申请→批准→填退货单→确认收货）
$_SESSION['role']='user';
$afterSaleDone=(int)create_orders($buyer,$pAfterSale,1,$address,'after-sale-done',0,$skuAfterSale)[0]; change_order($afterSaleDone,$buyer,'pay');
$_SESSION['role']='merchant'; change_order($afterSaleDone,$merchant,'ship',['express_company'=>'测试快递','express_no'=>'SHIP333444']);
$_SESSION['role']='user'; change_order($afterSaleDone,$buyer,'receive'); change_order($afterSaleDone,$buyer,'after_sale',['reason'=>'完成后申请退货']);
$_SESSION['role']='merchant'; change_order($afterSaleDone,$merchant,'after_sale_approve');
$_SESSION['role']='user'; change_order($afterSaleDone,$buyer,'after_sale_ship',['return_express_company'=>'测试快递','return_express_no'=>'RET555666']);
$_SESSION['role']='merchant'; change_order($afterSaleDone,$merchant,'after_sale_receive');
check(one('SELECT status FROM after_sale_requests WHERE order_id=?',[$afterSaleDone])['status']==='refunded' && (int)one('SELECT stock FROM product_skus WHERE id=?',[$skuAfterSale])['stock']===3,'completed order can go through after-sale');
check((int)one('SELECT COUNT(*) AS n FROM refund_requests')['n']===1,'after-sale flows do not affect refund-rate statistics');
// ===== 退款返还积分抵扣 + 退货退款不积累等级（2026-10-16 口径修复回归）=====
$rpUser=insert_user('qa_refund_points','user');
query("INSERT INTO user_addresses(user_id,receiver_name,receiver_phone,receiver_address,is_default) VALUES(?,'积分退款买家','13800000004','测试省测试市积分退款地址',1)",[$rpUser]); $rpAddress=(int)$conn->insert_id;
query("UPDATE users SET points=1000 WHERE id=?",[$rpUser]);
query("INSERT INTO products(title,price,stock,category_id,shop_id,status,audit_status) VALUES('积分退款商品','100.00',5,?,?,1,'approved')",[$category,$shop]); $pRP=(int)$conn->insert_id;
// 仅退款：支付扣 1000 分（10% 上限），商家同意退款后积分返还
$rpOrder1=(int)create_orders($rpUser,$pRP,1,$rpAddress,'rp-refund',0,0,1)[0]; change_order($rpOrder1,$rpUser,'pay');
check((int)one('SELECT points FROM users WHERE id=?',[$rpUser])['points']===0 && (int)one('SELECT points_paid FROM orders WHERE id=?',[$rpOrder1])['points_paid']===1000,'payment deducts points deduction balance to zero');
change_order($rpOrder1,$rpUser,'refund',['reason'=>'不想要了']);
$_SESSION['role']='merchant'; change_order($rpOrder1,$merchant,'refund_approve');
check((int)one('SELECT points FROM users WHERE id=?',[$rpUser])['points']===1000 && one('SELECT id FROM points_log WHERE user_id=? AND type=\'pay\' AND ref_id=? AND change_points=1000',[$rpUser,$rpOrder1])!==null,'approved refund returns the points deduction');
// 退货退款：shipped 订单售后完成 → 订单闭环 cancelled、不积累等级消费、积分返还
$_SESSION=['user_id'=>$rpUser,'role'=>'user'];
$rpOrder2=(int)create_orders($rpUser,$pRP,1,$rpAddress,'rp-aftersale',0,0,1)[0]; change_order($rpOrder2,$rpUser,'pay');
$_SESSION['role']='merchant'; change_order($rpOrder2,$merchant,'ship',['express_company'=>'测试快递','express_no'=>'RP000001']);
$_SESSION=['user_id'=>$rpUser,'role'=>'user']; change_order($rpOrder2,$rpUser,'after_sale',['reason'=>'质量问题退货']);
$_SESSION['role']='merchant'; change_order($rpOrder2,$merchant,'after_sale_approve');
$_SESSION=['user_id'=>$rpUser,'role'=>'user']; change_order($rpOrder2,$rpUser,'after_sale_ship',['return_express_company'=>'测试快递','return_express_no'=>'RPRET001']);
$_SESSION['role']='merchant'; change_order($rpOrder2,$merchant,'after_sale_receive');
check(one('SELECT status FROM orders WHERE id=?',[$rpOrder2])['status']==='cancelled' && (int)one('SELECT total_spent_cents FROM users WHERE id=?',[$rpUser])['total_spent_cents']===0 && (int)one('SELECT points FROM users WHERE id=?',[$rpUser])['points']===1000,'after-sale refund closes order without level accrual and returns points');
$_SESSION=['user_id'=>$buyer,'role'=>'user'];
// ===== 评价升级 + 搜索联想：追评唯一性 / 商家回复仅一次 / 晒图 3 张上限 / 联想接口未登录可用 =====
append_review($buyer,(int)$item['id'],'使用一个月后追加评价：依然很好用');
rejects(function()use($buyer,$item){append_review($buyer,(int)$item['id'],'第二次追评');},'each first review allows only one follow-up');
merchant_reply_review($merchant,$firstReviewId,'感谢您的评价，我们会持续改进');
rejects(function()use($merchant,$firstReviewId){merchant_reply_review($merchant,$firstReviewId,'重复回复');},'merchant can reply to a review only once');
$fourImages=['name'=>['a.jpg','b.jpg','c.jpg','d.jpg'],'type'=>['image/jpeg','image/jpeg','image/jpeg','image/jpeg'],'tmp_name'=>['','','',''],'error'=>[0,0,0,0],'size'=>[100,100,100,100]];
rejects(function()use($fourImages){validate_review_images($fourImages);},'review allows at most 3 images');
$_SESSION=[];
query('INSERT INTO search_logs(keyword) VALUES("联想测试词"),("联想测试词"),("联想测试词")');
$suggestJson=json_encode(search_suggest_words('联想测试'),JSON_UNESCAPED_UNICODE);
check(json_decode($suggestJson,true)===['联想测试词'],'search suggest returns valid JSON keyword list without login');
$_SESSION=['user_id'=>$buyer,'role'=>'user'];
// ===== 订单留言：权限、内容校验、未读计数与已读状态 =====
$_SESSION=['user_id'=>$buyer,'role'=>'user'];
$msgOrder=(int)create_orders($buyer,$p2,1,$address,'message-order')[0]; change_order($msgOrder,$buyer,'pay');
rejects(function()use($msgOrder,$other){send_order_message($msgOrder,$other,'无关买家尝试留言');},'foreign buyer cannot message the order');
rejects(function()use($msgOrder,$buyer){send_order_message($msgOrder,$buyer,'短');},'too-short order message rejected');
rejects(function()use($msgOrder,$buyer){send_order_message($msgOrder,$buyer,str_repeat('长',501));},'too-long order message rejected');
send_order_message($msgOrder,$buyer,'买家留言：请尽快处理我的订单');
$_SESSION['role']='merchant';
rejects(function()use($msgOrder,$other){send_order_message($msgOrder,$other,'无关商家尝试留言');},'foreign merchant cannot message the order');
send_order_message($msgOrder,$merchant,'商家回复：已收到您的留言');
check(order_message_unread_counts([$msgOrder],'buyer')===[ $msgOrder=>1],'buyer sees one unread merchant message');
check(order_message_unread_counts([$msgOrder],'merchant')===[ $msgOrder=>1],'merchant sees one unread buyer message');
order_message_mark_read($msgOrder,'buyer');
check(order_message_unread_counts([$msgOrder],'buyer')===[],'read message no longer counted as unread');
check(order_message_unread_counts([$msgOrder],'merchant')===[ $msgOrder=>1],'marking buyer read does not affect merchant unread');
order_message_mark_read($msgOrder,'merchant');
check(order_message_unread_counts([$msgOrder],'merchant')===[],'merchant unread cleared after reading');
$_SESSION=['user_id'=>$buyer,'role'=>'user'];
$_SESSION=['user_id'=>$buyer,'role'=>'user'];
$backendOrder=(int)create_orders($buyer,$p2,1,$address,'backend-order')[0];change_order($backendOrder,$buyer,'pay');
$_SESSION['role']='admin';
rejects(function()use($backendOrder,$admin){change_order($backendOrder,$admin,'ship',['express_company'=>'测试','express_no'=>'TEST112233']);},'legacy front administrator cannot manage orders');
define('ADMIN_ORDER_CONTEXT',true);
$_SESSION['admin']=['id'=>$operatorId];refresh_admin_session();
change_order($backendOrder,0,'ship',['express_company'=>'测试','express_no'=>'TEST112233']);
check(one('SELECT status FROM orders WHERE id=?',[$backendOrder])['status']==='shipped','independent order administrator can ship');
check((int)one("SELECT COUNT(*) n FROM admin_audit_logs WHERE action='order.ship' AND target_id=?",[(string)$backendOrder])['n']===1,'backend shipment writes audit record');
send_order_message($backendOrder,0,'平台管理员介入沟通');
$adminMessage=one("SELECT * FROM order_messages WHERE order_id=? AND sender_role='admin'",[$backendOrder]);
check($adminMessage && (int)$adminMessage['sender_id']===$operatorId,'admin message records backend admin identity');
check(order_message_unread_counts([$backendOrder],'buyer')===[ $backendOrder=>1],'buyer sees unread admin message');
check(order_message_unread_counts([$backendOrder],'admin')===[],'admin sees no unread own message');
order_message_mark_read($backendOrder,'admin');
check(order_message_unread_counts([$backendOrder],'admin')===[],'admin unread stays empty after reading buyer messages');
rejects(function()use($backendOrder,$admin){send_order_message($backendOrder,$admin,'旧前台管理员尝试留言');},'legacy front administrator cannot message orders');
query('DELETE rp FROM admin_role_permissions rp JOIN admin_permissions p ON p.id=rp.permission_id JOIN admin_users a ON a.role_id=rp.role_id WHERE a.id=? AND p.permission_code=?',[$operatorId,'order.refund']);refresh_admin_session();
check(!admin_has_permission('order.refund'),'revoked permission takes effect immediately');
$_SESSION['admin']['must_change_password']=1;
rejects(function()use($backendOrder){change_order($backendOrder,0,'after_sale_approve');},'forced password reset cannot execute backend actions');
// ===== 消息中心 / 商户对账单 / 限时特价与限购 =====
$_SESSION=['user_id'=>$buyer,'role'=>'user'];
// 1) notify 各触发点写入（领券、发货带运单号、退款审批、买家留言→商户、商户回复→买家）
$claimCouponId=(int)one('SELECT id FROM coupons WHERE title=? LIMIT 1',['满50减5'])['id'];
coupon_claim($buyer,$claimCouponId);
$notifyOrder=(int)create_orders($buyer,$p2,1,$address,'notify-order')[0]; change_order($notifyOrder,$buyer,'pay');
$_SESSION['role']='merchant'; change_order($notifyOrder,$merchant,'ship',['express_company'=>'测试快递','express_no'=>'NOTIFY001']);
$refundNotifyOrder=(int)create_orders($buyer,$p2,1,$address,'notify-refund')[0]; change_order($refundNotifyOrder,$buyer,'pay');
change_order($refundNotifyOrder,$buyer,'refund',['reason'=>'通知测试用的退款申请']);
change_order($refundNotifyOrder,$merchant,'refund_approve');
send_order_message($notifyOrder,$buyer,'买家留言：通知中心触发测试');
send_order_message($notifyOrder,$merchant,'商家回复：通知中心触发测试');
check(one("SELECT id FROM user_notifications WHERE user_id=? AND type='coupon'",[$buyer])!==null
    && one("SELECT id FROM user_notifications WHERE user_id=? AND type='order' AND title LIKE '%NOTIFY001%'",[$buyer])!==null
    && one("SELECT id FROM user_notifications WHERE user_id=? AND type='refund'",[$buyer])!==null
    && one("SELECT id FROM user_notifications WHERE user_id=? AND type='message' AND body LIKE '%买家留言：通知中心触发测试%'",[$merchant])!==null
    && one("SELECT id FROM user_notifications WHERE user_id=? AND type='message' AND body LIKE '%商家回复：通知中心触发测试%'",[$buyer])!==null,
    'all notify trigger points write notifications');
// 2) 限时特价：区间内结算用特价，时段外回退原价
$_SESSION=['user_id'=>$buyer,'role'=>'user'];
query("INSERT INTO products(title,price,stock,category_id,shop_id,status,audit_status,flash_price_cents,flash_start,flash_end,limit_per_user) VALUES('特价限购商品','40.00',50,?,?,1,'approved',2500,NOW() - INTERVAL 1 HOUR,NOW() + INTERVAL 1 HOUR,2)",[$category,$shop]); $pFlash=(int)$conn->insert_id;
$flashActive=(int)create_orders($buyer,$pFlash,1,$address,'flash-active')[0];
query('UPDATE products SET flash_end=NOW() - INTERVAL 1 MINUTE WHERE id=?',[$pFlash]);
$flashExpired=(int)create_orders($buyer,$pFlash,1,$address,'flash-expired')[0];
check(one('SELECT price FROM order_items WHERE order_id=?',[$flashActive])['price']==='25.00' && one('SELECT price FROM order_items WHERE order_id=?',[$flashExpired])['price']==='40.00',
    'flash price applies inside window and original price outside');
// 3) 限购边界：恰好等于限额可下单
$limitBuyer=insert_user('qa_limit_buyer','user');
query('INSERT INTO user_addresses(user_id,receiver_name,receiver_phone,receiver_address,is_default) VALUES(?,\'限购买家\',\'13800000000\',\'测试省测试市测试地址\',1)',[$limitBuyer]); $limitAddress=(int)$conn->insert_id;
$limitOrder=(int)create_orders($limitBuyer,$pFlash,2,$limitAddress,'limit-boundary')[0];
check((int)one('SELECT COUNT(*) AS n FROM order_items WHERE order_id=?',[$limitOrder])['n']===1 && (int)one('SELECT quantity FROM order_items WHERE order_id=?',[$limitOrder])['quantity']===2,
    'purchase exactly at per-user limit is allowed');
// 4) 限购超量：下单被拒且未扣库存
$stockBefore=(int)one('SELECT stock FROM products WHERE id=?',[$pFlash])['stock'];
$overRejected=false;
try { create_orders($limitBuyer,$pFlash,1,$limitAddress,'limit-over'); } catch (DomainException $e) { $overRejected=true; }
check($overRejected && (int)one('SELECT stock FROM products WHERE id=?',[$pFlash])['stock']===$stockBefore && (int)one('SELECT COUNT(*) AS n FROM orders WHERE checkout_token=?',['limit-over'])['n']===0,
    'purchase above per-user limit rejected without deducting stock');
// 5) 对账单 CSV：列头与汇总行
$csv=shop_statement_rows($shop,date('Y-m'));
$expected=one("SELECT COUNT(*) AS n,COALESCE(ROUND(SUM(total_amount-discount_amount)*100),0) AS paid FROM orders WHERE shop_id=? AND status IN ('paid','shipped','completed','cancelled') AND NOT (status='cancelled' AND paid_at IS NULL) AND created_at>=? AND created_at<?",
    [$shop,date('Y-m-01 00:00:00'),date('Y-m-d H:i:s',strtotime(date('Y-m-01').' +1 month'))]);
$summaryRow=null; $lastRow=null;
foreach($csv as $csvRow){ if(($csvRow[0]??'')==='汇总') $summaryRow=$csvRow; if(($csvRow[0]??'')==='净销售额（实付 − 退款）') $lastRow=$csvRow; }
// 退款额独立用 SQL 复核（不照抄实现口径）：仅退款 approved / 退货退款 refunded 都算整单已退
$expectedRefund=one("SELECT COALESCE(ROUND(SUM(o.total_amount-o.discount_amount)*100),0) AS r FROM orders o
    LEFT JOIN refund_requests r ON r.order_id=o.id LEFT JOIN after_sale_requests a ON a.order_id=o.id
    WHERE o.shop_id=? AND o.status IN ('paid','shipped','completed','cancelled') AND o.created_at>=? AND o.created_at<?
    AND (r.status='approved' OR a.status='refunded')",
    [$shop,date('Y-m-01 00:00:00'),date('Y-m-d H:i:s',strtotime(date('Y-m-01').' +1 month'))]);
$expectedCommission=one("SELECT COALESCE(SUM(o.commission_cents),0) AS c FROM orders o
    LEFT JOIN refund_requests r ON r.order_id=o.id LEFT JOIN after_sale_requests a ON a.order_id=o.id
    WHERE o.shop_id=? AND o.status IN ('paid','shipped','completed','cancelled') AND o.created_at>=? AND o.created_at<?
    AND o.paid_at IS NOT NULL AND (r.status IS NULL OR r.status<>'approved') AND (a.status IS NULL OR a.status<>'refunded')",
    [$shop,date('Y-m-01 00:00:00'),date('Y-m-d H:i:s',strtotime(date('Y-m-01').' +1 month'))]);
check($csv[0]===['订单号','下单时间','支付时间','订单状态','商品合计（元）','优惠金额（元）','实付金额（元）','佣金（元）','退款情况','运单号']
    && (int)trim($summaryRow[1])===(int)$expected['n'] && $summaryRow[6]==="\t".money((int)$expected['paid'])
    && $summaryRow[7]==="\t".money((int)$expectedCommission['c'])
    && $summaryRow[8]==="\t".money((int)$expectedRefund['r'])
    && $lastRow[0]==='净销售额（实付 − 退款）' && $lastRow[1]==="\t".money((int)$expected['paid'] - (int)$expectedRefund['r']),
    'statement csv header and summary row correct');
// ===== 邮箱验证码登录（注册/登录二合一）+ 企业/商户注册事务 =====
require_once __DIR__.'/../lib/email_login.php';
require_once __DIR__.'/../lib/account.php';
// 测试环境无法真实外发：用环境变量覆盖为不可达 SMTP（mailer 优先读 env），触发现有容错——发送失败不影响验证码落库
putenv('SMTP_HOST=smtp.invalid.test');putenv('SMTP_PORT=25');putenv('SMTP_USER=qa');putenv('SMTP_PASS=qa');putenv('MAIL_FROM=qa@example.com');
// 1) 新邮箱验证码登录自动建号（验证码真实落库；测试改写 code_hash 造已知码完成校验）
$emailNew='qa_elogin_'.bin2hex(random_bytes(3)).'@example.com';
check(email_login_issue($emailNew)==='sent','email login code issued and persisted despite smtp failure');
$codeRow=one('SELECT id FROM email_login_codes WHERE email=? ORDER BY id DESC LIMIT 1',[$emailNew]);
$known=str_pad((string)random_int(0,999999),6,'0',STR_PAD_LEFT);
query('UPDATE email_login_codes SET code_hash=? WHERE id=?',[hash('sha256',$known),(int)$codeRow['id']]);
check(email_login_verify($emailNew,$known)==='ok','known email login code verifies via hash and is consumed');
$emailUser=email_login_find_or_create($emailNew);
check((int)$emailUser['id']>0 && $emailUser['email']===$emailNew && $emailUser['role']==='user' && strpos($emailUser['username'],'qa_elogin_')===0,'email login auto-creates account for unregistered email');
// 2) 错误验证码拒绝并累计失败次数
$emailWrong='qa_ewrong_'.bin2hex(random_bytes(3)).'@example.com';
email_login_issue($emailWrong);
$wrongRow=one('SELECT id FROM email_login_codes WHERE email=? ORDER BY id DESC LIMIT 1',[$emailWrong]);
query('UPDATE email_login_codes SET code_hash=? WHERE id=?',[hash('sha256','123456'),(int)$wrongRow['id']]);
check(email_login_verify($emailWrong,'654321')==='invalid','wrong email login code rejected');
check((int)one('SELECT failed_attempts FROM email_login_codes WHERE id=?',[(int)$wrongRow['id']])['failed_attempts']===1,'wrong email login code attempt is counted');
// 3) 60 秒限发
$emailRate='qa_erate_'.bin2hex(random_bytes(3)).'@example.com';
check(email_login_issue($emailRate)==='sent','first email login code request allowed');
check(email_login_issue($emailRate)==='rate_limited','resend within 60 seconds rejected');
check((int)one('SELECT COUNT(*) AS n FROM email_login_codes WHERE email=?',[$emailRate])['n']===1,'rate limit inserts no duplicate code rows');
// 4) 企业/商户注册：成功路径（merchant 账号 + status=1 店铺 + 新人券）与回滚完整性
$bizName='qa_biz_'.bin2hex(random_bytes(3));$bizEmail=$bizName.'@example.com';
$merchantRegId=register_merchant_account($bizName,$bizEmail,'Passw0rd123','QA企业店铺','13800000000','地方特产零售');
$regUser=one('SELECT role FROM users WHERE id=?',[$merchantRegId]);
$regShop=one('SELECT shop_name,status,business_scope FROM shops WHERE user_id=?',[$merchantRegId]);
check($regUser['role']==='merchant' && $regShop!==null && (int)$regShop['status']===1 && $regShop['shop_name']==='QA企业店铺' && $regShop['business_scope']==='地方特产零售','merchant registration creates merchant user and shop atomically');
check(one('SELECT id FROM user_coupons WHERE user_id=?',[$merchantRegId])!==null,'merchant registration grants new-user coupon');
// 把新人券领光再注册：发券一步失败，事务整体回滚，不残留 users 行
query('UPDATE coupons SET claimed_count=total_count WHERE is_newuser=1');
$bizName2='qa_biz2_'.bin2hex(random_bytes(3));
$rolledBack=false;
try { register_merchant_account($bizName2,$bizName2.'@example.com','Passw0rd123','QA企业店铺二','13800000001','数码'); } catch (Throwable $e) { $rolledBack=true; }
check($rolledBack && one('SELECT id FROM users WHERE username=?',[$bizName2])===null,'merchant registration rollback leaves no orphan users row');
check(one('SELECT id FROM shops WHERE user_id=(SELECT id FROM users WHERE username=?)',[$bizName2])===null,'merchant registration rollback leaves no orphan shops row');
// 5) 账号登录支持邮箱作为标识
$emailAcct='qa_acct_'.bin2hex(random_bytes(3)).'@example.com';
query('UPDATE users SET email=? WHERE id=?',[$emailAcct,$buyer]);
$foundAcct=find_user_by_login_identifier($emailAcct);
check($foundAcct!==null && (int)$foundAcct['id']===$buyer,'account login accepts email identifier');
check(find_user_by_login_identifier('qa_buyer')!==null,'account login still accepts username identifier');
// ===== 管理后台登录安全加固 =====
// 6) IP 白名单：非白名单 IP 访问后台一律 404（函数级断言，伪造 REMOTE_ADDR，不依赖真实 HTTP 头）
$origRemoteAddr=$_SERVER['REMOTE_ADDR'] ?? null;
$_SERVER['REMOTE_ADDR']='203.0.113.66';
check(admin_ip_allowed()===false,'admin panel rejects non-whitelisted IP (entry guard returns 404)');
$_SERVER['REMOTE_ADDR']=' 127.0.0.1 ';
check(admin_ip_allowed()===true,'admin panel allows whitelisted loopback IPv4 (trimmed exact match)');
$_SERVER['REMOTE_ADDR']='::1';
check(admin_ip_allowed()===true,'admin panel allows whitelisted loopback IPv6');
if ($origRemoteAddr===null) unset($_SERVER['REMOTE_ADDR']); else $_SERVER['REMOTE_ADDR']=$origRemoteAddr;
// 7) 管理员连续 3 次密码错误锁 24 小时，未达 3 次不锁
query("INSERT INTO admin_users(username,password,role_id) SELECT 'qa_lock',?,id FROM admin_roles WHERE role_code='order_manager'",[password_hash('LockTest#2026!',PASSWORD_DEFAULT)]);
$lockId=(int)$conn->insert_id;
$lockRow=one('SELECT * FROM admin_users WHERE id=?',[$lockId]);
check(admin_record_login_failure($lockRow)===false && admin_record_login_failure(one('SELECT * FROM admin_users WHERE id=?',[$lockId]))===false,'two wrong passwords do not lock admin account');
check((int)one('SELECT failed_attempts FROM admin_users WHERE id=?',[$lockId])['failed_attempts']===2,'failed attempts counted before lock');
check(admin_record_login_failure(one('SELECT * FROM admin_users WHERE id=?',[$lockId]))===true,'third consecutive wrong password locks admin account');
$lockRow=one('SELECT * FROM admin_users WHERE id=?',[$lockId]);
check(admin_lock_remaining($lockRow)>23*3600 && (int)$lockRow['failed_attempts']===0,'admin lock window is about 24 hours and counter resets');
// 8) 敏感操作二次确认：错误密码不执行且审计有记录
query('UPDATE admin_users SET password=? WHERE id=?',[password_hash('Confirm#2026!',PASSWORD_DEFAULT),$superId]);
$_SESSION['admin']=['id'=>$superId];refresh_admin_session();
$confirmProductId=(int)one("SELECT id FROM products WHERE status=1 ORDER BY id LIMIT 1")['id'];
check(admin_confirm_password_valid('wrong-confirm-password','product',$confirmProductId)===false,'sensitive operation blocked when confirm password is wrong (delete/off would not execute)');
check(one("SELECT id FROM admin_audit_logs WHERE action='admin.confirm.failed' AND target_type='product' AND target_id=? AND status='failure'",[$confirmProductId])!==null,'failed sensitive-operation confirmation is audited');
check(admin_confirm_password_valid('Confirm#2026!')===true,'sensitive operation allowed when confirm password matches current admin');
// 9) 前台登录页不再暴露后台登录入口
check(strpos(file_get_contents(__DIR__.'/../user_login.php'),'admin/login.php')===false,'front login page no longer exposes admin login link');
// 10) 登录/注册页 Canvas 天空背景：js/sky.js 存在且两页面均引用；auth.css 无旧流星/极光/彗星 CSS 动画残留
$skyJs=file_exists(__DIR__.'/../js/sky.js');
$loginHtml=file_get_contents(__DIR__.'/../user_login.php');
$registerHtml=file_get_contents(__DIR__.'/../register.php');
check($skyJs && strpos($loginHtml,'js/sky.js')!==false && strpos($registerHtml,'js/sky.js')!==false,'js/sky.js exists and both auth pages include it');
$authCss=file_get_contents(__DIR__.'/../css/auth.css');
check(strpos($authCss,'@keyframes meteorFly')===false && strpos($authCss,'@keyframes aurora')===false && strpos($authCss,'@keyframes cometFly')===false && strpos($authCss,'@keyframes cometGlow')===false && strpos($authCss,'@keyframes twinkle')===false,'auth.css has no meteor/aurora/comet/twinkle CSS animation residue');
// 11) 首页深空 Hero 恢复：引用 sky.js 且含 Hero 容器，但无三栏布局残留
$indexHtml=file_get_contents(__DIR__.'/../views/index.php');
check(strpos($indexHtml,'js/sky.js')!==false && strpos($indexHtml,'home-hero')!==false && strpos($indexHtml,'hero-brand')!==false
    && strpos($indexHtml,'home-grid')===false && strpos($indexHtml,'cat-panel')===false && strpos($indexHtml,'side-rail')===false,
    'homepage includes sky.js and hero banner without three-column layout residue');
// ===== 购物车凑单满减提示（复用 coupons_for_user，门槛最低券 + 差额/可省计算） =====
// buyer 已领「满50减5」（discount 500 / min_spend 5000）且未使用；购物车放 1 件 ¥19.90
query('INSERT INTO cart(user_id,product_id,quantity) VALUES(?,?,1)',[$buyer,$p1]);
$hintGap=coupon_threshold_hint($buyer,1990);
check($hintGap!==null && !$hintGap['met'] && $hintGap['gap_cents']===3010 && $hintGap['threshold_cents']===5000 && $hintGap['progress']===40 && $hintGap['coupon']['title']==='满50减5','cart coupon hint computes gap, threshold and progress below threshold');
$hintMet=coupon_threshold_hint($buyer,5970);
check($hintMet['met'] && $hintMet['save_cents']===500 && $hintMet['progress']===100,'cart coupon hint reports savings once threshold met');
$hintZero=coupon_threshold_hint($buyer,0);
check($hintZero!==null && !$hintZero['met'] && $hintZero['gap_cents']===5000 && $hintZero['progress']===0,'hint handles zero cart total with full gap and zero progress');
check(coupon_threshold_hint($other,5970)===null,'user without coupons gets no cart hint');
query('DELETE FROM cart WHERE user_id=?',[$buyer]);
check(strpos(file_get_contents(__DIR__.'/../views/cart.php'),'coupon-hint')!==false && strpos(file_get_contents(__DIR__.'/../css/shop.css'),'coupon-progress')!==false,'cart page renders coupon hint banner with progress bar styles');
// ===== 收藏商品降价提醒（改价低于原价→收藏用户各一条站内通知，同轮不重复） =====
$p1Row=one('SELECT * FROM products WHERE id=?',[$p1]); // 平台测试商品 ¥19.90，仅 buyer 收藏
check(notify_price_drop($p1Row,1500)===1,'price drop notifies every favoriting user once');
$dropNotice=one("SELECT * FROM user_notifications WHERE user_id=? AND type='price' ORDER BY id DESC LIMIT 1",[$buyer]);
check($dropNotice!==null && strpos($dropNotice['body'],'《平台测试商品》降价了：原价 19.90 元 → 现价 15.00 元')!==false && $dropNotice['link']==='detail.php?id='.$p1,'price drop notification body and product link correct');
check(notify_price_drop($p1Row,1990)===0 && notify_price_drop($p1Row,2500)===0,'no notification when price unchanged or raised');
check((int)one("SELECT COUNT(*) AS n FROM user_notifications WHERE user_id=? AND type='price'",[$buyer])['n']===1,'one price-drop round writes exactly one notification per favoriting user');
// ===== 商品浏览足迹（登录写入不去重、展示按商品最新去重、未登录不写入） =====
check(record_browsing($buyer,$p1)===true,'logged-in detail view inserts browsing footprint');
check(record_browsing($buyer,$p1)===true,'repeat view inserts another row without dedup on write');
check(record_browsing(0,$p1)===false && record_browsing($buyer,0)===false && (int)one('SELECT COUNT(*) AS n FROM user_browsing WHERE product_id=?',[$p1])['n']===2,'guest or invalid product writes no footprint');
query('INSERT INTO user_browsing(user_id,product_id,viewed_at) VALUES(?,?,NOW() - INTERVAL 2 MINUTE)',[$buyer,$p2]);
query('INSERT INTO user_browsing(user_id,product_id,viewed_at) VALUES(?,?,NOW())',[$buyer,$p2]);
query('UPDATE user_browsing SET viewed_at = NOW() - INTERVAL 2 MINUTE WHERE product_id=?',[$p1]); // p2 最新浏览在前
$history=browsing_history($buyer);
check(count($history)===2,'browsing history shows each product once');
check((int)$history[0]['product_id']===$p2 && $history[0]['title']==='店铺测试商品' && $history[0]['price']==='30.10','history orders by latest view and joins product name/price');
query("UPDATE products SET audit_status='pending' WHERE id=?",[$p1]);
check(count(browsing_history($buyer))===1,'unapproved products hidden from browsing history');
query("UPDATE products SET audit_status='approved' WHERE id=?",[$p1]);
check(strpos(file_get_contents(__DIR__.'/../detail.php'),'record_browsing')!==false && strpos(file_get_contents(__DIR__.'/../user_center.php'),'浏览足迹')!==false,'detail page records footprint and user center renders browsing block');
// ===== 评价印象标签（提交带标签、聚合计数、白名单过滤、空标签兼容） =====
$_SESSION=['user_id'=>$buyer,'role'=>'user'];
$tagOrder1=(int)create_orders($buyer,$p2,1,$address,'tag-review-1')[0]; change_order($tagOrder1,$buyer,'pay');
$_SESSION['role']='merchant'; change_order($tagOrder1,$merchant,'ship',['express_company'=>'测试快递','express_no'=>'TAG00101']); $_SESSION['role']='user'; change_order($tagOrder1,$buyer,'receive');
$tagItem1=(int)one('SELECT id FROM order_items WHERE order_id=?',[$tagOrder1])['id'];
$tagReviewId=create_review($buyer,$tagItem1,5,'标签测试评价一',['质量好','物流快','质量好','白名单外的标签']);
check(one('SELECT tags FROM reviews WHERE id=?',[$tagReviewId])['tags']==='质量好,物流快','review stores whitelisted deduped tags as comma string');
$tagOrder2=(int)create_orders($buyer,$p2,1,$address,'tag-review-2')[0]; change_order($tagOrder2,$buyer,'pay');
$_SESSION['role']='merchant'; change_order($tagOrder2,$merchant,'ship',['express_company'=>'测试快递','express_no'=>'TAG00102']); $_SESSION['role']='user'; change_order($tagOrder2,$buyer,'receive');
$tagItem2=(int)one('SELECT id FROM order_items WHERE order_id=?',[$tagOrder2])['id'];
create_review($buyer,$tagItem2,4,'标签测试评价二',['质量好']);
$tagCounts=review_tag_counts($p2);
check(count($tagCounts)===2 && $tagCounts[0]===['tag'=>'质量好','count'=>2] && $tagCounts[1]['tag']==='物流快' && $tagCounts[1]['count']===1,'tag aggregation counts and ranks top tags');
check(sanitize_review_tags(['有瑕疵','自定义标签'])==='有瑕疵' && sanitize_review_tags([])==='' && sanitize_review_tags('性价比高')==='性价比高','whitelist filter drops unknown tags and tolerates empty input');
query("UPDATE reviews SET tags='' WHERE product_id=?",[$p2]);
check(review_tag_counts($p2)===[],'legacy empty-tag rows aggregate to nothing without errors');
check(strpos(file_get_contents(__DIR__.'/../review.php'),'tags[]')!==false && strpos(file_get_contents(__DIR__.'/../views/detail.php'),'tag-pill')!==false,'review form offers tag checkboxes and detail page renders tag pills');
// ===== 订单定时任务：超时关单与自动确认收货（scripts/cron_orders.php） =====
require_once __DIR__.'/../scripts/cron_orders.php';
putenv('SHOP_DEMO_PAYMENT=1');
$cronStockP1=(int)one('SELECT stock FROM products WHERE id=?',[$p1])['stock'];
$cronNotifyBefore=(int)one("SELECT COUNT(*) AS n FROM user_notifications WHERE user_id=? AND title='订单超时未支付已自动取消'",[$buyer])['n'];
$cronFresh=(int)create_orders($buyer,$p1,1,$address,'cron-fresh')[0];
$cronExpired=(int)create_orders($buyer,$p1,1,$address,'cron-expired')[0];
query('UPDATE orders SET created_at=NOW()-INTERVAL 4 HOUR WHERE id=?',[$cronExpired]);
$cronShip=(int)create_orders($buyer,$p2,1,$address,'cron-ship')[0]; change_order($cronShip,$buyer,'pay');
$_SESSION['role']='merchant'; change_order($cronShip,$merchant,'ship',['express_company'=>'测试快递','express_no'=>'CRON00001']); $_SESSION['role']='user';
query('UPDATE orders SET shipped_at=NOW()-INTERVAL 8 DAY WHERE id=?',[$cronShip]);
$cronRecentShip=(int)create_orders($buyer,$p2,1,$address,'cron-recent-ship')[0]; change_order($cronRecentShip,$buyer,'pay');
$_SESSION['role']='merchant'; change_order($cronRecentShip,$merchant,'ship',['express_company'=>'测试快递','express_no'=>'CRON00002']); $_SESSION['role']='user';
$cronClosed=cron_close_timeout_orders(); $cronReceived=cron_auto_receive_orders();
check($cronClosed===1,'cron closes exactly the timed-out pending order');
check($cronReceived===1,'cron receives exactly the overdue shipped order');
check(one('SELECT status FROM orders WHERE id=?',[$cronExpired])['status']==='cancelled','timed-out unpaid order cancelled');
check((int)one('SELECT stock FROM products WHERE id=?',[$p1])['stock']===$cronStockP1-1,'fresh order still holds one reserved item after cron closes the other');
check((int)one('SELECT COUNT(*) AS n FROM user_notifications WHERE user_id=? AND title=?',[$buyer,'订单超时未支付已自动取消'])['n']===$cronNotifyBefore+1,'cancellation notice written once');
check(one('SELECT status FROM orders WHERE id=?',[$cronFresh])['status']==='pending','recent pending order untouched by cron');
check(one('SELECT status FROM orders WHERE id=?',[$cronShip])['status']==='completed' && one('SELECT completed_at FROM orders WHERE id=?',[$cronShip])['completed_at']!==null,'overdue shipped order auto-completed');
check(one('SELECT status FROM orders WHERE id=?',[$cronRecentShip])['status']==='shipped','recently shipped order not auto-received');
$cronCompletedAt=one('SELECT completed_at FROM orders WHERE id=?',[$cronShip])['completed_at'];
$cronStockAfter=(int)one('SELECT stock FROM products WHERE id=?',[$p1])['stock'];
$cronClosed2=cron_close_timeout_orders(); $cronReceived2=cron_auto_receive_orders();
check($cronClosed2===0 && $cronReceived2===0,'cron rerun finds nothing to do');
check((int)one('SELECT stock FROM products WHERE id=?',[$p1])['stock']===$cronStockAfter && one('SELECT completed_at FROM orders WHERE id=?',[$cronShip])['completed_at']===$cronCompletedAt,'cron rerun causes no duplicate side effects');
// ===== 商品列表排序与筛选（index.php：排序白名单 / 价格区间 / 有货筛选 / 分页透传） =====
// 进程内渲染首页：$_GET 注入后 include，捕获 HTML 再还原（include 包在函数内隔离变量作用域）
function render_home(array $get) {
    global $conn;
    $backup = $_GET; $_GET = $get;
    ob_start();
    include __DIR__.'/../mall.php';
    $html = ob_get_clean();
    $_GET = $backup;
    return $html;
}
function home_titles($html) {
    preg_match_all('#<div class="product-title">([^<]*)</div>#', $html, $m);
    return $m[1];
}
// 可见商品口径与 index.php 主查询一致：上架+审核通过+店铺在售（或平台自营）
$visWhere = "p.status=1 AND p.audit_status='approved' AND (p.shop_id IS NULL OR EXISTS (SELECT 1 FROM shops s WHERE s.id=p.shop_id AND s.status=1))";
$visSales = "(SELECT COALESCE(SUM(oi.quantity),0) FROM order_items oi JOIN orders o ON o.id=oi.order_id WHERE oi.product_id=p.id AND o.status IN ('paid','shipped','completed'))";
$visRating = "(SELECT COALESCE(AVG(r.rating),0) FROM reviews r WHERE r.product_id=p.id AND r.parent_id IS NULL)";
function expect_titles($extraWhere, $orderSql) {
    return array_map('htmlspecialchars', array_column(rows("SELECT p.title FROM products p WHERE ".$GLOBALS['visWhere'].$extraWhere." ORDER BY ".$orderSql." LIMIT 12"), 'title'));
}
// 造 15 件在售商品保证超过一页（12 件/页），价格递增便于区间断言，其中 1 件零库存
for ($i = 1; $i <= 15; $i++) {
    query("INSERT INTO products(title,price,stock,category_id,status,audit_status) VALUES(?,?,?,?,1,'approved')",
        ['分页测试商品'.$i, sprintf('%.2f', 3 + $i * 3), $i === 15 ? 0 : 5, $category]);
}
// 排序白名单逐项生效：渲染顺序与按口径复算的期望顺序一致
foreach ([
    'default' => ['', 'p.id DESC'],
    'sales' => ['', $visSales.' DESC, p.id DESC'],
    'price_asc' => ['', 'p.price ASC, p.id DESC'],
    'price_desc' => ['', 'p.price DESC, p.id DESC'],
    'rating' => ['', $visRating.' DESC, p.id DESC'],
] as $sortKey => [$sortWhere, $sortOrder]) {
    check(home_titles(render_home(['sort' => $sortKey])) === expect_titles($sortWhere, $sortOrder), 'sort='.$sortKey.' orders products as whitelisted');
}
// 价格区间：仅 ¥15-¥20 商品出现，且平台测试商品（¥19.90）在列
$rangeHtml = render_home(['sort' => 'price_asc', 'price_min' => '15', 'price_max' => '20']);
check(home_titles($rangeHtml) === expect_titles(' AND p.price >= 15 AND p.price <= 20', 'p.price ASC, p.id DESC'), 'price range filters products between min and max');
check(in_array(htmlspecialchars('平台测试商品'), home_titles($rangeHtml), true), 'price range keeps the 19.90 product');
// 非法参数被忽略：负数价格、非法排序值、in_stock=0 均回退默认结果
check(home_titles(render_home(['sort' => 'p.id;DROP', 'price_min' => '-5', 'price_max' => '-3', 'in_stock' => '0'])) === expect_titles('', 'p.id DESC'), 'invalid sort and negative price fall back to default listing');
// 仅显示有货：零库存的分页测试商品15 被过滤
$stockHtml = render_home(['in_stock' => '1', 'sort' => 'price_desc']);
check(home_titles($stockHtml) === expect_titles(' AND p.stock > 0', 'p.price DESC, p.id DESC'), 'in_stock=1 hides zero-stock products');
check(!in_array(htmlspecialchars('分页测试商品15'), home_titles($stockHtml), true), 'zero-stock product excluded when in_stock filter on');
// 分页链接透传：下一页链接携带 sort/price_min/price_max/in_stock 全部筛选参数
$pageHtml = render_home(['sort' => 'price_desc', 'price_min' => '1', 'price_max' => '999', 'in_stock' => '1']);
check(preg_match('#<a href="([^"]*)">下一页</a>#', $pageHtml, $pageMatch) === 1, 'pagination next link rendered when results exceed one page');
$nextHref = html_entity_decode($pageMatch[1]);
check(strpos($nextHref, 'sort=price_desc') !== false && strpos($nextHref, 'price_min=1') !== false && strpos($nextHref, 'price_max=999') !== false && strpos($nextHref, 'in_stock=1') !== false && strpos($nextHref, 'page=2') !== false, 'pagination link carries all filter params');
// ===== 搜索词分析：前台记录命中数（results 列），后台看板聚合展示（dashboard.view 鉴权） =====
query('DELETE FROM search_logs WHERE keyword IN ("分析测试命中词","分析测试无果词")');
render_home(['keyword'=>'分析测试命中词']);
render_home(['keyword'=>'分析测试无果词']);
$hitLog = one('SELECT results FROM search_logs WHERE keyword=? ORDER BY id DESC LIMIT 1',['分析测试命中词']);
$missLog = one('SELECT results FROM search_logs WHERE keyword=? ORDER BY id DESC LIMIT 1',['分析测试无果词']);
check($hitLog !== null && (int)$hitLog['results'] === 0 && $missLog !== null && (int)$missLog['results'] === 0, 'search log records zero-result hit count for keywords matching no visible products');
$realKw = mb_substr(one('SELECT title FROM products p WHERE '.$visWhere.' ORDER BY p.id DESC LIMIT 1')['title'], 0, 2);
render_home(['keyword'=>$realKw]);
check((int)one('SELECT results FROM search_logs WHERE keyword=? ORDER BY id DESC LIMIT 1',[$realKw])['results'] > 0, 'search log records positive hit count for keyword matching visible products');
$backupRemote = $_SERVER['REMOTE_ADDR'] ?? null;
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_SESSION['admin'] = ['id' => $superId]; refresh_admin_session();
ob_start(); include __DIR__.'/../admin/search_logs.php'; $adminSearchHtml = ob_get_clean();
check(strpos($adminSearchHtml, '搜索词分析') !== false && strpos($adminSearchHtml, '分析测试无果词') !== false && strpos($adminSearchHtml, '无结果词（选品缺口）') !== false, 'admin search analytics page aggregates keywords and lists zero-result gap');
unset($_SESSION['admin']);
if ($backupRemote !== null) $_SERVER['REMOTE_ADDR'] = $backupRemote; else unset($_SERVER['REMOTE_ADDR']);
// ===== 运营数据看板：admin_stats_overview 聚合口径独立复算 + 页面渲染（dashboard.view 鉴权） =====
$stats = admin_stats_overview();
$paidStatsRows = rows("SELECT total_amount, discount_amount, points_discount_cents, member_discount_cents FROM orders WHERE status IN ('paid','shipped','completed') AND created_at >= NOW() - INTERVAL 30 DAY");
$expectPaidCount = count($paidStatsRows);
$expectGmvCents = 0;
foreach ($paidStatsRows as $r) { $expectGmvCents += (int)round(((float)$r['total_amount'] - (float)$r['discount_amount']) * 100) - (int)$r['points_discount_cents'] - (int)$r['member_discount_cents']; }
check($stats['last30_paid_orders'] === $expectPaidCount && $stats['last30_gmv_cents'] === $expectGmvCents, 'stats overview gmv matches independent recount of paid orders in cents');
check(array_sum($stats['status_dist']) > 0 && isset($stats['status_dist']['paid']) && !empty($stats['payment_dist']), 'stats overview aggregates status and payment distributions');
check($stats['refund_rate_30d'] === null || $stats['refund_rate_30d'] >= 0, 'stats refund rate null-safe when no paid orders');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_SESSION['admin'] = ['id' => $superId]; refresh_admin_session();
ob_start(); include __DIR__.'/../admin/stats.php'; $adminStatsHtml = ob_get_clean();
check(strpos($adminStatsHtml, '运营数据看板') !== false && strpos($adminStatsHtml, '销量 TOP10') !== false && strpos($adminStatsHtml, '支付方式分布') !== false, 'admin stats page renders overview cards and distribution tables');
check(strpos($adminStatsHtml, '可视化总览') !== false && strpos($adminStatsHtml, 'id="chart-status"') !== false && strpos($adminStatsHtml, 'id="chart-payment"') !== false && strpos($adminStatsHtml, 'id="chart-top"') !== false, 'admin stats page renders chart containers');
check(strpos($adminStatsHtml, 'js/echarts.min.js?v=1') !== false && strpos($adminStatsHtml, 'echarts.init') !== false, 'admin stats page loads echarts and initializes charts');
check(file_exists(__DIR__.'/../js/echarts.min.js') && strpos(file_get_contents(__DIR__.'/../js/echarts.min.js'), 'Apache Software Foundation') !== false, 'echarts library vendored with license header');
unset($_SESSION['admin']);
if ($backupRemote !== null) $_SERVER['REMOTE_ADDR'] = $backupRemote; else unset($_SERVER['REMOTE_ADDR']);
// ===== 后台优惠券管理：coupon.manage 权限矩阵、创建券、上下架切换、列表渲染 =====
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
query("INSERT INTO admin_users(username,password,role_id) SELECT 'qa_marketer',?,id FROM admin_roles WHERE role_code='normal_admin'",[password_hash(bin2hex(random_bytes(20)),PASSWORD_DEFAULT)]);
$marketerId = (int)$conn->insert_id;
$_SESSION['admin'] = ['id' => $marketerId]; refresh_admin_session();
check(admin_has_permission('coupon.manage') && !admin_has_permission('role.manage'),'normal_admin granted coupon.manage but not role.manage');
$_SESSION['admin'] = ['id' => $operatorId]; refresh_admin_session();
check(!admin_has_permission('coupon.manage'),'order_manager denied coupon.manage');
// 创建券与上下架：校验逻辑在 lib/coupon.php admin_create_coupon（仿 create_review 模式），页面仅调用
require_once __DIR__ . '/../lib/coupon.php';
$adminCouponId = admin_create_coupon('后台创建测试券', 500, 3000, 10, 1, '');
$couponRow = one('SELECT * FROM coupons WHERE id=?', [$adminCouponId]);
check($couponRow !== null && (int)$couponRow['discount_cents'] === 500 && (int)$couponRow['min_spend_cents'] === 3000 && (int)$couponRow['total_count'] === 10 && (int)$couponRow['is_newuser'] === 1 && $couponRow['expire_at'] === null, 'admin coupon create persists validated fields');
rejects(function () { admin_create_coupon('短', 500, 3000, 10, 0, ''); }, 'coupon create rejects invalid title');
rejects(function () { admin_create_coupon('过期时间测试券', 500, 3000, 10, 0, '2020-01-01 00:00:00'); }, 'coupon create rejects past expire time');
$_SESSION['admin'] = ['id' => $superId]; refresh_admin_session();
ob_start(); include __DIR__ . '/../admin/coupons.php'; $adminCouponHtml = ob_get_clean();
check(strpos($adminCouponHtml, '后台创建测试券') !== false && strpos($adminCouponHtml, '下架') !== false, 'admin coupon list renders created coupon and state actions');
unset($_SESSION['admin']);
if ($backupRemote !== null) $_SERVER['REMOTE_ADDR'] = $backupRemote; else unset($_SERVER['REMOTE_ADDR']);
// ===== 首页推荐位：后台配置/防重/排序交换/前台渲染与隐藏 =====
$visibleIds = array_column(rows("SELECT p.id FROM products p WHERE ".$visWhere." ORDER BY p.id LIMIT 3"), 'id');
$recId1 = admin_set_recommendation('today', (int)$visibleIds[0]);
$recId2 = admin_set_recommendation('today', (int)$visibleIds[1]);
$recRow1 = one('SELECT * FROM home_recommendations WHERE id=?', [$recId1]);
check($recRow1 !== null && $recRow1['slot'] === 'today' && (int)$recRow1['product_id'] === (int)$visibleIds[0] && (int)$recRow1['sort'] === 1 && (int)one('SELECT sort FROM home_recommendations WHERE id=?', [$recId2])['sort'] === 2, 'admin set recommendation persists slot product and incremental sort');
rejects(function () use ($visibleIds) { admin_set_recommendation('today', (int)$visibleIds[0]); }, 'duplicate slot product rejected');
rejects(function () use ($visibleIds) { admin_set_recommendation('invalid_slot', (int)$visibleIds[0]); }, 'invalid slot code rejected');
rejects(function () { admin_move_recommendation(999999, 'up'); }, 'moving nonexistent recommendation rejected');
admin_move_recommendation($recId1, 'down');
check((int)one('SELECT sort FROM home_recommendations WHERE id=?', [$recId1])['sort'] === 2 && (int)one('SELECT sort FROM home_recommendations WHERE id=?', [$recId2])['sort'] === 1, 'admin move swaps sort with neighbor');
rejects(function () use ($recId2) { admin_move_recommendation($recId2, 'up'); }, 'moving beyond top rejected');
$slotsHome = render_home([]);
$slotsSearch = render_home(['keyword' => '分析测试命中词']);
check(strpos($slotsHome, '今日推荐') !== false && strpos($slotsHome, '✨') !== false && strpos($slotsSearch, '今日推荐') === false, 'home slots render on plain homepage but hidden under keyword search');
admin_remove_recommendation($recId1);
admin_remove_recommendation($recId2);
check(one('SELECT id FROM home_recommendations WHERE id IN (?,?)', [$recId1, $recId2]) === null, 'admin remove deletes recommendation rows');
// ===== 商品风控自动预检（lib/risk_check.php：违禁词/价格/重复图片 + 预警入审核日志） =====
require_once __DIR__.'/../lib/risk_check.php';
$riskCountBefore=(int)one('SELECT COUNT(*) AS n FROM products')['n'];
$riskBanned=risk_check_product(['title'=>'高仿名表 特价','detail'=>'支持代开发票','price'=>100,'category_id'=>$category,'image_url'=>'','id'=>null]);
check($riskBanned['risk_level']==='block' && strpos($riskBanned['reasons'][0],'违禁词')!==false,'banned words in title or detail block the submission');
check((int)one('SELECT COUNT(*) AS n FROM products')['n']===$riskCountBefore,'blocked precheck writes no product rows');
check(risk_check_product(['title'=>'正常标题','detail'=>'正常详情','price'=>0,'category_id'=>$category,'image_url'=>'','id'=>null])['risk_level']==='block','zero price blocks the submission');
// 低价预警：同分类 2 个在售基准商品均价 100，5 元低于 10% 阈值
query("INSERT INTO categories(category_name,parent_id) VALUES('风控测试分类',0)"); $riskCat=(int)$conn->insert_id;
query("INSERT INTO products(title,price,stock,category_id,status,audit_status) VALUES('风控基准甲','100.00',5,?,1,'approved')",[$riskCat]);
query("INSERT INTO products(title,price,stock,category_id,status,audit_status) VALUES('风控基准乙','100.00',5,?,1,'approved')",[$riskCat]);
$riskLow=risk_check_product(['title'=>'低价测试','detail'=>'','price'=>5,'category_id'=>$riskCat,'image_url'=>'','id'=>null]);
check($riskLow['risk_level']==='warn' && $riskLow['reasons']===['价格显著低于同类均价'],'price below 10% of category average warns');
// 正常商品：同分类正常定价且无重复图 → none
$riskImgA=sys_get_temp_dir().'/risk_a_'.getmypid().'.img'; $riskImgB=sys_get_temp_dir().'/risk_b_'.getmypid().'.img';
file_put_contents($riskImgA,'risk-check-image-content'); file_put_contents($riskImgB,'risk-check-image-content');
query("INSERT INTO products(title,price,stock,category_id,status,audit_status,image_url) VALUES('风控图片基准','100.00',5,?,1,'approved',?)",[$riskCat,$riskImgA]); $riskImgProductId=(int)$conn->insert_id;
check(risk_check_product(['title'=>'正常商品','detail'=>'','price'=>90,'category_id'=>$riskCat,'image_url'=>'','id'=>null])===['risk_level'=>'none','reasons'=>[]],'normal product passes precheck as none');
// 重复图片：同内容主图 warn；编辑自身（排除自身 id）不误报
$riskDup=risk_check_product(['title'=>'图片重复测试','detail'=>'','price'=>90,'category_id'=>$riskCat,'image_url'=>$riskImgB,'id'=>null]);
check($riskDup['risk_level']==='warn' && in_array('图片与已有商品重复',$riskDup['reasons'],true),'identical main image content warns as duplicate');
check(risk_check_product(['title'=>'图片重复测试','detail'=>'','price'=>90,'category_id'=>$riskCat,'image_url'=>$riskImgA,'id'=>$riskImgProductId])===['risk_level'=>'none','reasons'=>[]],'editing own product image does not trigger duplicate warning');
// 分类内不足 2 个在售商品时低价规则跳过
query("INSERT INTO categories(category_name,parent_id) VALUES('风控稀疏分类',0)"); $riskSparse=(int)$conn->insert_id;
query("INSERT INTO products(title,price,stock,category_id,status,audit_status) VALUES('风控稀疏基准','100.00',5,?,1,'approved')",[$riskSparse]);
check(risk_check_product(['title'=>'稀疏分类低价','detail'=>'','price'=>1,'category_id'=>$riskSparse,'image_url'=>'','id'=>null])['risk_level']==='none','low-price rule skipped when category has fewer than two on-sale products');
// warn 预警写入审核日志备注，供审核中心待审列表展示
risk_log_warn($riskImgProductId,['价格显著低于同类均价']);
$riskLog=one("SELECT detail FROM admin_audit_logs WHERE action='product.risk.warn' AND target_type='product' AND target_id=? ORDER BY id DESC LIMIT 1",[$riskImgProductId]);
check($riskLog!==null && strpos($riskLog['detail'],'价格显著低于同类均价')!==false,'warn reasons recorded in audit log for audit center display');
check(strpos(file_get_contents(__DIR__.'/../product_add.php'),'risk_check_product')!==false && strpos(file_get_contents(__DIR__.'/../product_edit.php'),'risk_check_product')!==false,'merchant add and edit run risk precheck before save');
check(strpos(file_get_contents(__DIR__.'/../admin/product_audit.php'),'product.risk.warn')!==false && strpos(file_get_contents(__DIR__.'/../admin/product_audit.php'),'风控预警')!==false,'audit center renders risk warn reasons for pending products');
@unlink($riskImgA); @unlink($riskImgB);
// ===== 订单留言准实时轮询（api_order_messages.php：after_id 增量 / 参与方校验 / 非法参数忽略） =====
// 进程内调用留言 API：注入 $_GET/$_SESSION 后 include，捕获 JSON 再还原（API 用 return 结束，可在函数内安全 include）
function fetch_order_messages(array $get, array $session) {
    global $conn;
    $backupGet = $_GET; $backupSession = $_SESSION;
    $_GET = $get; $_SESSION = $session;
    ob_start();
    include __DIR__.'/../api_order_messages.php';
    $out = ob_get_clean();
    $_GET = $backupGet; $_SESSION = $backupSession;
    return json_decode($out, true);
}
$pollOrder=(int)create_orders($buyer,$p1,1,$address,'msg-poll')[0];
send_order_message($pollOrder,$buyer,'轮询测试第一条留言');
send_order_message($pollOrder,$buyer,'轮询测试第二条留言');
send_order_message($pollOrder,$buyer,'轮询测试第三条留言');
$pollAll=fetch_order_messages(['order_id'=>$pollOrder],['user_id'=>$buyer,'role'=>'user']);
check($pollAll['success']===true && count($pollAll['messages'])===3 && $pollAll['messages'][0]['content']==='轮询测试第一条留言','participant buyer fetches all order messages');
$pollAfter=fetch_order_messages(['order_id'=>$pollOrder,'after_id'=>(string)$pollAll['messages'][1]['id']],['user_id'=>$buyer,'role'=>'user']);
check($pollAfter['success']===true && count($pollAfter['messages'])===1 && $pollAfter['messages'][0]['content']==='轮询测试第三条留言','after_id returns only messages with greater id');
check(fetch_order_messages(['order_id'=>$pollOrder,'after_id'=>'-5'],['user_id'=>$buyer,'role'=>'user'])['messages']===$pollAll['messages'],'negative after_id ignored and falls back to full listing');
check(fetch_order_messages(['order_id'=>$pollOrder,'after_id'=>'abc'],['user_id'=>$buyer,'role'=>'user'])['messages']===$pollAll['messages'],'non-numeric after_id ignored and falls back to full listing');
check(fetch_order_messages(['order_id'=>$pollOrder],['user_id'=>$other,'role'=>'user'])===['success'=>false,'messages'=>[]],'non-participant cannot poll order messages');
check(fetch_order_messages(['order_id'=>$pollOrder],[])===['success'=>false,'messages'=>[]],'guest cannot poll order messages');
$msgPageSrc=file_get_contents(__DIR__.'/../order_messages.php');
check(strpos($msgPageSrc,'setInterval')!==false && strpos($msgPageSrc,'api_order_messages.php')!==false && strpos($msgPageSrc,'visibilitychange')!==false && strpos($msgPageSrc,'document.hidden')!==false,'message page polls with pause on hidden and appends via the incremental api');
check(strpos($msgPageSrc,'textContent')!==false && strpos($msgPageSrc,'innerHTML')===false,'message polling appends with textContent only (no innerHTML)');
// ===== 签到+积分体系：签到/连签加成/评价发分/订单发分/结算抵现/积分中心页 =====
require_once __DIR__.'/../lib/points.php';
$_SESSION=['user_id'=>$buyer,'role'=>'user'];
// 1) 每日签到 +5；同日重复签到返回已有记录且不重复发放
$signinPlain=insert_user('qa_signin_plain','user');
$r1=try_signin($signinPlain);
check($r1['ok']===true && $r1['streak']===1 && (int)one('SELECT points FROM users WHERE id=?',[$signinPlain])['points']===5,'daily signin grants 5 points with streak 1');
$r2=try_signin($signinPlain);
check($r2['ok']===false && (int)$r2['record']['streak']===1 && (int)one('SELECT points FROM users WHERE id=?',[$signinPlain])['points']===5 && (int)one('SELECT COUNT(*) AS n FROM points_log WHERE user_id=? AND type=?',[$signinPlain,'signin'])['n']===1,'repeat signin same day returns existing record without double grant');
// 2) 连续签到第 7 天：5+20=25
$signinWeek=insert_user('qa_signin_week','user');
for ($d=6;$d>=1;$d--) query('INSERT INTO user_signins(user_id,sign_date,streak) VALUES(?,?,?)',[$signinWeek,date('Y-m-d',strtotime("-{$d} day")),7-$d]);
$r7=try_signin($signinWeek);
check($r7['ok']===true && $r7['streak']===7 && (int)one('SELECT points FROM users WHERE id=?',[$signinWeek])['points']===25 && (int)one('SELECT change_points FROM points_log WHERE user_id=? AND type=? ORDER BY id DESC LIMIT 1',[$signinWeek,'signin'])['change_points']===25,'seventh consecutive signin day grants 25 points in one entry');
// 3) 首评 +10、追评 +5，各发放一次且幂等（cron 已完成的 cronShip 订单尚未评价）
$pointsItem=(int)one('SELECT id FROM order_items WHERE order_id=?',[$cronShip])['id'];
$reviewBalanceBefore=(int)one('SELECT points FROM users WHERE id=?',[$buyer])['points'];
$pointsReviewId=create_review($buyer,$pointsItem,5,'积分测试首评');
check((int)one('SELECT points FROM users WHERE id=?',[$buyer])['points']===$reviewBalanceBefore+10 && (int)one('SELECT change_points FROM points_log WHERE type=? AND ref_id=?',['review',$pointsReviewId])['change_points']===10,'first review grants 10 points once');
grant_points($buyer,'review',10,$pointsReviewId,'幂等重放');
check((int)one('SELECT points FROM users WHERE id=?',[$buyer])['points']===$reviewBalanceBefore+10 && (int)one('SELECT COUNT(*) AS n FROM points_log WHERE type=? AND ref_id=?',['review',$pointsReviewId])['n']===1,'review point grant is idempotent on replay');
$pointsFollowId=append_review($buyer,$pointsItem,'积分测试追评');
check((int)one('SELECT points FROM users WHERE id=?',[$buyer])['points']===$reviewBalanceBefore+15 && (int)one('SELECT change_points FROM points_log WHERE type=? AND ref_id=?',['followup',$pointsFollowId])['change_points']===5,'follow-up review grants 5 points once');
// 4) 结算积分抵现：30.10 元店铺商品上限抵 10%（301 分=3.01 元），支付时原子扣减；确认收货按实付（2709 分）发 27 分
query('UPDATE products SET stock=stock+10 WHERE id=?',[$p2]);
query('UPDATE users SET points=points+5000 WHERE id=?',[$buyer]);
$pointsBase=(int)one('SELECT points FROM users WHERE id=?',[$buyer])['points'];
$pointsOrder=(int)create_orders($buyer,$p2,1,$address,'points-order',0,0,1)[0];
$pointsOrderRow=one('SELECT * FROM orders WHERE id=?',[$pointsOrder]);
check((int)$pointsOrderRow['points_paid']===301 && (int)$pointsOrderRow['points_discount_cents']===301,'points deduction capped at 10% of order payable despite ample balance');
change_order($pointsOrder,$buyer,'pay');
check((int)one('SELECT points FROM users WHERE id=?',[$buyer])['points']===$pointsBase-301 && (int)one('SELECT change_points FROM points_log WHERE type=? AND ref_id=?',['pay',$pointsOrder])['change_points']===-301,'successful payment atomically deducts the planned points');
$_SESSION['role']='merchant'; change_order($pointsOrder,$merchant,'ship',['express_company'=>'测试快递','express_no'=>'PTS00001']); $_SESSION['role']='user';
change_order($pointsOrder,$buyer,'receive');
check((int)one('SELECT points FROM users WHERE id=?',[$buyer])['points']===$pointsBase-301+27 && (int)one('SELECT change_points FROM points_log WHERE type=? AND ref_id=?',['order',$pointsOrder])['change_points']===27,'completed order grants floor((paid minus points discount)/100) points');
// 5) 支付时余额不足：放弃抵扣按原价支付，不扣分、不留扣减流水
$shortOrder=(int)create_orders($buyer,$p2,1,$address,'points-short',0,0,1)[0];
check((int)one('SELECT points_paid FROM orders WHERE id=?',[$shortOrder])['points_paid']===301,'planned points deduction recorded on order before payment');
query('UPDATE users SET points=0 WHERE id=?',[$buyer]);
change_order($shortOrder,$buyer,'pay');
$shortRow=one('SELECT points_paid,points_discount_cents FROM orders WHERE id=?',[$shortOrder]);
check((int)$shortRow['points_paid']===0 && (int)$shortRow['points_discount_cents']===0 && one('SELECT id FROM points_log WHERE type=? AND ref_id=?',['pay',$shortOrder])===null && (int)one('SELECT points FROM users WHERE id=?',[$buyer])['points']===0,'insufficient points at payment skips deduction and pays the full amount');
check(one('SELECT status FROM orders WHERE id=?',[$shortOrder])['status']==='paid' && order_payable_cents(one('SELECT * FROM orders WHERE id=?',[$shortOrder]))===3010,'insufficient-points demo order completes at the unchanged full price');
// 5b) 多待付订单共用余额：首次发起支付即预留，后一单自动转全价，杜绝网关金额与入库口径漂移
$prepareUser=insert_user('qa_points_prepare','user');
query('UPDATE users SET points=100 WHERE id=?',[$prepareUser]);
query("INSERT INTO user_addresses(user_id,receiver_name,receiver_phone,receiver_address,is_default) VALUES(?,'积分预留买家','13800000000','测试地址仅用于积分预留',1)",[$prepareUser]); $prepareAddress=(int)$conn->insert_id;
query("INSERT INTO products(title,price,stock,category_id,status,audit_status) VALUES('积分预留商品','30.10',20,?,1,'approved')",[$category]); $prepareProduct=(int)$conn->insert_id;
$prepare1=(int)create_orders($prepareUser,$prepareProduct,1,$prepareAddress,'points-prepare-1',0,0,1)[0];
$prepare2=(int)create_orders($prepareUser,$prepareProduct,1,$prepareAddress,'points-prepare-2',0,0,1)[0];
$prepared1=order_prepare_payment(one('SELECT * FROM orders WHERE id=?',[$prepare1]));
check((int)$prepared1['points_paid']===100 && order_payment_points_reserved($prepared1) && order_payable_cents($prepared1)===2910 && (int)one('SELECT points FROM users WHERE id=?',[$prepareUser])['points']===0,'first payment preparation locks points and preserves the discounted gateway amount');
order_prepare_payment($prepared1);
check((int)one("SELECT COUNT(*) AS n FROM points_log WHERE user_id=? AND type='pay' AND ref_id=? AND change_points<0",[$prepareUser,$prepare1])['n']===1 && (int)one('SELECT points FROM users WHERE id=?',[$prepareUser])['points']===0,'payment preparation retry never deducts points twice');
$prepared2=order_prepare_payment(one('SELECT * FROM orders WHERE id=?',[$prepare2]));
check((int)$prepared2['points_paid']===0 && (int)$prepared2['points_discount_cents']===0 && order_payable_cents($prepared2)===3010,'second pending order falls back to full price before gateway amount is built');
change_order($prepare1,$prepareUser,'pay'); change_order($prepare2,$prepareUser,'pay');
check(one('SELECT status FROM orders WHERE id=?',[$prepare1])['status']==='paid' && one('SELECT status FROM orders WHERE id=?',[$prepare2])['status']==='paid' && order_payable_cents(one('SELECT * FROM orders WHERE id=?',[$prepare1]))===2910 && order_payable_cents(one('SELECT * FROM orders WHERE id=?',[$prepare2]))===3010,'both prepared orders complete with their original gateway amounts');
// 5c) 预留后取消/超时只返还真扣积分，重复流转不重复返
query('UPDATE users SET points=100 WHERE id=?',[$prepareUser]);
$prepareCancel=(int)create_orders($prepareUser,$prepareProduct,1,$prepareAddress,'points-prepare-cancel',0,0,1)[0];
order_prepare_payment(one('SELECT * FROM orders WHERE id=?',[$prepareCancel]));
change_order($prepareCancel,$prepareUser,'cancel');
check((int)one('SELECT points FROM users WHERE id=?',[$prepareUser])['points']===100 && (int)one("SELECT COUNT(*) AS n FROM points_log WHERE user_id=? AND type='pay' AND ref_id=? AND change_points>0",[$prepareUser,$prepareCancel])['n']===1,'cancelling a reserved order returns the actual points deduction once');
query('UPDATE users SET points=100 WHERE id=?',[$prepareUser]);
$prepareExpire=(int)create_orders($prepareUser,$prepareProduct,1,$prepareAddress,'points-prepare-expire',0,0,1)[0];
order_prepare_payment(one('SELECT * FROM orders WHERE id=?',[$prepareExpire]));
query('UPDATE orders SET created_at=NOW()-INTERVAL 4 HOUR WHERE id=?',[$prepareExpire]); expire_orders($prepareUser);
check((int)one('SELECT points FROM users WHERE id=?',[$prepareUser])['points']===100 && one('SELECT status FROM orders WHERE id=?',[$prepareExpire])['status']==='cancelled','expiring a reserved order returns points and closes the order');
// 5d) 支付宝积分单必须先经支付发起预留，禁止回调中临时改变金额口径
query('UPDATE users SET points=100 WHERE id=?',[$prepareUser]);
$prepareAlipay=(int)create_orders($prepareUser,$prepareProduct,1,$prepareAddress,'points-prepare-alipay',0,0,1)[0];
rejects(function()use($prepareAlipay,$prepareUser){change_order($prepareAlipay,$prepareUser,'pay',['payment_method'=>'alipay_sandbox']);},'alipay points order without preparation cannot enter paid state');
check(one('SELECT status FROM orders WHERE id=?',[$prepareAlipay])['status']==='pending' && (int)one('SELECT points FROM users WHERE id=?',[$prepareUser])['points']===100,'rejected unprepared alipay leaves order and points untouched');
order_prepare_payment(one('SELECT * FROM orders WHERE id=?',[$prepareAlipay])); change_order($prepareAlipay,$prepareUser,'pay',['payment_method'=>'alipay_sandbox']);
check(one('SELECT status FROM orders WHERE id=?',[$prepareAlipay])['status']==='paid' && (int)one('SELECT points FROM users WHERE id=?',[$prepareUser])['points']===0,'prepared alipay points order completes without a second deduction');
// 6) 页面落点：结算页勾选框、个人中心入口、积分中心登录门禁与余额明细展示
check(strpos(file_get_contents(__DIR__.'/../checkout.php'),'use_points')!==false && strpos(file_get_contents(__DIR__.'/../pay.php'),'积分抵扣')!==false,'checkout offers points checkbox and pay page shows deduction line');
check(strpos(file_get_contents(__DIR__.'/../user_center.php'),'我的积分')!==false && strpos(file_get_contents(__DIR__.'/../user_center.php'),'points.php')!==false,'user center renders points entry block linking to points page');
function render_points_page(array $session) {
    global $conn;
    $backupGet=$_GET; $backupSession=$_SESSION;
    $_SESSION=$session; $_GET=[];
    ob_start();
    include __DIR__.'/../points.php';
    $html=ob_get_clean();
    $_GET=$backupGet; $_SESSION=$backupSession;
    return $html;
}
$guestPoints=render_points_page([]);
check(strpos($guestPoints,'请先登录')!==false,'points page rejects guests');
$memberPoints=render_points_page(['user_id'=>$signinPlain,'role'=>'user']);
check(strpos($memberPoints,'当前积分余额')!==false && strpos($memberPoints,'积分明细')!==false && strpos($memberPoints,'每日签到')!==false,'logged-in points page shows balance, signin calendar and point log');
// ===== 支付宝沙箱支付：签名验签、发起按钮可见性、return/notify 验签防护与支付成功复用 =====
require_once __DIR__.'/../lib/alipay.php';
// 1) 签名/验签对称自测：应用私钥签、应用公钥验（不依赖真实支付宝公钥）
$appPub = openssl_pkey_get_details(alipay_private_key_resource())['key'];
function alipay_test_api_response(array $response) {
    $source = json_encode($response, JSON_UNESCAPED_UNICODE);
    $signature = '';
    openssl_sign($source, $signature, alipay_private_key_resource(), OPENSSL_ALGO_SHA256);
    return json_encode(['alipay_trade_query_response'=>$response, 'sign'=>base64_encode($signature), 'sign_type'=>'RSA2'], JSON_UNESCAPED_UNICODE);
}
$signed = alipay_sign(['out_trade_no'=>'QA'.time(),'total_amount'=>'19.90','subject'=>'测试商品']);
check(alipay_verify($signed,$appPub),'alipay sign/verify round-trip with app keypair');
$tampered = $signed; $tampered['total_amount'] = '0.01';
check(!alipay_verify($tampered,$appPub),'tampered alipay parameter fails verification');
check(!alipay_verify(['out_trade_no'=>'QA-no-sign']),'alipay verify rejects params without sign');
// 2) 发起按钮可见性：pending 可见、已支付不可见
$alipayOrder = (int)create_orders($buyer,$p1,1,$address,'alipay-btn-test')[0];
function render_alipay_page($file, array $session, array $get, array $post = []) {
    global $conn;
    $backupGet=$_GET; $backupPost=$_POST; $backupSession=$_SESSION;
    $_SESSION=$session; $_GET=$get; $_POST=$post;
    ob_start(); include $file; $html=ob_get_clean();
    $_GET=$backupGet; $_POST=$backupPost; $_SESSION=$backupSession;
    return $html;
}
$payPending = render_alipay_page(__DIR__.'/../pay.php', ['user_id'=>$buyer,'role'=>'user'], ['order_id'=>$alipayOrder]);
check(strpos($payPending,'支付宝沙箱支付')!==false,'pay page shows alipay sandbox button for pending order');
$payPaid = render_alipay_page(__DIR__.'/../pay.php', ['user_id'=>$buyer,'role'=>'user'], ['order_id'=>$shortOrder]);
check(strpos($payPaid,'支付宝沙箱支付')===false,'pay page hides alipay button for paid order');
$foreignScript = tempnam(sys_get_temp_dir(),'qa_').'.php';
file_put_contents($foreignScript, '<?php $_SERVER["REQUEST_METHOD"]="GET";$_GET=["order_id"=>'.$alipayOrder.'];$_SESSION=["user_id"=>'.$other.',"role"=>"user"];require '.var_export(realpath(__DIR__.'/../pay.php'),true).';');
putenv('DB_NAME='.$testDb);
$foreignOut = shell_exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg($foreignScript).' 2>NUL');
putenv('DB_NAME');
unlink($foreignScript);
check(strpos((string)$foreignOut,'订单不存在')!==false,'pay page rejects foreign user order');
// 3) pay_return.php：缺参/验签失败不改订单状态
$_SESSION=['user_id'=>$buyer,'role'=>'user'];
$returnMissing = render_alipay_page(__DIR__.'/../pay_return.php', ['user_id'=>$buyer,'role'=>'user'], []);
check(strpos($returnMissing,'验签失败')!==false && one('SELECT status FROM orders WHERE id=?',[$alipayOrder])['status']==='pending','pay_return with missing params shows verify failure and keeps order pending');
$returnForged = render_alipay_page(__DIR__.'/../pay_return.php', ['user_id'=>$buyer,'role'=>'user'], ['out_trade_no'=>one('SELECT order_no FROM orders WHERE id=?',[$alipayOrder])['order_no'],'trade_no'=>'2026010100000','trade_status'=>'TRADE_SUCCESS','sign'=>'forged-sign','sign_type'=>'RSA2']);
check(strpos($returnForged,'验签失败')!==false && one('SELECT status FROM orders WHERE id=?',[$alipayOrder])['status']==='pending','pay_return with forged sign shows verify failure and keeps order pending');
// 4) pay_notify.php：验签失败输出 fail 且订单状态不变
$_SESSION=['user_id'=>$buyer,'role'=>'user'];
$notifyForged = render_alipay_page(__DIR__.'/../pay_notify.php', ['user_id'=>$buyer,'role'=>'user'], [], ['out_trade_no'=>one('SELECT order_no FROM orders WHERE id=?',[$alipayOrder])['order_no'],'trade_status'=>'TRADE_SUCCESS','sign'=>'forged-sign','sign_type'=>'RSA2']);
check(trim($notifyForged)==='fail' && one('SELECT status FROM orders WHERE id=?',[$alipayOrder])['status']==='pending','pay_notify with forged sign replies fail and keeps order pending');
// 4b) pay_notify.php：验签通过但回调金额与库内应付不符 → fail 且订单保持 pending（注入应用公钥自验，同 CI 口径）
$verifyKeyB64 = trim(str_replace(["-----BEGIN PUBLIC KEY-----", "-----END PUBLIC KEY-----", "\n", "\r"], '', $appPub));
putenv('ALIPAY_VERIFY_KEY_OVERRIDE=' . $verifyKeyB64);
$mismatchOrderRow = one('SELECT * FROM orders WHERE id=?',[$alipayOrder]);
$mismatchParams = alipay_sign(['out_trade_no'=>$mismatchOrderRow['order_no'],'trade_status'=>'TRADE_SUCCESS','total_amount'=>'0.01']);
$notifyMismatch = render_alipay_page(__DIR__.'/../pay_notify.php', ['user_id'=>$buyer,'role'=>'user'], [], $mismatchParams);
check(trim($notifyMismatch)==='fail' && one('SELECT status FROM orders WHERE id=?',[$alipayOrder])['status']==='pending','pay_notify with signed amount mismatch replies fail and keeps order pending');
// 4c) pay_notify.php：金额与库内应付一致 → 应答 success 且订单置 paid
$amountOkOrder = (int)create_orders($buyer,$p1,1,$address,'alipay-amount-test')[0];
$amountOkRow = one('SELECT * FROM orders WHERE id=?',[$amountOkOrder]);
$amountOkParams = alipay_sign(['out_trade_no'=>$amountOkRow['order_no'],'trade_status'=>'TRADE_SUCCESS','total_amount'=>money((int)cents($amountOkRow['total_amount']) - (int)cents($amountOkRow['discount_amount']) - (int)$amountOkRow['points_discount_cents'] - (int)$amountOkRow['member_discount_cents'])]);
$notifyAmountOk = render_alipay_page(__DIR__.'/../pay_notify.php', ['user_id'=>$buyer,'role'=>'user'], [], $amountOkParams);
check(trim($notifyAmountOk)==='success' && one('SELECT status FROM orders WHERE id=?',[$amountOkOrder])['status']==='paid','pay_notify with matching amount replies success and marks order paid');
// 4d) 主动查单响应：原始 JSON 验签、错单拒绝、金额类型防御
$queryProbeBody = alipay_test_api_response(['code'=>'10000','msg'=>'Success','out_trade_no'=>$amountOkRow['order_no'],'trade_status'=>'TRADE_SUCCESS','total_amount'=>'19.90']);
check(is_array(alipay_verify_api_response($queryProbeBody,'alipay_trade_query_response')),'signed query response raw JSON verifies');
$queryTamperedBody = str_replace('"total_amount":"19.90"','"total_amount":"0.01"',$queryProbeBody);
check(alipay_verify_api_response($queryTamperedBody,'alipay_trade_query_response')===null,'tampered query response raw JSON fails signature verification');
$wrongOrderBody = alipay_test_api_response(['code'=>'10000','msg'=>'Success','out_trade_no'=>'QA-NOT-THIS-ORDER','trade_status'=>'TRADE_SUCCESS','total_amount'=>'19.90']);
putenv('ALIPAY_QUERY_RESPONSE_OVERRIDE='.$wrongOrderBody);
check(alipay_query_trade($amountOkRow['order_no'])===null,'signed query response for another order is rejected');
putenv('ALIPAY_QUERY_RESPONSE_OVERRIDE');
$invalidOrderTypeBody = alipay_test_api_response(['code'=>'10000','msg'=>'Success','out_trade_no'=>[$amountOkRow['order_no']],'trade_status'=>['TRADE_SUCCESS'],'total_amount'=>'19.90']);
putenv('ALIPAY_QUERY_RESPONSE_OVERRIDE='.$invalidOrderTypeBody);
check(alipay_query_trade($amountOkRow['order_no'])===null,'signed query response with non-string order or status is rejected safely');
putenv('ALIPAY_QUERY_RESPONSE_OVERRIDE');
check(!order_payment_amount_matches($amountOkRow,[]) && !order_payment_amount_matches($amountOkRow,'not-a-price'),'invalid callback amount types and formats never match');
// 4e) 同步回跳：金额不符/缺失/响应不可信均不改单，匹配才允许支付
$returnMismatchOrder = (int)create_orders($buyer,$p1,1,$address,'alipay-return-mismatch')[0];
$returnMismatchRow = one('SELECT * FROM orders WHERE id=?',[$returnMismatchOrder]);
$returnMismatchGet = alipay_sign(['out_trade_no'=>$returnMismatchRow['order_no'],'trade_status'=>'TRADE_SUCCESS','total_amount'=>'0.01']);
putenv('ALIPAY_QUERY_RESPONSE_OVERRIDE='.alipay_test_api_response(['code'=>'10000','msg'=>'Success','out_trade_no'=>$returnMismatchRow['order_no'],'trade_status'=>'TRADE_SUCCESS','total_amount'=>'0.01']));
$returnMismatchHtml = render_alipay_page(__DIR__.'/../pay_return.php',['user_id'=>$buyer,'role'=>'user'],$returnMismatchGet);
check(strpos($returnMismatchHtml,'支付金额与订单应付不一致')!==false && one('SELECT status FROM orders WHERE id=?',[$returnMismatchOrder])['status']==='pending','pay_return with signed amount mismatch keeps order pending');
putenv('ALIPAY_QUERY_RESPONSE_OVERRIDE='.alipay_test_api_response(['code'=>'10000','msg'=>'Success','out_trade_no'=>$returnMismatchRow['order_no'],'trade_status'=>'TRADE_SUCCESS']));
$returnMissingAmountHtml = render_alipay_page(__DIR__.'/../pay_return.php',['user_id'=>$buyer,'role'=>'user'],$returnMismatchGet);
check(strpos($returnMissingAmountHtml,'支付金额与订单应付不一致')!==false && one('SELECT status FROM orders WHERE id=?',[$returnMismatchOrder])['status']==='pending','pay_return with missing queried amount keeps order pending');
putenv('ALIPAY_QUERY_RESPONSE_OVERRIDE='.str_replace('"total_amount":"0.01"','"total_amount":"0.02"',alipay_test_api_response(['code'=>'10000','msg'=>'Success','out_trade_no'=>$returnMismatchRow['order_no'],'trade_status'=>'TRADE_SUCCESS','total_amount'=>'0.01'])));
$returnBadQueryHtml = render_alipay_page(__DIR__.'/../pay_return.php',['user_id'=>$buyer,'role'=>'user'],$returnMismatchGet);
check(strpos($returnBadQueryHtml,'支付未完成')!==false && one('SELECT status FROM orders WHERE id=?',[$returnMismatchOrder])['status']==='pending','pay_return with untrusted query response keeps order pending');
putenv('ALIPAY_QUERY_RESPONSE_OVERRIDE');
$returnMatchOrder = (int)create_orders($buyer,$p1,1,$address,'alipay-return-match')[0];
$returnMatchRow = one('SELECT * FROM orders WHERE id=?',[$returnMatchOrder]);
$returnMatchGet = alipay_sign(['out_trade_no'=>$returnMatchRow['order_no'],'trade_status'=>'TRADE_SUCCESS','total_amount'=>'19.90']);
putenv('ALIPAY_QUERY_RESPONSE_OVERRIDE='.alipay_test_api_response(['code'=>'10000','msg'=>'Success','out_trade_no'=>$returnMatchRow['order_no'],'trade_status'=>'TRADE_SUCCESS','total_amount'=>'19.90']));
$returnMatchHtml = render_alipay_page(__DIR__.'/../pay_return.php',['user_id'=>$buyer,'role'=>'user'],$returnMatchGet);
check(strpos($returnMatchHtml,'支付成功')!==false && one('SELECT status FROM orders WHERE id=?',[$returnMatchOrder])['status']==='paid','pay_return with trusted matching trade completes payment');
putenv('ALIPAY_QUERY_RESPONSE_OVERRIDE');
putenv('ALIPAY_VERIFY_KEY_OVERRIDE');
// 4f) 主动查单补单：回调丢失时凭订单号反查；金额不符/未完成不改单，一致才置 paid，已 paid 单跳过
putenv('ALIPAY_VERIFY_KEY_OVERRIDE=' . $verifyKeyB64);
$syncOrder = (int)create_orders($buyer,$p1,1,$address,'alipay-sync-test')[0];
$syncRow = one('SELECT * FROM orders WHERE id=?',[$syncOrder]);
$syncPayable = money((int)cents($syncRow['total_amount']) - (int)cents($syncRow['discount_amount']) - (int)$syncRow['points_discount_cents'] - (int)$syncRow['member_discount_cents']);
putenv('ALIPAY_QUERY_RESPONSE_OVERRIDE='.alipay_test_api_response(['code'=>'10000','msg'=>'Success','out_trade_no'=>$syncRow['order_no'],'trade_status'=>'TRADE_SUCCESS','total_amount'=>'0.01']));
$syncMismatch = alipay_confirm_payment($syncRow);
check($syncMismatch['status']==='mismatch' && one('SELECT status FROM orders WHERE id=?',[$syncOrder])['status']==='pending','active query sync rejects amount mismatch and keeps order pending');
putenv('ALIPAY_QUERY_RESPONSE_OVERRIDE='.alipay_test_api_response(['code'=>'10000','msg'=>'Success','out_trade_no'=>$syncRow['order_no'],'trade_status'=>'WAIT_BUYER_PAY']));
$syncWaiting = alipay_confirm_payment($syncRow);
check($syncWaiting['status']==='pending' && one('SELECT status FROM orders WHERE id=?',[$syncOrder])['status']==='pending','active query sync keeps order pending while trade unfinished');
putenv('ALIPAY_QUERY_RESPONSE_OVERRIDE='.alipay_test_api_response(['code'=>'10000','msg'=>'Success','out_trade_no'=>$syncRow['order_no'],'trade_status'=>'TRADE_SUCCESS','total_amount'=>$syncPayable]));
$syncPaid = alipay_confirm_payment($syncRow);
check($syncPaid['status']==='paid' && one('SELECT status,payment_method FROM orders WHERE id=?',[$syncOrder])['status']==='paid','active query sync marks order paid when trade succeeded with matching amount');
check(one('SELECT payment_method FROM orders WHERE id=?',[$syncOrder])['payment_method']==='alipay_sandbox','active query sync records alipay sandbox channel');
$syncAgain = alipay_confirm_payment(one('SELECT * FROM orders WHERE id=?',[$syncOrder]));
check($syncAgain['status']==='not_pending','active query sync skips orders no longer pending');
putenv('ALIPAY_QUERY_RESPONSE_OVERRIDE');
// 4g) 支付页「我已付款」按钮：POST 后凭主动查单把订单补成已支付（端到端，走真实页面入口）
$syncPostOrder = (int)create_orders($buyer,$p1,1,$address,'alipay-sync-post')[0];
$syncPostRow = one('SELECT * FROM orders WHERE id=?',[$syncPostOrder]);
$syncPostPayable = money((int)cents($syncPostRow['total_amount']) - (int)cents($syncPostRow['discount_amount']) - (int)$syncPostRow['points_discount_cents'] - (int)$syncPostRow['member_discount_cents']);
$syncScript = tempnam(sys_get_temp_dir(),'qa_').'.php';
file_put_contents($syncScript, '<?php $_SERVER["REQUEST_METHOD"]="POST";$_GET=["order_id"=>'.$syncPostOrder.'];$_POST=["action"=>"alipay_sync","csrf_token"=>"qa-csrf"];$_SESSION=["user_id"=>'.$buyer.',"role"=>"user","csrf_token"=>"qa-csrf"];require '.var_export(realpath(__DIR__.'/../pay.php'),true).';');
putenv('ALIPAY_QUERY_RESPONSE_OVERRIDE='.alipay_test_api_response(['code'=>'10000','msg'=>'Success','out_trade_no'=>$syncPostRow['order_no'],'trade_status'=>'TRADE_SUCCESS','total_amount'=>$syncPostPayable]));
putenv('DB_NAME='.$testDb);
shell_exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg($syncScript).' 2>NUL');
putenv('DB_NAME');
putenv('ALIPAY_QUERY_RESPONSE_OVERRIDE');
unlink($syncScript);
check(one('SELECT status FROM orders WHERE id=?',[$syncPostOrder])['status']==='paid','pay page manual sync button marks order paid through active query');
putenv('ALIPAY_VERIFY_KEY_OVERRIDE');
// 5) 支付成功分支复用：alipay_sandbox 渠道在演示支付关闭时仍可走通，且幂等防重
putenv('SHOP_DEMO_PAYMENT=0');
change_order($alipayOrder,$buyer,'pay',['payment_method'=>'alipay_sandbox']);
$alipayRow = one('SELECT status,payment_method,paid_at FROM orders WHERE id=?',[$alipayOrder]);
check($alipayRow['status']==='paid' && $alipayRow['payment_method']==='alipay_sandbox' && $alipayRow['paid_at']!==null,'alipay sandbox payment reuses paid transition and records payment method');
rejects(function()use($alipayOrder,$buyer){change_order($alipayOrder,$buyer,'pay',['payment_method'=>'alipay_sandbox']);},'repeat alipay sandbox payment rejected idempotently');
putenv('SHOP_DEMO_PAYMENT=1');
// 6) 预检重试：网关不可达（注入 ALIPAY_GATEWAY_OVERRIDE）时返回 null；pay.php 预检全败展示重试提示而非跳转表单
putenv('ALIPAY_GATEWAY_OVERRIDE=http://127.0.0.1:1/');
$retryBaseParams = ['app_id'=>ALIPAY_SANDBOX_APP_ID,'method'=>'alipay.trade.page.pay','charset'=>'utf-8','version'=>'1.0','biz_content'=>json_encode(['out_trade_no'=>'QA'.time(),'total_amount'=>'0.01','subject'=>'预检测试'],JSON_UNESCAPED_UNICODE)];
check(alipay_signed_request_with_retry($retryBaseParams, 3)===null,'signed request retry returns null when all attempts fail (unreachable gateway)');
$retryOrder=(int)create_orders($buyer,$p1,1,$address,'alipay-retry-test')[0];
// pay.php 的 POST 分支会 exit，须用子进程渲染（沿用 foreignScript 模式），CSRF 与网关覆盖均经环境/会话注入
$retryScript = tempnam(sys_get_temp_dir(),'qa_').'.php';
file_put_contents($retryScript, '<?php $_SERVER["REQUEST_METHOD"]="POST";$_GET=["order_id"=>'.$retryOrder.'];$_POST=["action"=>"alipay","csrf_token"=>"qa-csrf"];$_SESSION=["user_id"=>'.$buyer.',"role"=>"user","csrf_token"=>"qa-csrf"];require '.var_export(realpath(__DIR__.'/../pay.php'),true).';');
putenv('DB_NAME='.$testDb);
$payPreflightFail = shell_exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg($retryScript).' 2>NUL');
putenv('DB_NAME');
unlink($retryScript);
check(strpos($payPreflightFail,'支付宝沙箱网关暂时不稳定')!==false && strpos($payPreflightFail,'重试支付宝支付')!==false && strpos($payPreflightFail,'取消订单')!==false,'pay page shows retry notice with retry and cancel buttons when preflight fails');
check(strpos($payPreflightFail,'alipay-form')===false && one('SELECT status FROM orders WHERE id=?',[$retryOrder])['status']==='pending','pay page renders no gateway redirect form and keeps order pending on preflight failure');
putenv('ALIPAY_GATEWAY_OVERRIDE');
putenv('SMTP_HOST');putenv('SMTP_PORT');putenv('SMTP_USER');putenv('SMTP_PASS');putenv('MAIL_FROM');
// ===== 拼团功能：活动管理 / 自动匹配参团 / 支付回调判团 / 超时退款 cron / 防重复 / 库存锁与回补 =====
$_SESSION=['user_id'=>$buyer,'role'=>'user'];
// 1) 商户建拼团活动（3 人成团、5 团上限、3 小时时限）→ 详情页显示团购价与拼团标识
query("INSERT INTO products(title,price,stock,category_id,shop_id,status,audit_status) VALUES('拼团测试商品','60.00',10,?,?,1,'approved')",[$category,$shop]); $pGroup=(int)$conn->insert_id;
group_buy_save($pGroup,3000,3,5,3);
$gb=group_buy_active($pGroup);
check($gb!==null && (int)$gb['price_cents']===3000 && (int)$gb['size']===3 && (int)$gb['max_groups']===5 && (int)$gb['duration_hours']===3,'merchant group buy activity saved with price size cap and duration');
function render_detail_page(array $get) {
    global $conn;
    $backupGet=$_GET; $_GET=$get;
    ob_start();
    include __DIR__.'/../detail.php';
    $html=ob_get_clean();
    $_GET=$backupGet;
    return $html;
}
$gbDetail=render_detail_page(['id'=>$pGroup]);
check(strpos($gbDetail,'拼团价')!==false && strpos($gbDetail,'30.00')!==false && strpos($gbDetail,'发起拼团 / 参与拼团')!==false,'detail page shows group price badge stats and join button');
// 2) 团长开团（下单支付）：订单记团购价与团信息、库存 -1、已支付成员 1/3、未成团禁止发货
$gOrder1=(int)create_orders($buyer,$pGroup,1,$address,'group-leader',0,0,0,(int)$gb['id'])[0];
$gRow1=one('SELECT group_buy_id,group_member_id,group_success FROM orders WHERE id=?',[$gOrder1]);
$gMember1=one('SELECT * FROM group_members WHERE order_id=?',[$gOrder1]);
check(one('SELECT price FROM order_items WHERE order_id=?',[$gOrder1])['price']==='30.00' && (int)$gRow1['group_buy_id']===(int)$gb['id'] && (int)$gRow1['group_member_id']===(int)$gMember1['id'] && $gMember1['role']==='leader' && (int)$gMember1['group_id']===(int)$gMember1['id'],'group order uses group price and registers leader row');
check((int)one('SELECT stock FROM products WHERE id=?',[$pGroup])['stock']===9,'group order reserves one item from stock');
rejects(function()use($buyer,$pGroup,$address,$gb){ create_orders($buyer,$pGroup,1,$address,'group-dup',0,0,0,(int)$gb['id']); },'same user cannot hold two unresolved slots in one activity');
change_order($gOrder1,$buyer,'pay');
check((int)one('SELECT group_success FROM orders WHERE id=?',[$gOrder1])['group_success']===0 && (int)group_buy_stats((int)$gb['id'])[1]===1,'single paid member does not complete the group');
$_SESSION['role']='merchant';
rejects(function()use($gOrder1,$merchant){change_order($gOrder1,$merchant,'ship',['express_company'=>'测试快递','express_no'=>'GRP00001']);},'shipment blocked before group completes');
$_SESSION=['user_id'=>$buyer,'role'=>'user'];
// 3) 第二人参团（自动匹配进同一团）：2/3 仍未成团；同一用户同团唯一索引兜底
query("INSERT INTO user_addresses(user_id,receiver_name,receiver_phone,receiver_address,is_default) VALUES(?,'参团买家','13800000001','测试省测试市参团地址',1)",[$other]); $otherAddress=(int)$conn->insert_id;
$gOrder2=(int)create_orders($other,$pGroup,1,$otherAddress,'group-member',0,0,0,(int)$gb['id'])[0];
$gMember2=one('SELECT * FROM group_members WHERE order_id=?',[$gOrder2]);
check($gMember2['role']==='member' && (int)$gMember2['group_id']===(int)$gMember1['id'],'second buyer auto-matches into the open group');
change_order($gOrder2,$other,'pay');
check((int)one('SELECT group_success FROM orders WHERE id=?',[$gOrder1])['group_success']===0,'two of three paid members still incomplete');
$duplicateInsertRejected=false;
try { query('INSERT INTO group_members(group_id,user_id,order_id,role) VALUES(?,?,?,?)',[(int)$gMember1['id'],$other,$gOrder2,'member']); } catch (mysqli_sql_exception $e) { $duplicateInsertRejected=$e->getCode()===1062; }
check($duplicateInsertRejected,'unique index blocks duplicate member row in same group');
// 4) 第三人参团支付 → 成团判定触发，三单 group_success=1，允许发货
$groupThird=insert_user('qa_group_third','user');
query("INSERT INTO user_addresses(user_id,receiver_name,receiver_phone,receiver_address,is_default) VALUES(?,'第三参团','13800000002','测试省测试市第三地址',1)",[$groupThird]); $thirdAddress=(int)$conn->insert_id;
$gOrder3=(int)create_orders($groupThird,$pGroup,1,$thirdAddress,'group-third',0,0,0,(int)$gb['id'])[0];
change_order($gOrder3,$groupThird,'pay');
check((int)one('SELECT group_success FROM orders WHERE id=?',[$gOrder1])['group_success']===1 && (int)one('SELECT group_success FROM orders WHERE id=?',[$gOrder2])['group_success']===1 && (int)one('SELECT group_success FROM orders WHERE id=?',[$gOrder3])['group_success']===1,'final payment completes the group and marks all member orders successful');
$_SESSION['role']='merchant';
change_order($gOrder1,$merchant,'ship',['express_company'=>'测试快递','express_no'=>'GRP00002']);
check(one('SELECT status FROM orders WHERE id=?',[$gOrder1])['status']==='shipped','shipment allowed after group completes');
$_SESSION=['user_id'=>$buyer,'role'=>'user'];
// 5) 成团超时 cron：已支付单走退款（演示支付口径）、未支付单 closed、库存回补、活动置 ended
query("INSERT INTO products(title,price,stock,category_id,shop_id,status,audit_status) VALUES('拼团超时商品','40.00',5,?,?,1,'approved')",[$category,$shop]); $pGroupTO=(int)$conn->insert_id;
group_buy_save($pGroupTO,2000,2,0,3);
$gbTO=group_buy_active($pGroupTO);
$toPaid=(int)create_orders($buyer,$pGroupTO,1,$address,'group-to-paid',0,0,0,(int)$gbTO['id'])[0];
change_order($toPaid,$buyer,'pay');
$toPending=(int)create_orders($other,$pGroupTO,1,$otherAddress,'group-to-pending',0,0,0,(int)$gbTO['id'])[0];
check((int)one('SELECT stock FROM products WHERE id=?',[$pGroupTO])['stock']===3,'timeout-scenario orders reserve stock at checkout');
$toLeader=one('SELECT * FROM group_members WHERE order_id=?',[$toPaid]);
query('UPDATE group_members SET created_at=NOW()-INTERVAL 4 HOUR WHERE id=?',[(int)$toLeader['id']]);
$expiredGroups=cron_expire_group_orders();
check($expiredGroups===1,'cron expires exactly the timed-out group');
check(one('SELECT status FROM orders WHERE id=?',[$toPaid])['status']==='cancelled' && one('SELECT status FROM orders WHERE id=?',[$toPending])['status']==='cancelled','timeout group paid order refunded and pending order closed');
check((int)one('SELECT stock FROM products WHERE id=?',[$pGroupTO])['stock']===5,'timeout refunds restore reserved stock exactly once');
check(one('SELECT status FROM group_buys WHERE id=?',[(int)$gbTO['id']])['status']==='ended','timeout processing ends the activity');
check(cron_expire_group_orders()===0,'cron rerun finds no expired group (idempotent)');
// 5b) 拼团超时退款口径：含会员折扣的订单退款额=实付（小计−券−积分−会员折扣），防多退
query("INSERT INTO products(title,price,stock,category_id,shop_id,status,audit_status) VALUES('拼团会员折扣商品','200.00',5,?,?,1,'approved')",[$category,$shop]); $pGroupMD=(int)$conn->insert_id;
group_buy_save($pGroupMD,20000,2,0,3);
$gbMD=group_buy_active($pGroupMD);
$mdOrder=(int)create_orders($buyer,$pGroupMD,1,$address,'group-md',0,0,0,(int)$gbMD['id'])[0];
query('UPDATE orders SET discount_amount=10.00, points_discount_cents=500, member_discount_cents=1000, points_paid=500 WHERE id=?',[$mdOrder]);
query("UPDATE users SET points=500 WHERE id=?",[$buyer]); // pay 分支会校验积分余额，不足则清零抵扣记录
change_order($mdOrder,$buyer,'pay');
$mdRow=one('SELECT total_amount,discount_amount,points_discount_cents,member_discount_cents FROM orders WHERE id=?',[$mdOrder]);
check(group_refund_cents($mdRow)===17500,'group refund cents subtract member discount along with coupon and points');
$mdLeader=one('SELECT * FROM group_members WHERE order_id=?',[$mdOrder]);
query('UPDATE group_members SET created_at=NOW()-INTERVAL 4 HOUR WHERE id=?',[(int)$mdLeader['id']]);
check(cron_expire_group_orders()===1 && one('SELECT status FROM orders WHERE id=?',[$mdOrder])['status']==='cancelled','member-discount group order refunded and cancelled by timeout cron');
check(one('SELECT id FROM points_log WHERE user_id=? AND type=\'pay\' AND ref_id=? AND change_points=500',[$buyer,$mdOrder])!==null,'group timeout refund returns the points deduction');
// 6) groups.php：未登录被拒、登录后可见自己参的团
function render_groups_page(array $session) {
    global $conn;
    $backupGet=$_GET; $backupSession=$_SESSION;
    $_SESSION=$session; $_GET=[];
    ob_start();
    include __DIR__.'/../groups.php';
    $html=ob_get_clean();
    $_GET=$backupGet; $_SESSION=$backupSession;
    return $html;
}
check(strpos(render_groups_page([]),'user_login.php?next=groups.php')!==false && strpos(render_groups_page([]),'查看您的拼团')!==false,'groups page rejects guests');
$groupsHtml=render_groups_page(['user_id'=>$buyer,'role'=>'user']);
check(strpos($groupsHtml,'拼团测试商品')!==false && strpos($groupsHtml,'团长')!==false && strpos($groupsHtml,'已成团')!==false,'groups page lists buyer own groups with role and status');
// 7) 沙箱退款接口：请求构造正确（不真实联网）+ 不可达网关返回 false
$refundParams=alipay_refund_params('QA-REFUND-1',3000,'QA-REFUND-1-R1');
check($refundParams['method']==='alipay.trade.refund' && $refundParams['sign_type']==='RSA2' && json_decode($refundParams['biz_content'],true)===['out_trade_no'=>'QA-REFUND-1','refund_amount'=>'30.00','out_request_no'=>'QA-REFUND-1-R1'],'alipay refund request construction correct');
check(alipay_verify($refundParams,$appPub),'alipay refund request properly signed');
putenv('ALIPAY_GATEWAY_OVERRIDE=http://127.0.0.1:1/');
check(alipay_trade_refund('QA-REFUND-2',100,'QA-REFUND-2-R1')===false,'alipay refund returns false on unreachable gateway');
putenv('ALIPAY_GATEWAY_OVERRIDE');
// ===== 会员等级体系：阈值种子 / completed 积累 / 退款不扣减 / 折扣叠加 / 对账 cron / 用户中心展示 =====
// 1) 阈值种子与折扣配置
$levels=rows('SELECT id,name,min_spent_cents,discount_percent,points_rate_x10 FROM user_levels ORDER BY min_spent_cents, id');
check(count($levels)===6 && $levels[0]['name']==='白银' && (int)$levels[0]['min_spent_cents']===0 && $levels[1]['name']==='黄金' && (int)$levels[1]['min_spent_cents']===50000 && $levels[2]['name']==='铂金' && (int)$levels[2]['min_spent_cents']===200000,'member level thresholds seeded as six tiers (0/500/2000)');
check((int)$levels[0]['discount_percent']===100 && (int)$levels[1]['discount_percent']===98 && (int)$levels[2]['discount_percent']===95,'member level discounts configured 100/98/95');
check($levels[3]['name']==='白钻' && (int)$levels[3]['min_spent_cents']===500000 && (int)$levels[3]['discount_percent']===93 && (int)$levels[3]['points_rate_x10']===11,'white-diamond tier seeded at 5000 yuan with 93 percent and 1.1x points rate');
check($levels[4]['name']==='黑钻' && (int)$levels[4]['min_spent_cents']===1000000 && (int)$levels[4]['discount_percent']===92 && (int)$levels[4]['points_rate_x10']===12,'black-diamond tier seeded at 10000 yuan with 92 percent and 1.2x points rate');
check($levels[5]['name']==='至尊' && (int)$levels[5]['min_spent_cents']===2000000 && (int)$levels[5]['discount_percent']===90 && (int)$levels[5]['points_rate_x10']===15,'supreme tier seeded at 20000 yuan with 90 percent and 1.5x points rate');
$noOverlap=true; for($li=1;$li<count($levels);$li++){ if((int)$levels[$li]['min_spent_cents']<=(int)$levels[$li-1]['min_spent_cents']) $noOverlap=false; }
check($noOverlap,'member level threshold ranges do not overlap');
// 2) 新用户完成 520 元订单 → 累计实付 520 元并升级黄金档
query("INSERT INTO products(title,price,stock,category_id,shop_id,status,audit_status) VALUES('等级测试商品','520.00',5,?,?,1,'approved')",[$category,$shop]); $pLevel=(int)$conn->insert_id;
$levelUser=insert_user('qa_level_user','user');
query("INSERT INTO user_addresses(user_id,receiver_name,receiver_phone,receiver_address,is_default) VALUES(?,'等级买家','13800000003','测试省测试市等级地址',1)",[$levelUser]); $levelAddress=(int)$conn->insert_id;
$levelOrder=(int)create_orders($levelUser,$pLevel,1,$levelAddress,'level-silver')[0];
change_order($levelOrder,$levelUser,'pay');
$_SESSION['role']='merchant'; change_order($levelOrder,$merchant,'ship',['express_company'=>'测试快递','express_no'=>'LVL00001']);
$_SESSION=['user_id'=>$levelUser,'role'=>'user']; change_order($levelOrder,$levelUser,'receive');
check((int)one('SELECT total_spent_cents FROM users WHERE id=?',[$levelUser])['total_spent_cents']===52000,'completed order accrues actual paid cents');
check((int)one('SELECT level_id FROM users WHERE id=?',[$levelUser])['level_id']===(int)$levels[1]['id'],'buyer upgraded to gold tier at 500 yuan threshold');
check((int)one('SELECT delta_cents FROM level_log WHERE user_id=? AND order_id=?',[$levelUser,$levelOrder])['delta_cents']===52000,'level log records the accrual with paid cents');
// 3) 已完成订单售后退款：累计实付不扣减、不降级
change_order($levelOrder,$levelUser,'after_sale',['reason'=>'完成后申请退货']);
$_SESSION['role']='merchant'; change_order($levelOrder,$merchant,'after_sale_approve');
$_SESSION=['user_id'=>$levelUser,'role'=>'user']; change_order($levelOrder,$levelUser,'after_sale_ship',['return_express_company'=>'测试快递','return_express_no'=>'RETLVL001']);
$_SESSION['role']='merchant'; change_order($levelOrder,$merchant,'after_sale_receive');
$_SESSION=['user_id'=>$levelUser,'role'=>'user'];
check(one('SELECT status FROM after_sale_requests WHERE order_id=?',[$levelOrder])['status']==='refunded','level order after-sale refunded');
check((int)one('SELECT total_spent_cents FROM users WHERE id=?',[$levelUser])['total_spent_cents']===52000 && (int)one('SELECT level_id FROM users WHERE id=?',[$levelUser])['level_id']===(int)$levels[1]['id'],'refund keeps lifetime accrual and level without downgrade');
check(one('SELECT id FROM level_log WHERE user_id=? AND delta_cents<0',[$levelUser])===null,'no negative level log entry is ever written');
// 4) 累计达 2000 元 → 铂金（下一笔 completed 触发重算并写等级变更流水）
query("UPDATE users SET total_spent_cents=200000 WHERE id=?",[$levelUser]);
query("INSERT INTO products(title,price,stock,category_id,shop_id,status,audit_status) VALUES('等级升级商品','20.00',5,?,?,1,'approved')",[$category,$shop]); $pGold=(int)$conn->insert_id;
$goldOrder=(int)create_orders($levelUser,$pGold,1,$levelAddress,'level-gold')[0];
change_order($goldOrder,$levelUser,'pay');
$_SESSION['role']='merchant'; change_order($goldOrder,$merchant,'ship',['express_company'=>'测试快递','express_no'=>'LVL00002']);
$_SESSION=['user_id'=>$levelUser,'role'=>'user']; change_order($goldOrder,$levelUser,'receive');
check((int)one('SELECT total_spent_cents FROM users WHERE id=?',[$levelUser])['total_spent_cents']===201960,'gold order accrues paid cents net of member discount on top of adjusted history');
$goldChange=one('SELECT old_level_id,new_level_id,delta_cents FROM level_log WHERE user_id=? AND delta_cents=0 ORDER BY id DESC LIMIT 1',[$levelUser]);
check((int)$goldChange['old_level_id']===(int)$levels[1]['id'] && (int)$goldChange['new_level_id']===(int)$levels[2]['id'],'buyer upgraded to platinum tier with a zero-delta change log');
// 5) 铂金档下单：member_discount_cents=5%，券门槛按折后小计判定，实付=小计-会员折扣-券
query("INSERT INTO coupons(title,discount_cents,min_spend_cents,total_count) VALUES('等级测试券：满100减10',1000,10000,100)"); $levelCouponId=(int)$conn->insert_id;
coupon_claim($levelUser,$levelCouponId);
$levelCoupon=one('SELECT uc.id FROM user_coupons uc WHERE uc.coupon_id=? AND uc.user_id=?',[$levelCouponId,$levelUser]);
query("INSERT INTO products(title,price,stock,category_id,shop_id,status,audit_status) VALUES('等级折扣商品','200.00',5,?,?,1,'approved')",[$category,$shop]); $pMember=(int)$conn->insert_id;
$goldCouponOrder=(int)create_orders($levelUser,$pMember,1,$levelAddress,'level-coupon-ok',(int)$levelCoupon['id'])[0];
$goldRow=one('SELECT total_amount,discount_amount,member_discount_cents,points_discount_cents FROM orders WHERE id=?',[$goldCouponOrder]);
check($goldRow['total_amount']==='200.00' && (int)$goldRow['member_discount_cents']===1000 && $goldRow['discount_amount']==='10.00' && (int)$goldRow['points_discount_cents']===0,'gold member order records 5 percent member discount plus coupon');
// 券门槛以折后小计为基数：原小计 104 元满 100 门槛、铂金 95 折后 98.80 不满 → 拒单
query("INSERT INTO products(title,price,stock,category_id,shop_id,status,audit_status) VALUES('等级门槛商品','104.00',5,?,?,1,'approved')",[$category,$shop]); $pThreshold=(int)$conn->insert_id;
query("INSERT INTO coupons(title,discount_cents,min_spend_cents,total_count) VALUES('等级门槛券：满100减5',500,10000,100)"); $thresholdCouponId=(int)$conn->insert_id;
coupon_claim($levelUser,$thresholdCouponId);
$levelCoupon2=one('SELECT uc.id FROM user_coupons uc WHERE uc.coupon_id=? AND uc.user_id=?',[$thresholdCouponId,$levelUser]);
rejects(function()use($levelUser,$pThreshold,$levelAddress,$levelCoupon2){create_orders($levelUser,$pThreshold,1,$levelAddress,'level-coupon-threshold',(int)$levelCoupon2['id']);},'coupon threshold judged on member-discounted subtotal');
// 6) 普通会员（100%）订单金额与既有行为完全一致
$plainUser=insert_user('qa_plain_user','user');
query("INSERT INTO user_addresses(user_id,receiver_name,receiver_phone,receiver_address,is_default) VALUES(?,'普通买家','13800000004','测试省测试市普通地址',1)",[$plainUser]); $plainAddress=(int)$conn->insert_id;
$plainOrder=(int)create_orders($plainUser,$pMember,1,$plainAddress,'plain-order')[0];
$plainRow=one('SELECT total_amount,discount_amount,member_discount_cents,points_discount_cents FROM orders WHERE id=?',[$plainOrder]);
check($plainRow['total_amount']==='200.00' && $plainRow['discount_amount']==='0.00' && (int)$plainRow['member_discount_cents']===0 && (int)$plainRow['points_discount_cents']===0,'plain member order keeps legacy amounts with zero member discount');
// 7) 对账 cron：篡改 total_spent 后按 SUM(completed) 口径修正并重算等级
query('UPDATE users SET total_spent_cents=12345 WHERE id=?',[$levelUser]);
check(cron_reconcile_levels()===1,'level reconcile fixes exactly the tampered user');
check((int)one('SELECT total_spent_cents FROM users WHERE id=?',[$levelUser])['total_spent_cents']===53960,'reconcile restores total spent to completed-orders sum');
check((int)one('SELECT level_id FROM users WHERE id=?',[$levelUser])['level_id']===(int)$levels[1]['id'],'reconcile recalculates level from the restored total');
check(cron_reconcile_levels()===0,'reconcile rerun finds no drift');
// 8) 用户中心（京东式枢纽 Dashboard）：未登录登录引导；登录后 Hero 用户卡（会员徽章/进度条/我的会员入口）+ 左侧栏
function render_user_center_page(array $session) {
    global $conn; // user_center.php 在函数作用域内 include，需要全局数据库连接可见
    $backupGet=$_GET; $backupSession=$_SESSION; $backupMethod=$_SERVER['REQUEST_METHOD'] ?? null;
    $_SESSION=$session; $_GET=[]; $_SERVER['REQUEST_METHOD']='GET';
    ob_start();
    include __DIR__.'/../user_center.php';
    $html=ob_get_clean();
    $_GET=$backupGet; $_SESSION=$backupSession;
    if ($backupMethod===null) unset($_SERVER['REQUEST_METHOD']); else $_SERVER['REQUEST_METHOD']=$backupMethod;
    return $html;
}
$guestCenterHtml=render_user_center_page([]);
check(strpos($guestCenterHtml,'登录后查看个人中心')!==false && strpos($guestCenterHtml,'update_profile')===false,'user center dashboard shows login prompt for guests and hosts no profile form');
$memberCenterHtml=render_user_center_page(['user_id'=>$levelUser,'role'=>'user']);
check(strpos($memberCenterHtml,'黄金会员')!==false && strpos($memberCenterHtml,'我的会员 · 权益详情')!==false && strpos($memberCenterHtml,'mm-progress-bar')!==false,'user center hero shows tier badge, member entry and progress bar');
check(strpos($memberCenterHtml,'我的订单')!==false && strpos($memberCenterHtml,'status=pending')!==false && strpos($memberCenterHtml,'我的资产')!==false && strpos($memberCenterHtml,'浏览足迹')!==false,'user center dashboard renders order grid, asset grid and browsing history');
check(strpos($memberCenterHtml,'uc-side')!==false && strpos($memberCenterHtml,'修改资料')!==false && strpos($memberCenterHtml,'安全退出')!==false,'shared sidebar renders profile and logout entries');
check(strpos($memberCenterHtml,'update_profile')===false,'profile form no longer hosted in user center');
// ===== 修改资料页（profile.php）：门禁 / 表单整体迁移落点（口径与原 user_center 表单一致） =====
function render_profile_page(array $session) {
    global $conn;
    $backupGet=$_GET; $backupSession=$_SESSION; $backupMethod=$_SERVER['REQUEST_METHOD'] ?? null;
    $_SESSION=$session; $_GET=[]; $_SERVER['REQUEST_METHOD']='GET';
    ob_start();
    include __DIR__.'/../profile.php';
    $html=ob_get_clean();
    $_GET=$backupGet; $_SESSION=$backupSession;
    if ($backupMethod===null) unset($_SERVER['REQUEST_METHOD']); else $_SERVER['REQUEST_METHOD']=$backupMethod;
    return $html;
}
$guestProfileHtml=render_profile_page([]);
check(strpos($guestProfileHtml,'请先登录后修改个人资料')!==false,'profile page rejects guests with login notice');
$profileHtml=render_profile_page(['user_id'=>$levelUser,'role'=>'user']);
check(strpos($profileHtml,'修改个人资料')!==false && strpos($profileHtml,'name="update_profile"')!==false && strpos($profileHtml,'name="new_password"')!==false,'profile page hosts the migrated profile form');
check(strpos($profileHtml,'uc-side')!==false && strpos($profileHtml,'active')!==false,'profile page shares the sidebar shell');
check(strpos($profileHtml,htmlspecialchars('qa_level_user'))!==false,'profile page prefills current nickname');
// ===== 首页导航栏京东式头像下拉菜单（个人中心唯一入口）：登录态头像+下拉锚点 / 未登录无下拉 =====
function render_index_page(array $session) {
    global $conn;
    $backupGet=$_GET; $backupSession=$_SESSION; $backupMethod=$_SERVER['REQUEST_METHOD'] ?? null;
    $_SESSION=$session; $_GET=[]; $_SERVER['REQUEST_METHOD']='GET';
    ob_start();
    include __DIR__.'/../mall.php';
    $html=ob_get_clean();
    $_GET=$backupGet; $_SESSION=$backupSession;
    if ($backupMethod===null) unset($_SERVER['REQUEST_METHOD']); else $_SERVER['REQUEST_METHOD']=$backupMethod;
    return $html;
}
$navLoggedHtml=render_index_page(['user_id'=>$levelUser,'role'=>'user','username'=>'qa_level_user']);
check(strpos($navLoggedHtml,'user-avatar')!==false && strpos($navLoggedHtml,'user-dropdown')!==false && strpos($navLoggedHtml,'href="member.php"')!==false && preg_match('#class="user-trigger" href="profile\.php"#',$navLoggedHtml)===1,'index nav avatar trigger opens profile page with member anchor in dropdown');
check(strpos($navLoggedHtml,'href="logout.php"')!==false && strpos($navLoggedHtml,'href="user_center.php"')!==false,'index dropdown links user center hub and logout');
check(strpos($navLoggedHtml,'⚙️ 修改资料')===false,'index dropdown no longer duplicates profile entry since trigger opens it directly');
$navGuestHtml=render_index_page([]);
check(strpos($navGuestHtml,'user-dropdown')===false && strpos($navGuestHtml,'登录 / 注册')!==false,'index nav keeps plain login entry for guests without dropdown');
// ===== 我的会员页（member.php）：门禁 / 档位 Hero 与进度条 / 六档对比表 / 至尊顶档文案 =====
function render_member_page(array $session) {
    global $conn; // member.php 在函数作用域内 include，需要全局数据库连接可见
    $backupGet=$_GET; $backupSession=$_SESSION; $backupMethod=$_SERVER['REQUEST_METHOD'] ?? null;
    $_SESSION=$session; $_GET=[]; $_SERVER['REQUEST_METHOD']='GET';
    ob_start();
    include __DIR__.'/../member.php';
    $html=ob_get_clean();
    $_GET=$backupGet; $_SESSION=$backupSession;
    if ($backupMethod===null) unset($_SERVER['REQUEST_METHOD']); else $_SERVER['REQUEST_METHOD']=$backupMethod;
    return $html;
}
$guestMemberHtml=render_member_page([]);
check(strpos($guestMemberHtml,'请先登录后查看我的会员')!==false,'member page rejects guests with login notice');
$goldMemberHtml=render_member_page(['user_id'=>$levelUser,'role'=>'user']);
check(strpos($goldMemberHtml,'黄金 会员')!==false && strpos($goldMemberHtml,'会员档位与权益对比')!==false && strpos($goldMemberHtml,'返回个人中心')!==false,'member page shows tier hero, comparison section and back link');
check(strpos($goldMemberHtml,'白银')!==false && strpos($goldMemberHtml,'黄金')!==false && strpos($goldMemberHtml,'铂金')!==false && strpos($goldMemberHtml,'白钻')!==false && strpos($goldMemberHtml,'黑钻')!==false && strpos($goldMemberHtml,'至尊')!==false,'member page lists all six tiers');
check(strpos($goldMemberHtml,'（当前）')!==false && strpos($goldMemberHtml,'mm-current')!==false,'member page highlights the current tier row');
check(strpos($goldMemberHtml,'还差 ¥')!==false && strpos($goldMemberHtml,'mm-progress-bar')!==false,'member page renders progress bar with remaining amount to next tier');
query('UPDATE users SET total_spent_cents=2000000 WHERE id=?',[$plainUser]);
$supremeMemberHtml=render_member_page(['user_id'=>$plainUser,'role'=>'user']);
check(strpos($supremeMemberHtml,'至尊 会员')!==false && strpos($supremeMemberHtml,'已达最高等级')!==false,'member page shows supreme max-level note without next-tier progress');
query('UPDATE users SET total_spent_cents=0 WHERE id=?',[$plainUser]);
// 9) 积分倍率：白钻（×1.1）确认收货发分按实付分×11/1000 向下取整，倍率取发分时点等级
$rateUser=insert_user('qa_rate_user','user');
query('UPDATE users SET level_id=4 WHERE id=?',[$rateUser]);
query("INSERT INTO products(title,price,stock,category_id,shop_id,status,audit_status) VALUES('倍率测试商品','100.00',5,?,?,1,'approved')",[$category,$shop]); $pRate=(int)$conn->insert_id;
query("INSERT INTO user_addresses(user_id,receiver_name,receiver_phone,receiver_address,is_default) VALUES(?,'倍率买家','13800000005','测试省测试市倍率地址',1)",[$rateUser]); $rateAddress=(int)$conn->insert_id;
$rateOrder=(int)create_orders($rateUser,$pRate,1,$rateAddress,'rate-order')[0];
check((int)one('SELECT member_discount_cents FROM orders WHERE id=?',[$rateOrder])['member_discount_cents']===700,'white-diamond order applies 7 percent member discount at order creation');
change_order($rateOrder,$rateUser,'pay');
$_SESSION['role']='merchant'; change_order($rateOrder,$merchant,'ship',['express_company'=>'测试快递','express_no'=>'RATE00001']);
$_SESSION=['user_id'=>$rateUser,'role'=>'user']; change_order($rateOrder,$rateUser,'receive');
check((int)one('SELECT points FROM users WHERE id=?',[$rateUser])['points']===102,'white-diamond completion grants 102 points at 1.1x rate on 9300 paid cents');
// ===== 结算页最优券推荐：GET 默认选最大面额券，POST 用户选择优先（含"不使用"），无券用户无提示 =====
function render_checkout_page(array $session, array $get, array $post = []) {
    $backupGet=$_GET; $backupPost=$_POST; $backupSession=$_SESSION; $backupMethod=$_SERVER['REQUEST_METHOD'] ?? null;
    $_SESSION=$session; $_GET=$get; $_POST=$post; $_SERVER['REQUEST_METHOD']=($post?'POST':'GET');
    ob_start();
    include __DIR__.'/../checkout.php';
    $html=ob_get_clean();
    $_GET=$backupGet; $_POST=$backupPost; $_SESSION=$backupSession;
    if ($backupMethod===null) unset($_SERVER['REQUEST_METHOD']); else $_SERVER['REQUEST_METHOD']=$backupMethod;
    return $html;
}
query("INSERT INTO coupons(title,discount_cents,min_spend_cents,total_count) VALUES('推荐测试券A：减3',300,0,10)"); $recCouponA=(int)$conn->insert_id;
query("INSERT INTO coupons(title,discount_cents,min_spend_cents,total_count) VALUES('推荐测试券B：减8',800,0,10)"); $recCouponB=(int)$conn->insert_id;
coupon_claim($buyer,$recCouponA); coupon_claim($buyer,$recCouponB);
$checkoutGetHtml=render_checkout_page(['user_id'=>$buyer,'role'=>'user'],['product_id'=>$p1,'quantity'=>1]);
preg_match_all('#<option value="(\d+)"( selected)?>'.preg_quote('推荐测试券','/').'[^（]*（立减 ¥([0-9.]+)#u',$checkoutGetHtml,$optMatches,PREG_SET_ORDER);
$bestDiscountCents=0; foreach ($optMatches as $m) $bestDiscountCents=max($bestDiscountCents,(int)round(((float)$m[3])*100));
$selectedOpt=null; foreach ($optMatches as $m) if (!empty($m[2])) $selectedOpt=$m;
check($selectedOpt!==null && (int)round(((float)$selectedOpt[3])*100)===$bestDiscountCents && $bestDiscountCents===800 && strpos($selectedOpt[0],'推荐测试券B')!==false, 'checkout GET preselects the highest-discount coupon by default');
check(strpos($checkoutGetHtml,'已为你选中最优惠的优惠券')!==false, 'checkout shows best-coupon hint when a coupon is preselected');
$checkoutPostHtml=render_checkout_page(['user_id'=>$buyer,'role'=>'user'],['product_id'=>$p1,'quantity'=>1],['product_id'=>$p1,'quantity'=>1,'user_coupon_id'=>0,'checkout_token'=>'']);
check(strpos($checkoutPostHtml,' selected')===false && strpos($checkoutPostHtml,'已为你选中最优惠的优惠券')!==false, 'checkout POST respects explicit no-coupon choice without preselecting');
// 换券即时重算：POST 不带 submit_order 时仅刷新预览（不建单），实付按所选券渲染
check(strpos(file_get_contents(__DIR__.'/../checkout.php'),'name="user_coupon_id" onchange="this.form.submit()"')!==false, 'coupon select auto-submits for instant preview recompute');
$recBucId=(int)one('SELECT id FROM user_coupons WHERE user_id=? AND coupon_id=?',[$buyer,$recCouponB])['id'];
$checkoutRecomputeHtml=render_checkout_page(['user_id'=>$buyer,'role'=>'user'],['product_id'=>$p1,'quantity'=>1],['product_id'=>$p1,'quantity'=>1,'user_coupon_id'=>$recBucId,'checkout_token'=>'']);
check(strpos($checkoutRecomputeHtml,'优惠券优惠 <strong>- ¥ 8.00')!==false, 'checkout preview recomputes payable with selected coupon without creating order');
$noCouponUser=insert_user('rec-nocoupon-'.bin2hex(random_bytes(4)),'user');
$noCouponHtml=render_checkout_page(['user_id'=>$noCouponUser,'role'=>'user'],['product_id'=>$p1,'quantity'=>1]);
check(strpos($noCouponHtml,'已为你选中最优惠的优惠券')===false && strpos($noCouponHtml,'暂无可用优惠券')!==false, 'checkout hides hint and shows coupon-free hint for users without coupons');
// ===== 优惠券玩法扩展：适用范围（scope）+ 领取后有效期（valid_days）+ 详情页领券 =====
function render_my_coupons_page(array $session) {
    $backupSession=$_SESSION; $backupMethod=$_SERVER['REQUEST_METHOD'] ?? null;
    $_SESSION=$session; $_SERVER['REQUEST_METHOD']='GET';
    ob_start();
    include __DIR__.'/../my_coupons.php';
    $html=ob_get_clean();
    $_SESSION=$backupSession;
    if ($backupMethod===null) unset($_SERVER['REQUEST_METHOD']); else $_SERVER['REQUEST_METHOD']=$backupMethod;
    return $html;
}
query("INSERT INTO products(title,price,stock,category_id,shop_id,status,audit_status) VALUES('范围测试商品A','20.00',5,?,?,1,'approved')",[$category,$shop]); $pScopeA=(int)$conn->insert_id;
query("INSERT INTO products(title,price,stock,category_id,shop_id,status,audit_status) VALUES('范围测试商品B','20.00',5,?,?,1,'approved')",[$category,$shop]); $pScopeB=(int)$conn->insert_id;
// --- 适用范围：指定商品券用于该商品订单生效、用于其他商品订单被拒（服务端权威校验） ---
query("INSERT INTO coupons(title,discount_cents,min_spend_cents,total_count,scope,product_id) VALUES('指定商品券A',500,0,10,'product',?)",[$pScopeA]); $scopeCouponA=(int)$conn->insert_id;
query("INSERT INTO coupons(title,discount_cents,min_spend_cents,total_count,scope,product_id) VALUES('指定商品券B',500,0,10,'product',?)",[$pScopeB]); $scopeCouponB=(int)$conn->insert_id;
coupon_claim($buyer,$scopeCouponA);
$scopeUcId=(int)one('SELECT id FROM user_coupons WHERE coupon_id=? AND user_id=?',[$scopeCouponA,$buyer])['id'];
$scopeOrder=(int)create_orders($buyer,$pScopeA,1,$address,'scope-ok',$scopeUcId)[0];
check(one('SELECT discount_amount FROM orders WHERE id=?',[$scopeOrder])['discount_amount']==='5.00' && one('SELECT status FROM user_coupons WHERE id=?',[$scopeUcId])['status']==='used','scope product coupon applies to order containing the product and is consumed');
$rejected=false;
query("INSERT INTO coupons(title,discount_cents,min_spend_cents,total_count,scope,product_id) VALUES('指定商品券A2',500,0,10,'product',?)",[$pScopeA]); $scopeCouponA2=(int)$conn->insert_id;
coupon_claim($buyer,$scopeCouponA2);
$scopeUcId2=(int)one('SELECT id FROM user_coupons WHERE coupon_id=? AND user_id=?',[$scopeCouponA2,$buyer])['id'];
try { create_orders($buyer,$pScopeB,1,$address,'scope-reject',$scopeUcId2); } catch (DomainException $e) { $rejected=strpos($e->getMessage(),'仅适用于指定商品')!==false; }
check($rejected,'scope product coupon rejected server-side for order without the product');
// --- 结算页下拉按范围过滤（展示层），权威校验已在 consume 层验证 ---
coupon_claim($other,$scopeCouponA); coupon_claim($other,$scopeCouponB);
$checkoutScopeA=render_checkout_page(['user_id'=>$other,'role'=>'user'],['product_id'=>$pScopeA,'quantity'=>1]);
check(strpos($checkoutScopeA,'指定商品券A')!==false && strpos($checkoutScopeA,'指定商品券B')===false,'checkout dropdown shows product-scoped coupon only for matching product');
$checkoutScopeB=render_checkout_page(['user_id'=>$other,'role'=>'user'],['product_id'=>$pScopeB,'quantity'=>1]);
check(strpos($checkoutScopeB,'指定商品券A')===false,'checkout dropdown hides product-scoped coupon for other product');
// --- 详情页领券区块：全场券+指定本商品券展示，其他商品指定券不展示，未登录登录链接带回跳 ---
query("INSERT INTO coupons(title,discount_cents,min_spend_cents,total_count) VALUES('详情页全场券',200,0,10)"); $couponAllDetail=(int)$conn->insert_id;
$backupSessCoupon=$_SESSION;
$_SESSION=[];
$guestDetail=render_detail_page(['id'=>$pScopeA]);
check(strpos($guestDetail,'详情页全场券')!==false && strpos($guestDetail,'指定商品券A')!==false && strpos($guestDetail,'指定商品券B')===false,'product detail shows all-scope and matching coupons only');
check(strpos($guestDetail,'user_login.php?next=')!==false && strpos($guestDetail,'登录后领取')!==false,'guest detail coupon block links to login with return url');
$claimUser=insert_user('detail-claim-'.bin2hex(random_bytes(4)),'user');
$_SESSION=['user_id'=>$claimUser,'role'=>'user'];
$claimDetail=render_detail_page(['id'=>$pScopeA]);
check(preg_match('#<form class="inline" method="post"[^>]*>.*?claim_coupon_id#s',$claimDetail)===1,'logged-in detail renders claim button');
check(strpos(coupon_claim($claimUser,$scopeCouponA),'领取成功')===0,'detail claim succeeds via coupon_claim');
check(coupon_claim($claimUser,$scopeCouponA)==='您已领取过该优惠券','duplicate claim blocked with idempotent message');
$claimedAgain=render_detail_page(['id'=>$pScopeA]);
check(strpos($claimedAgain,'指定商品券A')===false || strpos($claimedAgain,'value="'.(int)$scopeCouponA.'"')===false,'claimed coupon no longer offered on detail page');
$_SESSION=$backupSessCoupon;
// --- 领取后有效期：valid_days=1 领取后过期不可用但保留记录；NULL 永久 ---
query("INSERT INTO coupons(title,discount_cents,min_spend_cents,total_count,valid_days) VALUES('限时领取券',300,0,10,1)"); $validDaysCoupon=(int)$conn->insert_id;
coupon_claim($buyer,$validDaysCoupon);
$vdUcId=(int)one('SELECT id FROM user_coupons WHERE coupon_id=? AND user_id=?',[$validDaysCoupon,$buyer])['id'];
query('UPDATE user_coupons SET claimed_at=NOW()-INTERVAL 2 DAY WHERE id=?',[$vdUcId]);
check(!in_array($vdUcId,array_column(coupons_for_user($buyer),'id'),true),'valid_days expired coupon excluded from usable coupon list');
$vdRejected=false;
try { create_orders($buyer,$pScopeA,1,$address,'vd-reject',$vdUcId); } catch (DomainException $e) { $vdRejected=strpos($e->getMessage(),'已过期')!==false; }
check($vdRejected,'valid_days expired coupon rejected at consume before pricing');
$myCouponsHtml=render_my_coupons_page(['user_id'=>$buyer,'role'=>'user']);
check(strpos($myCouponsHtml,'【已过期】')!==false && one('SELECT status FROM user_coupons WHERE id=?',[$vdUcId])['status']==='unused','my coupons shows expired badge while record status intact');
coupon_claim($buyer,$couponAllDetail);
query('UPDATE user_coupons SET claimed_at=NOW()-INTERVAL 40 DAY WHERE coupon_id=? AND user_id=?',[$couponAllDetail,$buyer]);
check(in_array((int)one('SELECT id FROM user_coupons WHERE coupon_id=? AND user_id=?',[$couponAllDetail,$buyer])['id'],array_column(coupons_for_user($buyer),'id'),true),'coupon without valid_days stays usable regardless of claimed age');
// --- 后台新字段：白名单校验与持久化、页面渲染 ---
rejects(function () { admin_create_coupon('范围校验券',500,0,10,0,'','product',999999,''); }, 'admin coupon create rejects nonexistent scope product');
rejects(function () { admin_create_coupon('天数校验券',500,0,10,0,'','all',0,'0'); }, 'admin coupon create rejects invalid valid_days');
rejects(function () { admin_create_coupon('枚举校验券',500,0,10,0,'','bogus',0,''); }, 'admin coupon create rejects invalid scope enum');
$adminScopeId=admin_create_coupon('后台范围券',500,0,10,0,'','product',$pScopeA,7);
$adminScopeRow=one('SELECT scope,product_id,valid_days FROM coupons WHERE id=?',[$adminScopeId]);
check($adminScopeRow['scope']==='product' && (int)$adminScopeRow['product_id']===(int)$pScopeA && (int)$adminScopeRow['valid_days']===7,'admin coupon create persists scope product and valid days');
$adminAllId=admin_create_coupon('后台全场天数券',500,0,10,0,'','all',0,'3');
$adminAllRow=one('SELECT scope,product_id,valid_days FROM coupons WHERE id=?',[$adminAllId]);
check($adminAllRow['scope']==='all' && $adminAllRow['product_id']===null && (int)$adminAllRow['valid_days']===3,'admin coupon create persists all scope with null product');
$_SERVER['REMOTE_ADDR']='127.0.0.1';
$backupRemoteAdmin=$backupRemote ?? null;
$_SESSION['admin']=['id'=>$superId]; refresh_admin_session();
ob_start(); include __DIR__.'/../admin/coupons.php'; $adminCouponPage=ob_get_clean();
check(strpos($adminCouponPage,'适用商品')!==false && strpos($adminCouponPage,'领取后有效天数')!==false && strpos($adminCouponPage,'指定：范围测试商品A')!==false,'admin coupon page renders new fields and scope column');
unset($_SESSION['admin']);
if ($backupRemoteAdmin!==null) $_SERVER['REMOTE_ADDR']=$backupRemoteAdmin; else unset($_SERVER['REMOTE_ADDR']);
// ===== 拍照搜同款（lib/image_search.php：override 注入 / 防御清洗 / 无密钥降级 / 关键词检索 / 页面上传与拒绝） =====
require_once __DIR__.'/../lib/image_search.php';
// 1) override 注入模型响应：清洗出关键词（非法字符过滤、去重、去空、非字符串丢弃、超长截 12 字）
putenv('IMAGE_SEARCH_OVERRIDE=["连衣裙", "雪纺长裙", "  ", "【夏季】款", "连衣裙", "一二三四五六七八九十一二三四五六七八九", 123, "真丝"]');
check(image_search_keywords('data:image/png;base64,qa')===['连衣裙','雪纺长裙','夏季款','一二三四五六七八九十一二','真丝'],'image search override sanitizes keywords with illegal-char filter dedup and 12-char cap');
// 2) 超限词数截断到 8
putenv('IMAGE_SEARCH_OVERRIDE='.json_encode(['词一','词二','词三','词四','词五','词六','词七','词八','词九','词十']));
check(count(image_search_keywords('data:image/png;base64,qa'))===8,'image search truncates to at most 8 keywords');
// 3) 非法响应降级为空数组
putenv('IMAGE_SEARCH_OVERRIDE=抱歉，我无法识别这张图片');
check(image_search_keywords('data:image/png;base64,qa')===[],'non-JSON model response degrades to empty keyword list');
putenv('IMAGE_SEARCH_OVERRIDE');
// 4) 无密钥优雅降级为 null
check(image_search_keywords('data:image/png;base64,qa','')===null,'missing api key degrades gracefully to null');
// 5) 关键词检索复用现有可见口径：命中在售商品、无结果词返回空
$matched=image_search_results(['平台']);
check(isset($matched['平台']) && in_array((int)$p1,array_map('intval',array_column($matched['平台'],'id')),true),'image search results match visible products by keyword');
check(image_search_results(['绝无匹配词xyzq'])===['绝无匹配词xyzq'=>[]],'image search returns empty list for unmatched keyword');
// 6) search_image.php：合法上传 + override → 渲染关键词与结果；非法类型/超大小拒绝
function render_search_image_page(array $session, array $post, array $files) {
    $backupPost=$_POST; $backupFiles=$_FILES; $backupSession=$_SESSION; $backupMethod=$_SERVER['REQUEST_METHOD'] ?? null;
    $_POST=$post; $_FILES=$files; $_SESSION=$session; $_SERVER['REQUEST_METHOD']='POST';
    ob_start();
    include __DIR__.'/../search_image.php';
    $html=ob_get_clean();
    $_POST=$backupPost; $_FILES=$backupFiles; $_SESSION=$backupSession;
    if ($backupMethod===null) unset($_SERVER['REQUEST_METHOD']); else $_SERVER['REQUEST_METHOD']=$backupMethod;
    return $html;
}
$qaPng=base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==');
$qaImgPath=tempnam(sys_get_temp_dir(),'qa_').'.png'; file_put_contents($qaImgPath,$qaPng);
putenv('IMAGE_SEARCH_OVERRIDE=["平台"]');
$sessionImg=['user_id'=>$buyer,'role'=>'user','csrf_token'=>'qa-csrf'];
$imgHtml=render_search_image_page($sessionImg,['csrf_token'=>'qa-csrf'],['image'=>['name'=>'shot.png','type'=>'image/png','tmp_name'=>$qaImgPath,'error'=>0,'size'=>strlen($qaPng)]]);
check(strpos($imgHtml,'拍照搜同款')!==false && strpos($imgHtml,'平台测试商品')!==false && strpos($imgHtml,'index.php?keyword='.urlencode('平台'))!==false,'image search page renders matched keyword chip and product results');
putenv('IMAGE_SEARCH_OVERRIDE');
$qaTxtPath=tempnam(sys_get_temp_dir(),'qa_').'.txt'; file_put_contents($qaTxtPath,'not an image');
$txtHtml=render_search_image_page($sessionImg,['csrf_token'=>'qa-csrf'],['image'=>['name'=>'a.txt','type'=>'text/plain','tmp_name'=>$qaTxtPath,'error'=>0,'size'=>12]]);
check(strpos($txtHtml,'仅支持 JPG、PNG 或 WEBP 图片')!==false,'image search rejects non-image upload type');
$bigHtml=render_search_image_page($sessionImg,['csrf_token'=>'qa-csrf'],['image'=>['name'=>'big.png','type'=>'image/png','tmp_name'=>$qaTxtPath,'error'=>0,'size'=>6*1024*1024]]);
check(strpos($bigHtml,'图片不能超过 5MB')!==false,'image search rejects oversized upload');
@unlink($qaImgPath); @unlink($qaTxtPath);
check(strpos(file_get_contents(__DIR__.'/../views/index.php'),'search_image.php')!==false,'homepage search bar links to image search entry');
// ===== 预售定金：两段支付全链路（下单金额/回调置待付尾款/补尾款/券积分拼团购物车全拒/截止/3h与7d窗口/后台校验/页面落点） =====
// 1) 后台字段校验（parse_presale_fields，服务端权威）
rejects(function(){parse_presale_fields(5000,['presale'=>'1','deposit_price'=>'0','presale_end_at'=>'2027-01-01 00:00:00']);},'presale deposit must be positive');
rejects(function(){parse_presale_fields(5000,['presale'=>'1','deposit_price'=>'50.01','presale_end_at'=>'2027-01-01 00:00:00']);},'presale deposit must be below price');
rejects(function(){parse_presale_fields(5000,['presale'=>'1','deposit_price'=>'5.00','presale_end_at'=>'']);},'presale requires deposit end time');
rejects(function(){parse_presale_fields(5000,['presale'=>'1','deposit_price'=>'5.00','presale_end_at'=>'2020-01-01 00:00:00']);},'presale end time must be in the future');
$futureEnd=date('Y-m-d H:i:s',time()+86400);
check(parse_presale_fields(5000,['presale'=>'1','deposit_price'=>'5.00','presale_end_at'=>$futureEnd])===[1,500,$futureEnd],'valid presale fields parse to enabled deposit and end');
check(parse_presale_fields(5000,[])===[0,null,null],'unchecked presale clears all presale fields');
// 2) 预售下单服务端强制校验：券/积分/拼团/购物车/非预售/过期全被拒
query("INSERT INTO products(title,price,stock,category_id,shop_id,status,audit_status,presale,deposit_cents,presale_end_at) VALUES('预售测试商品','50.00',10,?,?,1,'approved',1,500,?)",[$category,$shop,$futureEnd]); $pPresale=(int)$conn->insert_id;
query("INSERT INTO coupons(title,discount_cents,min_spend_cents,total_count) VALUES('预售拒绝测试券',100,0,10)"); $psCouponId=(int)$conn->insert_id;
coupon_claim($buyer,$psCouponId);
$psUc=(int)one('SELECT id FROM user_coupons WHERE coupon_id=? AND user_id=?',[$psCouponId,$buyer])['id'];
rejects(function()use($buyer,$pPresale,$address,$psUc){create_orders($buyer,$pPresale,1,$address,'presale-coupon',$psUc);},'presale order rejects coupons');
rejects(function()use($buyer,$pPresale,$address){create_orders($buyer,$pPresale,1,$address,'presale-points',0,0,1);},'presale order rejects points deduction');
rejects(function()use($buyer,$pPresale,$address){create_orders($buyer,$pPresale,1,$address,'presale-group',0,0,0,999999);},'presale order rejects group buy');
query('INSERT INTO cart(user_id,product_id,quantity) VALUES(?,?,1)',[$buyer,$pPresale]);
rejects(function()use($buyer,$address){create_orders($buyer,0,1,$address,'presale-cart');},'cart checkout path rejected for presale product');
query('DELETE FROM cart WHERE user_id=? AND product_id=?',[$buyer,$pPresale]);
rejects(function()use($buyer,$p1,$address){create_orders($buyer,$p1,1,$address,'presale-false',0,0,0,0,1);},'presale flag rejected for non-presale product');
query("INSERT INTO products(title,price,stock,category_id,status,audit_status,presale,deposit_cents,presale_end_at) VALUES('预售过期商品','30.00',5,?,1,'approved',1,300,'2020-01-01 00:00:00')",[$category]); $pPresaleExpired=(int)$conn->insert_id;
rejects(function()use($buyer,$pPresaleExpired,$address){create_orders($buyer,$pPresaleExpired,1,$address,'presale-expired',0,0,0,0,1);},'expired presale cannot take deposit orders');
// 3) 定金订单：total=全价、pay_stage=deposit、无任何折扣，应付=定金×数量
$depOrder=(int)create_orders($buyer,$pPresale,1,$address,'presale-deposit',0,0,0,0,1)[0];
$depRow=one('SELECT total_amount,pay_stage,paid_cents,status,member_discount_cents,points_paid FROM orders WHERE id=?',[$depOrder]);
check($depRow['total_amount']==='50.00' && $depRow['pay_stage']==='deposit' && (float)$depRow['paid_cents']===0.0 && $depRow['status']==='pending' && (int)$depRow['member_discount_cents']===0 && (int)$depRow['points_paid']===0,'presale order records full total with deposit stage and zero discounts');
check(order_payable_cents(one('SELECT * FROM orders WHERE id=?',[$depOrder]))===500,'deposit-stage payable equals deposit cents times quantity');
// 4) 定金支付成功：不进待发货（保持 pending 待付尾款），记录已付定金
change_order($depOrder,$buyer,'pay');
$depPaidRow=one('SELECT status,pay_stage,paid_cents,paid_at FROM orders WHERE id=?',[$depOrder]);
check($depPaidRow['status']==='pending' && $depPaidRow['pay_stage']==='deposit' && $depPaidRow['paid_cents']==='5.00' && $depPaidRow['paid_at']!==null,'deposit payment keeps order pending with paid deposit recorded');
// 5) 已付定金单不受 3 小时关单窗口影响
query('UPDATE orders SET created_at=NOW()-INTERVAL 4 HOUR WHERE id=?',[$depOrder]);
expire_orders($buyer);
check(one('SELECT status FROM orders WHERE id=?',[$depOrder])['status']==='pending','deposit-paid order survives the 3-hour close window');
// 6) 补尾款：pay_stage=balance、status=paid、paid_cents=total，之后走正常发货收货
change_order($depOrder,$buyer,'pay');
$balRow=one('SELECT status,pay_stage,paid_cents FROM orders WHERE id=?',[$depOrder]);
check($balRow['status']==='paid' && $balRow['pay_stage']==='balance' && $balRow['paid_cents']==='50.00','balance payment completes presale order into normal flow');
$_SESSION['role']='merchant'; change_order($depOrder,$merchant,'ship',['express_company'=>'测试快递','express_no'=>'PRE00001']); $_SESSION['role']='user';
change_order($depOrder,$buyer,'receive');
check(one('SELECT status FROM orders WHERE id=?',[$depOrder])['status']==='completed','paid-in-full presale order flows through ship and receive normally');
// 7) 已付定金单不可自行取消
$depOrder2=(int)create_orders($buyer,$pPresale,1,$address,'presale-cancel',0,0,0,0,1)[0];
change_order($depOrder2,$buyer,'pay');
rejects(function()use($depOrder2,$buyer){change_order($depOrder2,$buyer,'cancel');},'deposit-paid presale order cannot be self-cancelled');
// 8) 尾款超时 cron：超 7 天关单退定金（演示支付直接退）、幂等重扫
query('UPDATE orders SET paid_at=NOW()-INTERVAL 8 DAY WHERE id=?',[$depOrder2]);
$presaleStockBefore=(int)one('SELECT stock FROM products WHERE id=?',[$pPresale])['stock'];
check(cron_close_presale_balance_timeout()===1,'presale balance timeout cron closes exactly the overdue order');
check(one('SELECT status FROM orders WHERE id=?',[$depOrder2])['status']==='cancelled' && (int)one('SELECT stock FROM products WHERE id=?',[$pPresale])['stock']===$presaleStockBefore+1,'presale timeout close refunds deposit and restores stock once');
check(cron_close_presale_balance_timeout()===0,'presale balance timeout cron rerun finds nothing to do');
// 9) 未付定金单仍走 3 小时关单窗口
$depPending=(int)create_orders($buyer,$pPresale,1,$address,'presale-pending3h',0,0,0,0,1)[0];
query('UPDATE orders SET created_at=NOW()-INTERVAL 4 HOUR WHERE id=?',[$depPending]);
check(cron_close_timeout_orders()===1,'unpaid deposit order still closed by the 3-hour timeout cron');
// 10) 沙箱回调按阶段金额校验：定金金额应答 success 且置待付尾款
putenv('ALIPAY_VERIFY_KEY_OVERRIDE='.$verifyKeyB64);
$depNotify=(int)create_orders($buyer,$pPresale,1,$address,'presale-notify',0,0,0,0,1)[0];
$depNotifyRow=one('SELECT * FROM orders WHERE id=?',[$depNotify]);
$notifyParams=alipay_sign(['out_trade_no'=>$depNotifyRow['order_no'],'trade_status'=>'TRADE_SUCCESS','total_amount'=>'5.00']);
$notifyResp=render_alipay_page(__DIR__.'/../pay_notify.php',['user_id'=>$buyer,'role'=>'user'],[],$notifyParams);
check(trim($notifyResp)==='success' && one('SELECT status FROM orders WHERE id=?',[$depNotify])['status']==='pending' && one('SELECT paid_cents FROM orders WHERE id=?',[$depNotify])['paid_cents']==='5.00','pay_notify deposit callback accepts stage amount and sets awaiting-balance state');
putenv('ALIPAY_VERIFY_KEY_OVERRIDE');
// 11) 页面落点：详情页预售标记/定金/截止与去购物车禁用、我的订单待付尾款、结算页定金预览与券积分隐藏
function render_my_orders_page(array $session) {
    $backupGet=$_GET; $backupSession=$_SESSION; $backupMethod=$_SERVER['REQUEST_METHOD'] ?? null;
    $_SESSION=$session; $_GET=[];
    ob_start();
    include __DIR__.'/../my_orders.php';
    $html=ob_get_clean();
    $_GET=$backupGet; $_SESSION=$backupSession;
    if ($backupMethod===null) unset($_SERVER['REQUEST_METHOD']); else $_SERVER['REQUEST_METHOD']=$backupMethod;
    return $html;
}
$presaleDetailHtml=render_detail_page(['id'=>$pPresale]);
check(strpos($presaleDetailHtml,'预售')!==false && strpos($presaleDetailHtml,'定金 ¥ 5.00')!==false && strpos($presaleDetailHtml,'立即购买（支付定金）')!==false && strpos($presaleDetailHtml,'加入购物车')===false,'detail page shows presale badge deposit and deposit-buy button while hiding cart add');
$myOrdersHtml=render_my_orders_page(['user_id'=>$buyer,'role'=>'user']);
check(strpos($myOrdersHtml,'待付尾款')!==false && strpos($myOrdersHtml,'补尾款')!==false,'my orders shows awaiting-balance badge and top-up button');
$presaleCheckoutHtml=render_checkout_page(['user_id'=>$buyer,'role'=>'user'],['product_id'=>$pPresale,'quantity'=>1]);
check(strpos($presaleCheckoutHtml,'当前为预售商品')!==false && strpos($presaleCheckoutHtml,'¥ 5.00')!==false && strpos($presaleCheckoutHtml,'使用优惠券')===false && strpos($presaleCheckoutHtml,'使用积分抵扣')===false,'checkout preview shows presale deposit and hides coupon and points options');
$superSession=bin2hex(random_bytes(24));$operatorSession=bin2hex(random_bytes(24));
// 会话必须落在 php.ini 的 session.save_path（2026-10-24 修复：原先写 sys_get_temp_dir()，与 Web 服务器读取路径错位，
// HTTP 回归里管理员从未真正登录过，驳回/审核类断言一直在静默空跑）
foreach ([$superSession=>$superId,$operatorSession=>$operatorId] as $sid=>$aid) {
    session_id($sid);session_start();$_SESSION=['admin'=>['id'=>$aid]];refresh_admin_session();csrf_token();session_write_close();
}
file_put_contents(__DIR__.'/state.json',json_encode(['database'=>$testDb,'buyer'=>$buyer,'other'=>$other,'merchant'=>$merchant,'admin'=>$admin,'address'=>$address,'platform_product'=>$p1,'shop_product'=>$p2,'shop'=>$shop,'completed_item'=>(int)$item['id'],'super_id'=>$superId,'operator_id'=>$operatorId,'super_session'=>$superSession,'operator_session'=>$operatorSession],JSON_PRETTY_PRINT));
// ===== 全站 PHP 响应统一禁缓存：config/db.php 公共链路 + help.php 独立静态页链路（CLI 守卫防 tests/cron 报错） =====
check(strpos(file_get_contents(__DIR__.'/../config/db.php'),"Cache-Control: no-cache, must-revalidate")!==false && strpos(file_get_contents(__DIR__.'/../config/db.php'),"PHP_SAPI !== 'cli'")!==false && strpos(file_get_contents(__DIR__.'/../config/db.php'),'headers_sent')!==false,'db entry sends no-cache headers for web SAPI only');
check(strpos(file_get_contents(__DIR__.'/../help.php'),'Cache-Control: no-cache')!==false && strpos(file_get_contents(__DIR__.'/../help.php'),'headers_sent')!==false,'help page sends no-cache headers outside the db entry chain');
// ===== 演示物流：轨迹引擎确定性 + 发货地字段 + express_detail 渲染 =====
require_once __DIR__.'/../lib/logistics.php';
$lgOrder=['shipped_at'=>date('Y-m-d H:i:s',time()-20*3600),'receiver_address'=>'广东省深圳市南山区科技园路 1 号'];
$lgTrack=logistics_track($lgOrder,'浙江省杭州市西湖区文一西路 100 号');
check($lgTrack['stage']==='运输中' && $lgTrack['percent']>13 && $lgTrack['percent']<83,'simulated logistics stage matches elapsed time');
check(count($lgTrack['events'])===6 && $lgTrack['events'][2]['done']===true && $lgTrack['events'][3]['done']===false && $lgTrack['events'][5]['done']===false,'simulated logistics events reveal progressively by time');
check(logistics_city('广东省深圳市南山区科技园路 1 号')==='广东省深圳市' && logistics_city('北京市朝阳区x路')==='北京市','logistics city parser extracts city segment');
$lgDone=logistics_track(['shipped_at'=>date('Y-m-d H:i:s',time()-72*3600),'receiver_address'=>'上海市浦东新区'],'');
check($lgDone['stage']==='已签收','simulated logistics completes after 48h');
$lgBackupSession=$_SESSION; $lgBackupGet=$_GET; $lgBackupMethod=$_SERVER['REQUEST_METHOD'] ?? null;
$_SESSION=['user_id'=>$buyer,'role'=>'user']; $_GET=['order_id'=>$cronShip];
ob_start(); include __DIR__.'/../express_detail.php'; $lgExprHtml=ob_get_clean();
$_GET=$lgBackupGet; $_SESSION=$lgBackupSession;
if ($lgBackupMethod===null) unset($_SERVER['REQUEST_METHOD']); else $_SERVER['REQUEST_METHOD']=$lgBackupMethod;
check(is_string($lgExprHtml) && strpos($lgExprHtml,'物流轨迹')!==false && strpos($lgExprHtml,'演示物流说明')!==false && strpos($lgExprHtml,$cronShipExpressNo ?? 'CRON00001')!==false,'express detail renders simulated logistics timeline');
check(strpos(file_get_contents(__DIR__.'/../express_detail.php'),'webapi.amap.com/maps')!==false && strpos(file_get_contents(__DIR__.'/../express_detail.php'),'_AMapSecurityConfig')!==false && strpos(file_get_contents(__DIR__.'/../express_detail.php'),'lg-map-err')!==false,'express detail wires interactive AMap with security config and static fallback');
check(strpos(file_get_contents(__DIR__.'/../express_detail.php'),'startIdx')!==false && strpos(file_get_contents(__DIR__.'/../express_detail.php'),'path.slice(startIdx)')!==false,'express map truck position aligns with logistics progress instead of replaying from origin');
check(strpos(file_get_contents(__DIR__.'/../config/secrets.example.php'),"define('AMAP_JS_KEY', '')")!==false && strpos(file_get_contents(__DIR__.'/../config/secrets.example.php'),"define('AMAP_JS_SECURITY', '')")!==false,'secrets template declares interactive map key slots');
// ===== 方向 A 安全加固：限流原语 + 认证/发码/注册/定位接口限流 =====
check((bool)one("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='rate_limit_hits'",[]),'rate limit table exists');
$rlB = 'test:rl:' . uniqid();
check(rate_limit_hit($rlB, 2, 600) === true && rate_limit_hit($rlB, 2, 600) === true && rate_limit_hit($rlB, 2, 600) === false, 'rate limit bucket fills and blocks at cap');
rate_limit_clear($rlB);
check(rate_limit_ok($rlB, 2, 600) === true, 'rate limit clear restores capacity');
$rlUser = 'rluser' . time() . rand(100, 999);
query('INSERT INTO users (username,password,email,role) VALUES (?,?,?,?)', [$rlUser, password_hash('rlpass123', PASSWORD_DEFAULT), $rlUser . '@example.com', 'user']);
$rlUserId = (int)one('SELECT id FROM users WHERE username=?', [$rlUser])['id'];
$rlIdBucket = 'login-id:' . mb_strtolower($rlUser);
for ($i = 0; $i < RATE_LOGIN_ID_MAX; $i++) query('INSERT INTO rate_limit_hits (bucket_key, hit_at) VALUES (?, NOW() - INTERVAL 1 SECOND)', [rate_limit_bucket_key($rlIdBucket)]);
$rlBackupSession = $_SESSION; $rlBackupPost = $_POST; $rlBackupGet = $_GET; $rlBackupMethod = $_SERVER['REQUEST_METHOD'] ?? null; $rlBackupAddr = $_SERVER['REMOTE_ADDR'] ?? null;
$_SESSION = ['csrf_token' => 'qa-csrf'];
$_POST = ['login_type' => 'account', 'username' => $rlUser, 'password' => 'rlpass123', 'csrf_token' => 'qa-csrf', 'next' => ''];
$_SERVER['REQUEST_METHOD'] = 'POST'; $_SERVER['REMOTE_ADDR'] = '203.0.113.9';
ob_start(); include __DIR__ . '/../user_login.php'; $rlHtml = ob_get_clean();
check(strpos($rlHtml, '尝试次数过多') !== false, 'rate-limited login blocked before credential check');
check((int)one('SELECT COUNT(*) c FROM rate_limit_hits WHERE bucket_key=?', [rate_limit_bucket_key($rlIdBucket)])['c'] === RATE_LOGIN_ID_MAX, 'blocked login does not add counter rows');
query('DELETE FROM rate_limit_hits WHERE bucket_key=?', [rate_limit_bucket_key($rlIdBucket)]);
$_SESSION = ['csrf_token' => 'qa-csrf'];
$rlLoginScript = tempnam(sys_get_temp_dir(), 'qa_') . '.php';
file_put_contents($rlLoginScript, '<?php $_SERVER["REQUEST_METHOD"]="POST";$_SERVER["REMOTE_ADDR"]="203.0.113.9";$_POST=["login_type"=>"account","username"=>' . var_export($rlUser, true) . ',"password"=>"rlpass123","csrf_token"=>"qa-csrf","next"=>""];$_SESSION=["csrf_token"=>"qa-csrf"];require ' . var_export(realpath(__DIR__ . '/../user_login.php'), true) . ';');
putenv('DB_NAME=' . $testDb);
$rlLoginOut = shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($rlLoginScript) . ' 2>NUL');
putenv('DB_NAME');
unlink($rlLoginScript);
check(strpos((string)$rlLoginOut, '账号或密码错误') === false && strpos((string)$rlLoginOut, '尝试次数过多') === false, 'successful login passes rate limit gate');
check((int)one('SELECT COUNT(*) c FROM rate_limit_hits WHERE bucket_key=?', [rate_limit_bucket_key($rlIdBucket)])['c'] === 0, 'successful login clears account failure bucket');
$rlSendScript = tempnam(sys_get_temp_dir(), 'qa_') . '.php';
file_put_contents($rlSendScript, '<?php $_SERVER["REQUEST_METHOD"]="POST";$_SERVER["REMOTE_ADDR"]=isset($argv[2])?$argv[2]:"";$_POST=["email"=>$argv[1],"csrf_token"=>"qa-csrf"];$_SESSION=["csrf_token"=>"qa-csrf"];require ' . var_export(realpath(__DIR__ . '/../email_login_code.php'), true) . ';');
putenv('DB_NAME=' . $testDb);
$rlSendJson = shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($rlSendScript) . ' ' . escapeshellarg('rl-code-' . time() . '@example.com') . ' 203.0.113.10 2>NUL');
for ($i = 0; $i < RATE_SEND_IP_MAX; $i++) query('INSERT INTO rate_limit_hits (bucket_key, hit_at) VALUES (?, NOW() - INTERVAL 1 SECOND)', [rate_limit_bucket_key('send-ip:203.0.113.10')]);
$rlSendJson2 = shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($rlSendScript) . ' ' . escapeshellarg('rl-code2-' . time() . '@example.com') . ' 203.0.113.10 2>NUL');
putenv('DB_NAME');
unlink($rlSendScript);
check(strpos((string)$rlSendJson, '"success":true') !== false, 'code send allowed under IP quota');
check(strpos((string)$rlSendJson2, '"success":false') !== false && strpos((string)$rlSendJson2, '请求过于频繁') !== false, 'code send rejected when IP over quota');
$_SERVER['REMOTE_ADDR'] = '203.0.113.11';
$rlFpwUser = 'rlfpw' . time() . rand(100, 999);
$rlFpwEmail = 'rl-fpw-' . time() . '@example.com';
query('INSERT INTO users (username,password,email,role) VALUES (?,?,?,?)', [$rlFpwUser, password_hash('rlpass123', PASSWORD_DEFAULT), $rlFpwEmail, 'user']);
$_POST = ['email' => $rlFpwEmail, 'csrf_token' => 'qa-csrf'];
ob_start(); include __DIR__ . '/../forgot_password.php'; ob_end_clean();
check((bool)one('SELECT id FROM password_reset_codes WHERE email=?', [$rlFpwEmail]), 'password reset issues code under normal rate');
for ($i = 0; $i < RATE_SEND_IP_MAX; $i++) query('INSERT INTO rate_limit_hits (bucket_key, hit_at) VALUES (?, NOW() - INTERVAL 1 SECOND)', [rate_limit_bucket_key('send-ip:203.0.113.11')]);
$rlFpwEmail2 = 'rl-fpw2-' . time() . '@example.com';
$_POST = ['email' => $rlFpwEmail2, 'csrf_token' => 'qa-csrf'];
ob_start(); include __DIR__ . '/../forgot_password.php'; ob_end_clean();
check(!one('SELECT id FROM password_reset_codes WHERE email=?', [$rlFpwEmail2]), 'password reset silently skips send when IP over quota');
$_SERVER['REMOTE_ADDR'] = '203.0.113.12';
$_SESSION = ['csrf_token' => 'qa-csrf'];
$_POST = ['register_type' => 'personal', 'username' => 'rlreg' . time(), 'email' => 'rlreg-' . time() . '@example.com', 'password' => 'Abcd1234', 'confirm_password' => 'Abcd1234', 'captcha' => '0000', 'csrf_token' => 'qa-csrf'];
$_SERVER['REQUEST_METHOD'] = 'POST';
for ($i = 0; $i < RATE_SEND_IP_MAX; $i++) query('INSERT INTO rate_limit_hits (bucket_key, hit_at) VALUES (?, NOW() - INTERVAL 1 SECOND)', [rate_limit_bucket_key('reg-ip:203.0.113.12')]);
ob_start(); include __DIR__ . '/../register.php'; $rlRegHtml = ob_get_clean();
check(strpos($rlRegHtml, '操作过于频繁') !== false, 'register rate limited by IP before captcha check');
$rlGeoScript = tempnam(sys_get_temp_dir(), 'qa_') . '.php';
file_put_contents($rlGeoScript, '<?php $_SERVER["REQUEST_METHOD"]="GET";$_SERVER["REMOTE_ADDR"]="203.0.113.13";$_GET=["action"=>"parse_geo","lat"=>"28.1","lng"=>"112.9"];$_SESSION=["user_id"=>' . var_export($rlUserId, true) . ',"role"=>"user"];require ' . var_export(realpath(__DIR__ . '/../addresses.php'), true) . ';');
putenv('DB_NAME=' . $testDb);
for ($i = 0; $i < RATE_GEO_REGEO_MAX; $i++) query('INSERT INTO rate_limit_hits (bucket_key, hit_at) VALUES (?, NOW() - INTERVAL 1 SECOND)', [rate_limit_bucket_key('geo-regeo:203.0.113.13')]);
$rlGeoJson = shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($rlGeoScript) . ' 2>NUL');
putenv('DB_NAME');
unlink($rlGeoScript);
check(strpos((string)$rlGeoJson, '操作过于频繁') !== false, 'amap geo parse rate limited by IP');
$_SESSION = $rlBackupSession; $_POST = $rlBackupPost; $_GET = $rlBackupGet;
if ($rlBackupMethod === null) unset($_SERVER['REQUEST_METHOD']); else $_SERVER['REQUEST_METHOD'] = $rlBackupMethod;
if ($rlBackupAddr === null) unset($_SERVER['REMOTE_ADDR']); else $_SERVER['REMOTE_ADDR'] = $rlBackupAddr;
$profA = 'profa' . time() . rand(100, 999);
$profB = 'profb' . time() . rand(100, 999);
query('INSERT INTO users (username,password,email,role) VALUES (?,?,?,?)', [$profA, password_hash('rlpass123', PASSWORD_DEFAULT), $profA . '@example.com', 'user']);
query('INSERT INTO users (username,password,email,role) VALUES (?,?,?,?)', [$profB, password_hash('rlpass123', PASSWORD_DEFAULT), $profB . '@example.com', 'user']);
$profAId = (int)one('SELECT id FROM users WHERE username=?', [$profA])['id'];
$profBId = (int)one('SELECT id FROM users WHERE username=?', [$profB])['id'];
$profBackupSession = $_SESSION; $profBackupPost = $_POST; $profBackupMethod = $_SERVER['REQUEST_METHOD'] ?? null;
$_SESSION = ['user_id' => $profAId, 'csrf_token' => 'qa-csrf'];
$_POST = ['update_profile' => '1', 'username' => $profA, 'email' => $profB . '@example.com', 'phone' => '', 'old_password' => '', 'new_password' => '', 'csrf_token' => 'qa-csrf'];
$_SERVER['REQUEST_METHOD'] = 'POST';
ob_start(); include __DIR__ . '/../profile.php'; $profHtml = ob_get_clean();
$_SESSION = $profBackupSession; $_POST = $profBackupPost;
if ($profBackupMethod === null) unset($_SERVER['REQUEST_METHOD']); else $_SERVER['REQUEST_METHOD'] = $profBackupMethod;
check(strpos($profHtml, '该邮箱已被其他账号绑定') !== false, 'profile rejects duplicate email with friendly message');
query('UPDATE users SET avatar=? WHERE id=?', ['uploads/avatars/qa_avatar.png', $profAId]);
$_ucSess = $_SESSION; $_ucMethod = $_SERVER['REQUEST_METHOD'] ?? null;
$_SESSION = ['user_id' => $profAId, 'csrf_token' => 'qa-csrf'];
$_SERVER['REQUEST_METHOD'] = 'GET';
ob_start(); include __DIR__ . '/../user_center.php'; $ucHtml = ob_get_clean();
check(strpos($ucHtml, 'id="uc-avatar-trigger"') !== false && strpos($ucHtml, 'uc-lightbox') !== false, 'user center renders avatar lightbox trigger for user with avatar');
$_SESSION = ['user_id' => $profBId, 'csrf_token' => 'qa-csrf'];
ob_start(); include __DIR__ . '/../user_center.php'; $ucHtmlNoAvatar = ob_get_clean();
$_SESSION = $_ucSess;
if ($_ucMethod === null) unset($_SERVER['REQUEST_METHOD']); else $_SERVER['REQUEST_METHOD'] = $_ucMethod;
check(strpos($ucHtmlNoAvatar, 'uc-avatar-trigger') === false && strpos($ucHtmlNoAvatar, 'uc-lightbox') === false, 'user without avatar has no lightbox trigger');
$_profSess = $_SESSION; $_profMethod = $_SERVER['REQUEST_METHOD'] ?? null;
$_SESSION = ['user_id' => $profAId, 'csrf_token' => 'qa-csrf']; $_GET = []; $_SERVER['REQUEST_METHOD'] = 'GET';
ob_start(); include __DIR__ . '/../profile.php'; $profViewHtml = ob_get_clean();
$_SESSION = $_profSess;
if ($_profMethod === null) unset($_SERVER['REQUEST_METHOD']); else $_SERVER['REQUEST_METHOD'] = $_profMethod;
check(strpos($profViewHtml, 'avatar-preview-box') !== false && strpos($profViewHtml, 'uc-lightbox') !== false, 'profile avatar preview wired with lightbox');
check(function_exists('site_logo_svg') && function_exists('site_logo_html') && strpos(file_get_contents(__DIR__.'/../lib/render.php'),'<header>\'.site_logo_html()') !== false && strpos(file_get_contents(__DIR__.'/../views/index.php'),'echo site_logo_html()') !== false && strpos(file_get_contents(__DIR__.'/../lib/uc.php'),'site_logo_svg(22)') !== false && strpos(file_get_contents(__DIR__.'/../help.php'),'url(#logoBlue)') !== false, 'site brand logo unified across index, page_start, uc sidebar and help page');
// ===== 首页京东式改版专项（A+B）：秒杀楼层 / 左分类栏 / dock / 电梯 / 懒加载 =====
check((bool)one("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='seckill_items'",[]),'seckill items table exists');
$skAdmin = 'skadmin' . time() . rand(100, 999);
query("INSERT INTO users (username,password,email,role) VALUES (?,?,?,'admin')", [$skAdmin, password_hash('rlpass123', PASSWORD_DEFAULT), $skAdmin . '@example.com']);
$skAdminId = (int)one('SELECT id FROM users WHERE username=?', [$skAdmin])['id'];
$migrateSku = (int)one('SELECT id FROM products ORDER BY id ASC LIMIT 1', [])['id'];
$skId = admin_save_seckill(0, $migrateSku, 990, 100, 37, date('Y-m-d H:i:s', time() - 3600), date('Y-m-d H:i:s', time() + 3600), 1);
check($skId > 0 && count(seckill_active_items()) >= 1, 'seckill active item renders in active window');
try { admin_save_seckill(0, $migrateSku, 0, 100, 0, date('Y-m-d H:i:s'), date('Y-m-d H:i:s', time() + 3600), 1); check(false, 'reject zero price'); } catch (DomainException $e) { check(true, 'seckill save rejects non-positive price'); }
try { admin_save_seckill(0, $migrateSku, 990, 100, 0, date('Y-m-d H:i:s', time() + 7200), date('Y-m-d H:i:s', time() + 3600), 1); check(false, 'reject bad window'); } catch (DomainException $e) { check(true, 'seckill save rejects end-before-start window'); }
try { admin_save_seckill(0, 99999999, 990, 100, 0, date('Y-m-d H:i:s'), date('Y-m-d H:i:s', time() + 3600), 1); check(false, 'reject missing product'); } catch (DomainException $e) { check(true, 'seckill save rejects nonexistent product'); }
admin_toggle_seckill($skId);
check(!in_array($skId, array_column(seckill_active_items(), 'id'), true), 'seckill toggle takes item out of active floor');
$skIdx = (int)one('SELECT id FROM products WHERE id<>? ORDER BY id ASC LIMIT 1', [$migrateSku])['id'];
admin_save_seckill($skId, $skIdx, 1990, 50, 5, date('Y-m-d H:i:s', time() - 60), date('Y-m-d H:i:s', time() + 3600), 0);
check((int)one('SELECT seckill_price_cents FROM seckill_items WHERE id=?', [$skId])['seckill_price_cents'] === 1990, 'seckill edit persists updated config');
admin_toggle_seckill($skId); // 编辑不改状态位，恢复上架供首页楼层渲染断言
$skHomeSess = $_SESSION; $skIdxMethod = $_SERVER['REQUEST_METHOD'] ?? null; $skIdxGet = $_GET;
$_SESSION = ['user_id' => $skAdminId, 'role' => 'user']; $_GET = []; $_SERVER['REQUEST_METHOD'] = 'GET';
ob_start(); include __DIR__ . '/../mall.php'; $skHomeHtml = ob_get_clean();
$_GET = $skIdxGet; $_SESSION = $skHomeSess;
if ($skIdxMethod === null) unset($_SERVER['REQUEST_METHOD']); else $_SERVER['REQUEST_METHOD'] = $skIdxMethod;
check(strpos($skHomeHtml, 'sk-floor') !== false && strpos($skHomeHtml, 'sk-countdown') !== false && strpos($skHomeHtml, '已抢') !== false, 'home renders seckill floor with countdown and progress');
check(strpos($skHomeHtml, 'home-cat-nav') !== false && strpos($skHomeHtml, 'cn-panel') !== false, 'home renders jd-style left category nav');
check(strpos($skHomeHtml, 'floor-elevator') !== false && strpos($skHomeHtml, 'data-floor') !== false, 'home renders floor elevator anchors');
check(strpos(file_get_contents(__DIR__.'/../views/index.php'),'loading="lazy"') !== false, 'home product images use lazy loading');
check(substr(trim($skHomeHtml), -7) === '</html>', 'home page output closes with </html>');
$_SERVER['REMOTE_ADDR'] = '203.0.113.20';
check(strpos(file_get_contents(__DIR__.'/../lib/render.php'),'site-dock') !== false && strpos(file_get_contents(__DIR__.'/../lib/render.php'),'dock-badge') !== false, 'page_end renders floating dock with cart badge');
// ===== D-lite：详情页"看了又看" + 后台导航菜单补全 =====
$vaCat = (int)one('SELECT category_id FROM products WHERE id=?', [$migrateSku])['category_id'];
$vaList = view_also_items($migrateSku, $vaCat, 0);
check(!in_array($migrateSku, array_column($vaList, 'id'), true) && count($vaList) > 0, 'view-also list excludes current product and fills from category');
query('INSERT INTO user_browsing (user_id, product_id, viewed_at) VALUES (?,?,NOW())', [$profAId, $migrateSku]);
$vaBrowsed = (int)one('SELECT id FROM products WHERE id<>? ORDER BY id DESC LIMIT 1', [$migrateSku])['id'];
query('INSERT INTO user_browsing (user_id, product_id, viewed_at) VALUES (?,?,NOW() - INTERVAL 1 MINUTE)', [$profAId, $vaBrowsed]);
$vaUserList = view_also_items($migrateSku, $vaCat, $profAId);
check((int)$vaUserList[0]['id'] === $vaBrowsed, 'view-also prioritizes user browsing history');
check(strpos(file_get_contents(__DIR__.'/../admin/inc/header.php'),"['seckill.php', '秒杀楼层', 'coupon.manage']") !== false && strpos(file_get_contents(__DIR__.'/../admin/inc/header.php'),"['stats.php', '数据看板', 'dashboard.view']") !== false, 'admin menu covers stats, search logs, recommendations, coupons and seckill pages');
// ===== 买家侧店铺主页 =====
$shOwner = 'showner' . time() . rand(100, 999);
query("INSERT INTO users (username,password,email,role) VALUES (?,?,?,'merchant')", [$shOwner, password_hash('rlpass123', PASSWORD_DEFAULT), $shOwner . '@example.com']);
$shOwnerUid = (int)one('SELECT id FROM users WHERE username=?', [$shOwner])['id'];
query('INSERT INTO shops (user_id, shop_name, contact_phone, business_scope, shop_desc, status, ship_from) VALUES (?,?,?,?,?,?,?)', [$shOwnerUid, '测试甄选铺' . rand(100, 999), '13800000000', '食品生鲜', '只卖好货的演示店铺', 1, '浙江省杭州市']);
$shId = (int)one('SELECT id FROM shops WHERE user_id=?', [$shOwnerUid])['id'];
query("INSERT INTO products (shop_id, title, price, stock, category_id, status, audit_status) VALUES (?, '店铺测试好物苹果', '9.90', 50, ?, 1, 'approved')", [$shId, $vaCat]);
$shOtherOwner = 'shother' . time() . rand(100, 999);
query("INSERT INTO users (username,password,email,role) VALUES (?,?,?,'merchant')", [$shOtherOwner, password_hash('rlpass123', PASSWORD_DEFAULT), $shOtherOwner . '@example.com']);
$shOtherUid = (int)one('SELECT id FROM users WHERE username=?', [$shOtherOwner])['id'];
query('INSERT INTO shops (user_id, shop_name, contact_phone, status) VALUES (?,?,?,0)', [$shOtherUid, '已关闭店铺' . rand(100, 999), '13800000001']);
$shOtherId = (int)one('SELECT id FROM shops WHERE user_id=?', [$shOtherUid])['id'];
$_shSess = $_SESSION; $_shMethod = $_SERVER['REQUEST_METHOD'] ?? null; $_shGet = $_GET;
$_SESSION = ['user_id' => $profAId, 'role' => 'user']; $_GET = ['id' => $shId]; $_SERVER['REQUEST_METHOD'] = 'GET';
ob_start(); include __DIR__ . '/../shop.php'; $shHtml = ob_get_clean();
check(strpos($shHtml, '测试甄选铺') !== false && strpos($shHtml, '店铺测试好物苹果') !== false && strpos($shHtml, '浙江省杭州市') !== false, 'shop page renders shop info and its on-sale products');
query("INSERT INTO products (shop_id, title, price, stock, category_id, status, audit_status) VALUES (?, '别家商品不应出现', '5.00', 10, ?, 1, 'approved')", [$shOtherId, $vaCat]);
$_GET = ['id' => $shId];
ob_start(); include __DIR__ . '/../shop.php'; $shHtml2 = ob_get_clean();
check(strpos($shHtml2, '别家商品不应出现') === false, 'shop page does not leak other shops products');
$_GET = ['id' => $shOtherId];
ob_start(); include __DIR__ . '/../shop.php'; $shHtml3 = ob_get_clean();
check(strpos($shHtml3, '店铺不存在或已关闭') !== false, 'closed shop page shows friendly missing notice');
$_GET = ['id' => 0];
ob_start(); include __DIR__ . '/../shop.php'; $shHtml4 = ob_get_clean();
check(strpos($shHtml4, '店铺不存在或已关闭') !== false, 'shop page without id shows friendly missing notice');
$_GET = $_shGet; $_SESSION = $_shSess;
if ($_shMethod === null) unset($_SERVER['REQUEST_METHOD']); else $_SERVER['REQUEST_METHOD'] = $_shMethod;
check(strpos(file_get_contents(__DIR__.'/../views/detail.php'), 'shop.php?id=') !== false, 'detail shop badge links to shop page');
check(strpos(file_get_contents(__DIR__.'/../views/index.php'), 'shop.php?id=<?php echo (int)$row[\'shop_id\']; ?>') !== false
        && preg_match('#shop\.php\?id=\d+#', render_home([])) === 1,
        'search result shop line links to shop page');
check(strpos(file_get_contents(__DIR__.'/../css/shop.css'),'thumb-shimmer') !== false && strpos(file_get_contents(__DIR__.'/../css/shop.css'),'prefers-reduced-motion') !== false, 'product image skeleton shimmer respects reduced motion');
// ===== E-v2：客服私聊会话 + 资质背书 =====
check((bool)one("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='shop_chats'",[]),'shop chats table exists');
check((bool)one("SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='shops' AND COLUMN_NAME='certifications'",[]),'shops certifications column exists');
$pcBuyer = $profAId;
$pcMerchant = 'pcmerch' . time() . rand(100, 999);
query("INSERT INTO users (username,password,email,role) VALUES (?,?,?,'merchant')", [$pcMerchant, password_hash('rlpass123', PASSWORD_DEFAULT), $pcMerchant . '@example.com']);
$pcMerchUid = (int)one('SELECT id FROM users WHERE username=?', [$pcMerchant])['id'];
query('UPDATE shops SET user_id=? WHERE id=?', [$pcMerchUid, $shId]); // 店铺过户给新商户，客服会话归属校验用
$pcProduct = (int)one("SELECT id FROM products WHERE shop_id=? ORDER BY id ASC LIMIT 1", [$shId])['id']; // 店铺自有商品（会话上下文/详情渲染用）
query('UPDATE shops SET certifications=? WHERE id=?', ['ISO9001、质检报告第2026-888号', $shId]); // 预置资质供详情页徽章断言（子进程保存稍后会覆盖）
try { shop_chat_send($shId, $pcBuyer, 'buyer', '在', null); check(false, 'reject short'); } catch (DomainException $e) { check(true, 'chat send rejects too-short content'); }
shop_chat_send($shId, $pcBuyer, 'buyer', '这个商品支持七天无理由退货吗？', $pcProduct);
$scThread = rows('SELECT id, sender_role, content FROM shop_chats WHERE shop_id=? AND user_id=? ORDER BY id', [$shId, $pcBuyer]);
check(count($scThread) === 1 && $scThread[0]['sender_role'] === 'buyer', 'chat send persists buyer message with product context');
check(shop_chat_unread_merchant($shId) === 1, 'merchant sees unread after buyer message');
shop_chat_send($shId, $pcBuyer, 'merchant', '本店统一支持，收货后七天内可退。', null); // 线程归属买家 id + 商户角色
check(shop_chat_thread_unread($shId, $pcBuyer) === 1, 'merchant reply bumps buyer thread unread');
check(shop_chat_unread_user($pcBuyer) >= 1, 'buyer unread total counts merchant replies');
shop_chat_mark_read($shId, $pcBuyer, 'merchant'); // 第二参恒为线程买家 id
check(shop_chat_unread_merchant($shId) === 0, 'merchant open marks buyer messages read');
shop_chat_mark_read($shId, $pcBuyer, 'buyer');
check(shop_chat_thread_unread($shId, $pcBuyer) === 0, 'mark read clears buyer thread unread');
try { shop_chat_send($shId, $pcBuyer, 'buyer', str_repeat('超', 501)); check(false, 'reject long'); } catch (DomainException $e) { check(true, 'chat send rejects over-length content'); }
$_pcSess = $_SESSION; $_pcMethod = $_SERVER['REQUEST_METHOD'] ?? null; $_pcGet = $_GET;
$_SESSION = ['user_id' => $pcBuyer, 'role' => 'user']; $_GET = ['id' => $pcProduct]; $_SERVER['REQUEST_METHOD'] = 'GET';
ob_start(); include __DIR__ . '/../detail.php'; $pcHtml = ob_get_clean();
$_GET = $_pcGet; $_SESSION = $_pcSess;
if ($_pcMethod === null) unset($_SERVER['REQUEST_METHOD']); else $_SERVER['REQUEST_METHOD'] = $_pcMethod;
check(strpos($pcHtml, '✅ ISO9001') !== false && strpos($pcHtml, '联系客服') === false, 'detail shows certification badges with contact card removed');
check(strpos($pcHtml, '商品咨询') === false, 'public Q&A section removed from detail page');
$plScript = tempnam(sys_get_temp_dir(), 'qa_') . '.php';
file_put_contents($plScript, '<?php $_SERVER["REQUEST_METHOD"]="POST";$_SERVER["REMOTE_ADDR"]="203.0.113.21";$_POST=["action"=>"save_ship_from","ship_from"=>"广东省深圳市","certifications"=>"ISO9001、质检报告第2026-888号","business_scope"=>"软件与虚拟服务","csrf_token"=>"qa-csrf"];$_SESSION=["user_id"=>' . var_export($pcMerchUid, true) . ',"role"=>"merchant","csrf_token"=>"qa-csrf"];require ' . var_export(realpath(__DIR__ . '/../product_list.php'), true) . ';');
putenv('DB_NAME=' . $testDb);
shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($plScript) . ' 2>NUL');
putenv('DB_NAME');
unlink($plScript);
$shAfter = one('SELECT ship_from, certifications, business_scope FROM shops WHERE id=?', [$shId]);
check($shAfter['ship_from'] === '广东省深圳市' && strpos($shAfter['certifications'], 'ISO9001') !== false, 'shop info save persists ship_from and certifications');
check($shAfter['business_scope'] === '软件与虚拟服务', 'shop info save persists business_scope');
// 资料必填闸门：缺经营范围时整单不写库（redirect 回页面，发货地保持原值）
$plBadScript = tempnam(sys_get_temp_dir(), 'qa_') . '.php';
file_put_contents($plBadScript, '<?php $_SERVER["REQUEST_METHOD"]="POST";$_SERVER["REMOTE_ADDR"]="203.0.113.22";$_POST=["action"=>"save_ship_from","ship_from"=>"海南省海口市","certifications"=>"","business_scope"=>"","csrf_token"=>"qa-csrf"];$_SESSION=["user_id"=>' . var_export($pcMerchUid, true) . ',"role"=>"merchant","csrf_token"=>"qa-csrf"];require ' . var_export(realpath(__DIR__ . '/../product_list.php'), true) . ';');
putenv('DB_NAME=' . $testDb);
shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($plBadScript) . ' 2>NUL');
putenv('DB_NAME');
unlink($plBadScript);
$shBad = one('SELECT ship_from, business_scope FROM shops WHERE id=?', [$shId]);
check($shBad['ship_from'] === '广东省深圳市' && $shBad['business_scope'] === '软件与虚拟服务', 'empty business_scope blocks shop profile save');
$csScript = tempnam(sys_get_temp_dir(), 'qa_') . '.php';
file_put_contents($csScript, '<?php $_SERVER["REQUEST_METHOD"]="POST";$_POST=["shop_id"=>' . var_export($shId, true) . ',"user_id"=>' . var_export($pcBuyer, true) . ',"content"=>"AJAX 端点发送测试消息","csrf_token"=>"qa-csrf"];$_SESSION=["user_id"=>' . var_export($pcBuyer, true) . ',"role"=>"user","csrf_token"=>"qa-csrf"];require ' . var_export(realpath(__DIR__ . '/../chat_send.php'), true) . ';');
putenv('DB_NAME=' . $testDb);
$csOut = shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($csScript) . ' 2>NUL');
putenv('DB_NAME');
unlink($csScript);
$csDecoded = json_decode((string)$csOut, true);
check(is_array($csDecoded) && $csDecoded['success'] === true && (int)$csDecoded['message']['id'] > 0, 'chat ajax send endpoint persists and returns message json');
check(strpos(file_get_contents(__DIR__ . '/../chat.php'), 'im-wrap') !== false && strpos(file_get_contents(__DIR__ . '/../chat.php'), 'chat_send.php') !== false, 'chat page uses IM layout with ajax send');
// ===== 查漏补缺：商品相册 + 详情页改版 =====
check((bool)one("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='product_images'",[]),'product images table exists');
query("INSERT INTO products (shop_id, title, price, stock, category_id, status, audit_status) VALUES (?, '相册测试商品', '12.00', 20, ?, 1, 'approved')", [$shId, $vaCat]);
$galPid = (int)one("SELECT id FROM products WHERE title='相册测试商品' LIMIT 1", [])['id'];
$galMakePng = function () {
    $p = tempnam(sys_get_temp_dir(), 'qa_') . '.png';
    $im = imagecreatetruecolor(40, 40); imagefill($im, 0, 0, imagecolorallocate($im, 100, 150, 220)); imagepng($im, $p); imagedestroy($im);
    return $p;
};
$galTmp1 = $galMakePng(); $galTmp2 = $galMakePng();
$galId1 = product_images_add($galPid, ['name' => 'a.png', 'type' => 'image/png', 'tmp_name' => $galTmp1, 'error' => 0, 'size' => filesize($galTmp1)]);
$galId2 = product_images_add($galPid, ['name' => 'b.png', 'type' => 'image/png', 'tmp_name' => $galTmp2, 'error' => 0, 'size' => filesize($galTmp2)]);
check(product_images_list($galPid) !== [] && count(product_images_list($galPid)) === 2, 'gallery add persists two images');
product_images_delete($galPid, $galId1);
check(count(product_images_list($galPid)) === 1, 'gallery delete removes image');
$galDetailSess = $_SESSION; $galDetailMethod = $_SERVER['REQUEST_METHOD'] ?? null; $galDetailGet = $_GET;
$_SESSION = ['user_id' => $pcBuyer, 'role' => 'user']; $_GET = ['id' => $galPid]; $_SERVER['REQUEST_METHOD'] = 'GET';
ob_start(); include __DIR__ . '/../detail.php'; $galHtml = ob_get_clean();
$_GET = $galDetailGet; $_SESSION = $galDetailSess;
if ($galDetailMethod === null) unset($_SERVER['REQUEST_METHOD']); else $_SERVER['REQUEST_METHOD'] = $galDetailMethod;
check(strpos($galHtml, 'pd-thumb') !== false && strpos($galHtml, 'pd-gallery') !== false, 'detail renders image gallery with thumbnail switcher');
check(strpos($galHtml, '七天无理由退货') !== false && strpos($galHtml, '正品保障') !== false, 'detail renders service guarantee badges');
$galIntroPos = strpos($galHtml, '商品介绍');
$galReviewPos = strpos($galHtml, '购买者评价');
check($galReviewPos !== false && $galIntroPos !== false && $galReviewPos < $galIntroPos, 'detail orders reviews before product details (JD style)');
check(strpos($galHtml, '联系客服') === false, 'contact service card removed from detail page');
check(strpos(file_get_contents(__DIR__ . '/../product_edit.php'), 'gallery_action') !== false, 'product edit exposes gallery management');
// ===== 滚动交互舒适化 =====
$ri = file_get_contents(__DIR__.'/../views/index.php');
check(strpos($ri, "classList.add('floor-reveal')") !== false && strpos($ri, 'IntersectionObserver') !== false && strpos($ri, 'hm_motion') !== false && strpos($ri, '--reveal-delay') !== false, 'home floors use staggered scroll reveal gated by site motion toggle');
check(strpos($ri, 'sk-track') !== false && strpos($ri, 'sk-prev') !== false && strpos(file_get_contents(__DIR__.'/../css/shop.css'), 'scroll-snap-type:x mandatory') !== false, 'seckill floor is horizontal snap carousel with arrows');
$rc = file_get_contents(__DIR__.'/../checkout.php');
check(strpos($rc, 'class="pay-bar"') !== false && substr_count($rc, 'name="submit_order"') === 2 && strpos(file_get_contents(__DIR__.'/../css/shop.css'), 'media (max-width:768px)') !== false, 'checkout has mobile-only sticky pay bar reusing submit_order');
check(strpos(file_get_contents(__DIR__.'/../lib/render.php'), 'motion-toggle') !== false && strpos(file_get_contents(__DIR__.'/../views/index.php'), 'motion-toggle') === false, 'shared dock keeps motion toggle while homepage omits it');
check(send_mail('qa-disable@example.com', 'qa', 'qa') === true, 'mail send disabled under SHOP_MAIL_DISABLE in test env');
// ===== AI 智能导购（lib/ai_pick.php：门禁/限流/降级/id 白名单/候选可见口径/搜索日志） =====
require_once __DIR__.'/../lib/ai_pick.php';
check(defined('ARK_MODEL_GUIDE'), 'ark guide model fallback constant defined');
// 页面渲染助手：函数作用域 include 需要全局 $conn 可见（同 member.php 先例）
function render_ai_pick_page(array $session, array $post, $method) {
    global $conn;
    $backupPost=$_POST; $backupSession=$_SESSION; $backupMethod=$_SERVER['REQUEST_METHOD'] ?? null;
    $_SESSION=$session; $_POST=$post; $_SERVER['REQUEST_METHOD']=$method;
    ob_start();
    include __DIR__.'/../ai_pick.php';
    $html=ob_get_clean();
    $_POST=$backupPost; $_SESSION=$backupSession;
    if ($backupMethod===null) unset($_SERVER['REQUEST_METHOD']); else $_SERVER['REQUEST_METHOD']=$backupMethod;
    return $html;
}
// 1) 未登录门禁：CLI 渲染"请先登录"提示并带 next 回跳链接
$guestPickHtml = render_ai_pick_page([], [], 'GET');
check(strpos($guestPickHtml, '请先登录后使用 AI 帮我挑') !== false && strpos($guestPickHtml, 'user_login.php?next=ai_pick.php') !== false, 'ai pick page rejects guests with login prompt and next return url');
// 2) 登录后 GET 空表单正常展示
$sessAi = ['user_id' => $buyer, 'role' => 'user', 'csrf_token' => 'qa-csrf'];
$formHtml = render_ai_pick_page($sessAi, [], 'GET');
check(strpos($formHtml, 'name="q"') !== false && strpos($formHtml, 'name="csrf_token"') !== false, 'ai pick page renders question form for logged-in user');
// 3) 限流：桶内预置满额计数 → 第 11 次拒绝，且不写搜索日志
$aiBucket = 'ai-pick:'.$buyer;
$aiQ1 = '限流测试关键词abc';
for ($i = 0; $i < 10; $i++) query('INSERT INTO rate_limit_hits (bucket_key, hit_at) VALUES (?, NOW() - INTERVAL 1 SECOND)', [rate_limit_bucket_key($aiBucket)]);
putenv('AI_PICK_EXTRACT_OVERRIDE={"keywords":["平台"],"category":"","price_min":null,"price_max":null}');
putenv('AI_PICK_GENERATE_OVERRIDE={"product_ids":['.$p1.'],"reason":"限流测试"}');
$rlHtml = render_ai_pick_page($sessAi, ['csrf_token' => 'qa-csrf', 'q' => $aiQ1], 'POST');
check(strpos($rlHtml, '操作过于频繁') !== false, 'ai pick rate limit rejects 11th request within window');
check((int)one('SELECT COUNT(*) c FROM search_logs WHERE keyword=?', [$aiQ1])['c'] === 0, 'rate-limited ai pick writes no search log');
query('DELETE FROM rate_limit_hits WHERE bucket_key=?', [rate_limit_bucket_key($aiBucket)]);
// 4) 降级：AI_PICK_FAIL=1 模拟 curl 失败 → 页面显示"AI 导购暂不可用"，不写搜索日志
$aiQ2 = '送妈妈的按摩仪';
putenv('AI_PICK_FAIL=1');
putenv('AI_PICK_EXTRACT_OVERRIDE');
putenv('AI_PICK_GENERATE_OVERRIDE');
$degradeHtml = render_ai_pick_page($sessAi, ['csrf_token' => 'qa-csrf', 'q' => $aiQ2], 'POST');
check(strpos($degradeHtml, 'AI 导购暂不可用') !== false, 'model call failure degrades to unavailable notice');
check((int)one('SELECT COUNT(*) c FROM search_logs WHERE keyword=?', [$aiQ2])['c'] === 0, 'degraded ai pick writes no search log');
putenv('AI_PICK_FAIL');
// 5) 抽取段解析失败降级（函数级）
putenv('AI_PICK_EXTRACT_OVERRIDE=抱歉，我无法解析该需求');
check(ai_pick_answer($aiQ2) === null, 'unparseable extract response degrades to null');
// 6) 抽取解析归一化：脏 JSON → 关键词清洗/去重/价格带 clamp（与 index.php 价格筛选同口径）
putenv('AI_PICK_EXTRACT_OVERRIDE=前置说明 {"keywords":["按摩仪!","按摩仪","  ","按摩仪器"],"category":"按摩器材","price_min":"500","price_max":5000000}');
$aiEx = ai_pick_extract('x');
check($aiEx !== null && $aiEx['keywords'] === ['按摩仪', '按摩仪器'] && $aiEx['category'] === '按摩器材' && $aiEx['price_min'] === 500.0 && $aiEx['price_max'] === null, 'dirty extract json normalized: keyword sanitize dedup and price clamp');
putenv('AI_PICK_EXTRACT_OVERRIDE');
// 7) 候选可见口径：下架/未审商品永不进候选（status/approved 过滤生效）
query("INSERT INTO products(title,price,stock,category_id,status,audit_status) VALUES('导购隐身下架商品','25.00',3,?,0,'approved')", [$category]); $aiHidOff = (int)$conn->insert_id;
query("INSERT INTO products(title,price,stock,category_id,status,audit_status) VALUES('导购隐身待审商品','35.00',3,?,1,'pending')", [$category]); $aiHidPending = (int)$conn->insert_id;
$aiCands = ai_pick_candidates(['keywords' => ['导购隐身'], 'category' => '', 'price_min' => null, 'price_max' => null]);
$aiCandIds = array_map('intval', array_column($aiCands, 'id'));
check(!in_array($aiHidOff, $aiCandIds, true) && !in_array($aiHidPending, $aiCandIds, true), 'candidates visibility filter excludes off-shelf and pending-audit products');
// 7b) 分类失配放宽兜底（L3）：LLM 猜的分类不在 categories 表时，去分类条件按关键词召回库内真实商品
$candsSoft = ai_pick_candidates(['keywords' => ['平台'], 'category' => '绝无此分类名', 'price_min' => null, 'price_max' => null]);
check(in_array($p1, array_map('intval', array_column($candsSoft, 'id')), true), 'category miss falls back to keyword-only recall');
// 8) id 白名单硬校验：LLM 返回越界 id 被丢弃，幸存 id 重查库渲染
putenv('AI_PICK_EXTRACT_OVERRIDE={"keywords":["平台"],"category":"","price_min":null,"price_max":null}');
putenv('AI_PICK_GENERATE_OVERRIDE={"product_ids":['.$p1.',999999],"reason":"测试推荐理由"}');
$aiAns = ai_pick_answer('推荐点好物');
check(is_array($aiAns) && in_array($p1, array_map('intval', array_column($aiAns['products'], 'id')), true) && !in_array(999999, array_map('intval', array_column($aiAns['products'], 'id')), true) && $aiAns['reason'] === '测试推荐理由', 'forged llm id dropped and surviving id re-queried from db');
check((int)one('SELECT results FROM search_logs WHERE keyword=? ORDER BY id DESC LIMIT 1', ['推荐点好物'])['results'] === count($aiAns['products']), 'search log records actual returned product count');
// 9) 全越界 → 空态文案 + 日志 results=0
putenv('AI_PICK_GENERATE_OVERRIDE={"product_ids":[999999,888888],"reason":"越界"}');
$aiAns2 = ai_pick_answer('再来一个');
check(is_array($aiAns2) && $aiAns2['products'] === [] && $aiAns2['reason'] === '没有找到匹配的商品', 'all forged ids dropped to empty state');
check((int)one('SELECT results FROM search_logs WHERE keyword=? ORDER BY id DESC LIMIT 1', ['再来一个'])['results'] === 0, 'empty result ai pick logs results zero');
// 10) 页面级 happy path：POST 全链路（抽取→候选→生成→校验）渲染理由与商品卡（重新设回含 p1 的生成响应）
putenv('AI_PICK_GENERATE_OVERRIDE={"product_ids":['.$p1.',999999],"reason":"测试推荐理由"}');
$okPickHtml = render_ai_pick_page($sessAi, ['csrf_token' => 'qa-csrf', 'q' => '给我推荐点好物'], 'POST');
check(strpos($okPickHtml, '平台测试商品') !== false && strpos($okPickHtml, '测试推荐理由') !== false && strpos($okPickHtml, '为你挑选') !== false, 'ai pick page renders reason and product cards end to end');
// 11) 候选为空时第三段不调模型：即使 AI_PICK_FAIL=1 也返回空态而非降级
putenv('AI_PICK_FAIL=1');
putenv('AI_PICK_EXTRACT_OVERRIDE={"keywords":["绝无匹配词xyzq"],"category":"","price_min":null,"price_max":null}');
putenv('AI_PICK_GENERATE_OVERRIDE');
$aiAns3 = ai_pick_answer('根本不存在的商品词');
check(is_array($aiAns3) && $aiAns3['products'] === [] && $aiAns3['reason'] === '没有找到匹配的商品', 'empty candidates skip model call and return empty state even on fail override');
putenv('AI_PICK_FAIL');
putenv('AI_PICK_EXTRACT_OVERRIDE');
putenv('AI_PICK_GENERATE_OVERRIDE');
// 12) 首页入口：搜索行内只剩「拍照搜同款」，分类下拉改为搜索后出现在 sf-extra；「AI 帮我挑」入口被全站豆包圆球取代
$aiIdx = file_get_contents(__DIR__.'/../views/index.php');
$orbRender = file_get_contents(__DIR__.'/../lib/render.php');
check(strpos($aiIdx, 'sf-cam') !== false && strpos($aiIdx, 'search_image.php') !== false, 'homepage search bar carries photo search entry');
check(strpos($aiIdx, 'sf-extra') !== false && strpos($aiIdx, '$sfHasQuery') !== false, 'category filter only renders after a query');
check(strpos($aiIdx, 'AI 帮我挑') === false && strpos($aiIdx, '全部分类</option>') === false, 'hero dropdowns and old ai pick entry removed');
check(strpos($orbRender, 'doubao-wrap') !== false && strpos($orbRender, 'doubao-orb.js') !== false, 'site-wide doubao orb injected by page_end');
// 豆包客服端点：未配置过则按配置缺失降级；注入固定回复走正常渲染路径
putenv('LLM_CHAT_OVERRIDE=测试回复：建议看销量前 3 的款。');
require_once __DIR__.'/../lib/llm.php';
$chatReply = llm_chat([['role' => 'user', 'content' => '怎么挑蓝牙耳机']]);
check($chatReply === '测试回复：建议看销量前 3 的款。', 'doubao chat reply passes through llm client');
putenv('LLM_CHAT_FAIL=1');
check(llm_chat([['role' => 'user', 'content' => 'x']]) === null, 'doubao chat degrades to null when provider unreachable');
putenv('LLM_CHAT_FAIL');
putenv('LLM_CHAT_OVERRIDE');
// ===== 数据库备份真实恢复：生成列不显式写入，恢复后由 MySQL 重算 =====
$backupPath=sys_get_temp_dir().'/hm_backup_'.bin2hex(random_bytes(6)).'.sql';
putenv('DB_NAME='.$testDb);
$backupOut=shell_exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg(realpath(__DIR__.'/../scripts/backup_database.php')).' '.escapeshellarg($backupPath));
putenv('DB_NAME');
check(is_string($backupOut) && strpos($backupOut,'Database backup saved.')!==false && is_file($backupPath) && filesize($backupPath)>0,'database backup script writes a nonempty restorable snapshot');
$expectedTables=(int)one("SELECT COUNT(*) AS n FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()")['n'];
$expectedAddresses=(int)one('SELECT COUNT(*) AS n FROM user_addresses')['n'];
$restoreDb=$testDb.'_restore';
query("CREATE DATABASE `$restoreDb` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$conn->select_db($restoreDb);
$backupSql=file_get_contents($backupPath);
if(!$conn->multi_query($backupSql)) throw new RuntimeException('Restored backup failed to start: '.$conn->error);
do {
    if($result=$conn->store_result()) $result->free();
    if(!$conn->more_results()) break;
    if(!$conn->next_result()) throw new RuntimeException('Restored backup statement failed: '.$conn->error);
} while(true);
$restoredTables=(int)one("SELECT COUNT(*) AS n FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()")['n'];
$restoredAddresses=(int)one('SELECT COUNT(*) AS n FROM user_addresses')['n'];
$restoredSuper=one("SELECT is_super,super_flag FROM admin_users WHERE username='qa_super'");
check($restoredTables===$expectedTables && $restoredAddresses===$expectedAddresses,'restored backup preserves table and address counts');
check($restoredSuper && (int)$restoredSuper['is_super']===1 && (int)$restoredSuper['super_flag']===1,'restored backup recomputes generated super_flag correctly');
$conn->select_db($testDb);
unlink($backupPath);
// ===== TASK-20261111-02：注册用户名长度校验 + 审核意见XSS修复 =====
$regBackupSession = $_SESSION; $regBackupPost = $_POST; $regBackupMethod = $_SERVER['REQUEST_METHOD'] ?? null; $regBackupAddr = $_SERVER['REMOTE_ADDR'] ?? null;
$_SERVER['REMOTE_ADDR'] = '192.0.2.100'; // 避免触发限流
$_SESSION = ['csrf_token' => 'qa-csrf', 'captcha_code' => '0000'];
$_POST = ['register_type' => 'personal', 'username' => str_repeat('测', 51), 'email' => 'reg51test@example.com', 'password' => 'Abcd1234', 'confirm_password' => 'Abcd1234', 'captcha' => '0000', 'csrf_token' => 'qa-csrf'];
$_SERVER['REQUEST_METHOD'] = 'POST';
ob_start(); include __DIR__ . '/../register.php'; $reg51Html = ob_get_clean();
check(strpos($reg51Html, '不能超过 50 个字符') !== false && strpos($reg51Html, 'Fatal error') === false && strpos($reg51Html, 'Uncaught') === false, 'register rejects username over 50 chars with user-friendly message');
$_SESSION = ['csrf_token' => 'qa-csrf', 'captcha_code' => '0000'];
$_POST = ['register_type' => 'personal', 'username' => str_repeat('测', 50), 'email' => 'reg50test@example.com', 'password' => 'Abcd1234', 'confirm_password' => 'Abcd1234', 'captcha' => '0000', 'csrf_token' => 'qa-csrf'];
$_SERVER['REQUEST_METHOD'] = 'POST';
ob_start(); include __DIR__ . '/../register.php'; $reg50Html = ob_get_clean();
check(strpos($reg50Html, '不能超过 50 个字符') === false, 'register allows username exactly 50 chars');
$_SESSION = $regBackupSession; $_POST = $regBackupPost;
if ($regBackupMethod === null) unset($_SERVER['REQUEST_METHOD']); else $_SERVER['REQUEST_METHOD'] = $regBackupMethod;
if ($regBackupAddr === null) unset($_SERVER['REMOTE_ADDR']); else $_SERVER['REMOTE_ADDR'] = $regBackupAddr;
$auditPhpCode = file_get_contents(__DIR__ . '/../admin/product_audit.php');
check(strpos($auditPhpCode, 'function escHtml(s)') !== false, 'product_audit.php defines escHtml function');
check(preg_match('/escHtml.*[&<>"\']/s', $auditPhpCode) !== 0, 'escHtml covers & < > " \' characters');
check(strpos($auditPhpCode, '+ r.comment +') === false, 'product_audit.php no longer directly concatenates r.comment without escaping');
// ===== 2026-12-17 P0-1：商户业务通知按店铺归属投递 =====
query("INSERT INTO shops(user_id, shop_name, contact_phone, business_scope, ship_from, certifications, status) VALUES(?, '通知口径测试店', '13800000000', '测试类目', '广东省深圳市', '', 1)", [$pcMerchUid]);
$tShopId = (int)$conn->insert_id;
$shopOwnerId = (int)$pcMerchUid;
$notifyCount = function ($uid) { return (int)one('SELECT COUNT(*) c FROM user_notifications WHERE user_id=?', [$uid])['c']; };
$beforeCount = $notifyCount($shopOwnerId);
check(notify_shop_owner($tShopId, 'order', '新订单待发货', '测试通知主体', 'admin_orders.php') === true, 'notify_shop_owner delivers to shop owner');
check($notifyCount($shopOwnerId) === $beforeCount + 1, 'notify_shop_owner inserts exactly one notification');
check(notify_shop_owner(0, 'order', '平台自营', '不应投递') === false, 'notify_shop_owner skips platform-owned order (shop_id=0)');
check(notify_shop_owner(999999, 'order', '不存在店铺', '不应投递') === false, 'notify_shop_owner skips unknown shop');
notify_shop_order_paid(['shop_id' => $tShopId, 'order_no' => 'QA20261217001', 'total_amount' => '199.00']);
$paidNotice = one('SELECT title, body FROM user_notifications WHERE user_id=? ORDER BY id DESC LIMIT 1', [$shopOwnerId]);
check($paidNotice && $paidNotice['title'] === '新订单待发货', 'paid order notifies merchant with 待发货 title');
check($paidNotice && strpos($paidNotice['body'], '199.00') !== false && strpos($paidNotice['body'], 'QA20261217001') !== false, 'paid order notice carries amount and order_no');
$orderSrc = file_get_contents(__DIR__ . '/../lib/order.php');
check(substr_count($orderSrc, 'notify_shop_owner(') === 5, 'paid helper + refund/fail + after_sale/fail branches notify merchant');
$reviewSrc = file_get_contents(__DIR__ . '/../review.php');
check(strpos($reviewSrc, 'notify_shop_owner') !== false, 'review.php notifies shop owner');
$auditNotifySrc = file_get_contents(__DIR__ . '/../admin/product_audit.php');
check(strpos($auditNotifySrc, 'INSERT INTO user_notifications') !== false, 'product audit result notifies merchant');
// ===== 2026-12-17 P0-2：店铺资料（经营范围 + 发货地）必填与缺失提示 =====
$listSrc = file_get_contents(__DIR__ . '/../product_list.php');
check(strpos($listSrc, "name=\"business_scope\"") !== false, 'product_list exposes business_scope input');
check(strpos($listSrc, '店铺资料未完善') !== false, 'product_list shows profile-incomplete hint');
check(strpos($listSrc, 'SET ship_from = ?, certifications = ?, business_scope = ?') !== false, 'shop profile save writes business_scope');
// ===== 2026-12-17 P1：金额口径扣退款 / 低库存告警 / 线下退款登记 =====
$p1Cat = (int)(one('SELECT id FROM categories LIMIT 1')['id'] ?? 0);
check(low_stock_threshold() === 10, 'low stock threshold stays 10');
query("INSERT INTO products(shop_id,title,price,stock,category_id,status,audit_status) VALUES(?, 'P1低库存测试品','9.90',5,?,1,'approved')", [$tShopId, $p1Cat]);
$p1ProductId = (int)$conn->insert_id;
$low = low_stock_products($tShopId, 5);
check($low['count'] === 1 && (int)$low['items'][0]['id'] === $p1ProductId && (int)$low['items'][0]['stock'] === 5, 'low_stock_products picks in-stock row at/under threshold');
query("UPDATE products SET stock=50 WHERE id=?", [$p1ProductId]);
check(low_stock_products($tShopId, 5)['count'] === 0, 'low_stock_products ignores stock above threshold');
query("UPDATE products SET stock=5 WHERE id=?", [$p1ProductId]);

// 对账单口径：仅退款订单单列退款、并从净销售额中剔除
query("INSERT INTO orders(order_no,user_id,total_amount,discount_amount,total_price,status,shop_id,stock_reserved,payment_method,paid_at,created_at) VALUES('QA-P1-OK',?,100.00,10.00,100.00,'paid',?,1,'demo',NOW(),NOW())", [$pcBuyer,$tShopId]);
$qOkId = (int)$conn->insert_id;
query("INSERT INTO orders(order_no,user_id,total_amount,discount_amount,total_price,status,shop_id,stock_reserved,payment_method,paid_at,created_at) VALUES('QA-P1-RF',?,50.00,0.00,50.00,'paid',?,1,'demo',NOW(),NOW())", [$pcBuyer,$tShopId]);
$qRfId = (int)$conn->insert_id;
query("INSERT INTO refund_requests(order_id,user_id,reason,status,processed_at) VALUES(?,?,'P1口径测试退款','approved',NOW())", [$qRfId,$pcBuyer]);
$statement = shop_statement_rows($tShopId, date('Y-m'));
check(in_array('退款情况', $statement[0], true), 'statement header exposes refund column');
$rfRow = null;
foreach ($statement as $stRow) { if (($stRow[0] ?? '') === 'QA-P1-RF') $rfRow = $stRow; }
check($rfRow !== null && $rfRow[8] === '仅退款已退', 'statement marks approved refund order');
$netRow = null;
foreach ($statement as $stRow) { if (($stRow[0] ?? '') === '净销售额（实付 − 退款）') $netRow = $stRow; }
check($netRow !== null && $netRow[1] === "\t".money(9000), 'statement net sales = paid minus refunded');
$dashSrc = file_get_contents(__DIR__ . '/../shop_dashboard.php');
check(strpos($dashSrc, 'aa.status=\'refunded\'') !== false, 'dashboard sales excludes refunded orders (incl. completed returns)');

// 线下退款登记：demo 单拒绝、渠道校验、成功后关单+回补库存+留言留痕
$_p1Sess = $_SESSION;
$_SESSION = ['user_id' => $pcMerchUid, 'role' => 'merchant', 'csrf_token' => 'qa-csrf'];
try { change_order($qOkId, $pcMerchUid, 'refund_offline', ['refund_channel' => '支付宝', 'refund_ref' => 'QA9999999']); check(false, 'demo order must not accept offline refund'); }
catch (DomainException $e) { check(strpos($e->getMessage(), '演示支付订单') !== false, 'offline refund rejects demo-paid order'); }
query("INSERT INTO orders(order_no,user_id,total_amount,discount_amount,total_price,status,shop_id,stock_reserved,payment_method,paid_at,created_at) VALUES('QA-P1-OFF',?,60.00,0.00,60.00,'paid',?,1,'alipay_sandbox',NOW(),NOW())", [$pcBuyer,$tShopId]);
$qOffId = (int)$conn->insert_id;
query("INSERT INTO order_items(order_id,product_id,price,quantity,product_title) VALUES(?,?,9.90,1,'P1低库存测试品')", [$qOffId,$p1ProductId]);
query("INSERT INTO refund_requests(order_id,user_id,reason,status) VALUES(?,?,'P1线下退款测试','pending')", [$qOffId,$pcBuyer]);
$stockBefore = (int)one('SELECT stock FROM products WHERE id=?', [$p1ProductId])['stock'];
try { change_order($qOffId, $pcMerchUid, 'refund_offline', ['refund_channel' => '支', 'refund_ref' => 'QA9999999']); check(false, 'short channel must be rejected'); }
catch (DomainException $e) { check(strpos($e->getMessage(), '退款渠道') !== false, 'offline refund validates channel length'); }
change_order($qOffId, $pcMerchUid, 'refund_offline', ['refund_channel' => '支付宝', 'refund_ref' => 'QA20261217999']);
$offOrder = one('SELECT status FROM orders WHERE id=?', [$qOffId]);
$offRefund = one('SELECT status FROM refund_requests WHERE order_id=?', [$qOffId]);
$offStock = (int)one('SELECT stock FROM products WHERE id=?', [$p1ProductId])['stock'];
$offMsg = one("SELECT content FROM order_messages WHERE order_id=? AND sender_role='merchant' ORDER BY id DESC LIMIT 1", [$qOffId]);
check($offOrder['status'] === 'cancelled' && $offRefund['status'] === 'approved', 'offline refund closes order and approves request');
check($offStock === $stockBefore + 1, 'offline refund restores stock');
check($offMsg && strpos($offMsg['content'], 'QA20261217999') !== false, 'offline refund leaves voucher trace in order messages');
$offVoucher = one('SELECT refund_channel, refund_ref FROM refund_requests WHERE order_id=?', [$qOffId]);
check($offVoucher && $offVoucher['refund_channel'] === '支付宝' && $offVoucher['refund_ref'] === 'QA20261217999', 'offline refund stores structured channel and reference');

// ===== 2026-12-17 P2：商户券（店铺归属 + 跨店禁用）=====
$qCouponId = admin_create_coupon('QA商户券', 500, 0, 10, 0, null, 'product', $p1ProductId, null, $tShopId);
$qCoupon = one('SELECT scope, product_id, shop_id FROM coupons WHERE id=?', [$qCouponId]);
check((int)$qCoupon['shop_id'] === $tShopId, 'merchant coupon binds shop_id');
check($qCoupon['scope'] === 'all' && $qCoupon['product_id'] === null, 'merchant coupon forces scope=all（不支持指定单品）');
query("INSERT INTO user_coupons(user_id,coupon_id,status,claimed_at) VALUES(?,?,'unused',NOW())", [$pcBuyer, $qCouponId]);
$qUcId = (int)$conn->insert_id;
$sameShopTitles = array_column(coupons_for_user($pcBuyer, null, [$p1ProductId], [$tShopId]), 'title');
check(in_array('QA商户券', $sameShopTitles, true), 'merchant coupon offered when whole cart belongs to its shop');
$otherShopTitles = array_column(coupons_for_user($pcBuyer, null, [$p1ProductId], [$tShopId + 9999]), 'title');
check(!in_array('QA商户券', $otherShopTitles, true), 'merchant coupon hidden when cart shops do not match');
$mixedShopTitles = array_column(coupons_for_user($pcBuyer, null, [$p1ProductId], [$tShopId, $tShopId + 9999]), 'title');
check(!in_array('QA商户券', $mixedShopTitles, true), 'merchant coupon hidden in multi-shop cart（只保留平台券）');
$qForeignProduct = one('SELECT id FROM products WHERE shop_id<>? AND status=1 LIMIT 1', [$tShopId]);
if ($qForeignProduct) {
    try { coupon_consume_locked($pcBuyer, $qUcId, 10000, [(int)$qForeignProduct['id']]); check(false, 'merchant coupon must reject foreign-shop product'); }
    catch (DomainException $e) { check(strpos($e->getMessage(), '仅限在所属店铺') !== false, 'merchant coupon rejects foreign-shop product at consume time'); }
}
check((bool)one('SELECT id FROM coupons WHERE shop_id IS NULL AND active=1 LIMIT 1'), 'platform coupons untouched by merchant coupon change');

// ===== 2026-12-17 S1/S2：佣金快照 + 结算单（售后期闸门 / 幂等 / 恒等式）=====
putenv('SHOP_DEMO_PAYMENT=1');
$stBuyer = insert_user('qa_settle_buyer', 'user');
query("INSERT INTO user_addresses(user_id,receiver_name,receiver_phone,receiver_address,is_default) VALUES(?,'结算买家','13800000009','测试省测试市结算地址',1)", [$stBuyer]);
$stAddress = (int)$conn->insert_id;
$stShop = $tShopId;
$_SESSION = ['user_id' => $stBuyer, 'role' => 'user', 'csrf_token' => 'qa-csrf'];
$stOrderId = (int)create_orders($stBuyer, $p1ProductId, 1, $stAddress, 'settle-order')[0];
query('UPDATE shops SET commission_rate=5.00 WHERE id=?', [$stShop]);
change_order($stOrderId, $stBuyer, 'pay');
$stPaid = one('SELECT total_amount,discount_amount,points_discount_cents,member_discount_cents,commission_rate,commission_cents,settle_status FROM orders WHERE id=?', [$stOrderId]);
$stBase = (int)round(((float)$stPaid['total_amount'] - (float)$stPaid['discount_amount']) * 100) - (int)$stPaid['points_discount_cents'] - (int)$stPaid['member_discount_cents'];
check((float)$stPaid['commission_rate'] === 5.0, 'commission rate snapshot written on payment');
check((int)$stPaid['commission_cents'] === (int)round($stBase * 5 / 100), 'commission cents = paid base × rate');
check($stPaid['settle_status'] === 'pending', 'paid order enters pending settlement');
// 完成订单并把完成时间回填到 8 天前（过 7 天售后期）
$_SESSION['role'] = 'merchant';
change_order($stOrderId, $pcMerchUid, 'ship', ['express_company' => '测试快递', 'express_no' => 'TESTSETTLE01']);
$_SESSION['role'] = 'user';
change_order($stOrderId, $stBuyer, 'receive');
query('UPDATE orders SET completed_at=NOW()-INTERVAL 8 DAY WHERE id=?', [$stOrderId]);
$stMonth = date('Y-m', strtotime('-8 day'));
$stGen = settlement_generate($stShop, $stMonth);
$stRow = one('SELECT * FROM settlements WHERE id=?', [$stGen['id']]);
check((int)$stRow['commission_cents'] >= (int)$stPaid['commission_cents'], 'settlement includes this order commission');
check((int)$stRow['net_cents'] === (int)$stRow['gross_cents'] - (int)$stRow['commission_cents'] + (int)$stRow['adjust_cents'], 'settlement identity net = gross - commission + adjust');
check(one('SELECT settle_status FROM orders WHERE id=?', [$stOrderId])['settle_status'] === 'settled', 'order flagged settled after generation');
$stGen2 = settlement_generate($stShop, $stMonth);
check($stGen2['existed'] === true && (int)$stGen2['id'] === (int)$stGen['id'], 'settlement generation is idempotent per shop+month');
// 售后期内的新完成单不进可结算
$stFreshId = (int)create_orders($stBuyer, $p1ProductId, 1, $stAddress, 'settle-fresh')[0];
change_order($stFreshId, $stBuyer, 'pay');
$_SESSION['role'] = 'merchant';
change_order($stFreshId, $pcMerchUid, 'ship', ['express_company' => '测试快递', 'express_no' => 'TESTSETTLE02']);
$_SESSION['role'] = 'user';
change_order($stFreshId, $stBuyer, 'receive');
check((int)settle_pending_totals($stShop)['count'] === 0, 'orders inside 7-day window stay out of settlement');
// 退款单退出结算
$stRefundId = (int)create_orders($stBuyer, $p1ProductId, 1, $stAddress, 'settle-refund')[0];
change_order($stRefundId, $stBuyer, 'pay');
change_order($stRefundId, $stBuyer, 'refund', ['reason' => '结算口径测试退款']);
$_SESSION['role'] = 'merchant';
change_order($stRefundId, $pcMerchUid, 'refund_approve');
check(one('SELECT settle_status FROM orders WHERE id=?', [$stRefundId])['settle_status'] === 'none', 'refunded order leaves settlement');
// 对账单新增佣金列与净结算行
$stStatement = shop_statement_rows($stShop, $stMonth);
check(in_array('佣金（元）', $stStatement[0], true), 'statement carries commission column');
check(in_array('净结算（净销售额 − 佣金）', array_column($stStatement, 0), true), 'statement carries net settlement row');
// ===== 2026-12-17 R1/R2：真实渠道退款状态机（无沙箱密钥即失败态，可重试且幂等号复用）=====
query("INSERT INTO orders(order_no,user_id,total_amount,discount_amount,total_price,status,shop_id,stock_reserved,payment_method,paid_cents,paid_at,created_at)
    VALUES('QA-RF-STATE',?,50.00,0.00,50.00,'paid',?,0,'alipay_sandbox',5000,NOW(),NOW())", [$stBuyer, $stShop]);
$rfStateId = (int)$conn->insert_id;
query("INSERT INTO refund_requests(order_id,user_id,reason,status) VALUES(?,?,'渠道退款状态机测试','pending')", [$rfStateId, $stBuyer]);
$rfId = (int)$conn->insert_id;
$_SESSION = ['user_id' => $pcMerchUid, 'role' => 'merchant', 'csrf_token' => 'qa-csrf'];
try { change_order($rfStateId, $pcMerchUid, 'refund_approve'); check(false, 'channel refund without sandbox keys must not report success'); }
catch (DomainException $e) { check(strpos($e->getMessage(), '待重试') !== false, 'channel refund failure is reported as retryable'); }
$rfRow1 = one('SELECT status,out_request_no,last_error,attempt_count FROM refund_requests WHERE id=?', [$rfId]);
check($rfRow1['status'] === 'refund_failed', 'failed channel refund lands in refund_failed (not stuck in refunding)');
check($rfRow1['attempt_count'] === 1 && $rfRow1['out_request_no'] === 'QA-RF-STATE-R'.$rfId, 'first attempt stores idempotent out_request_no');
check((string)$rfRow1['last_error'] !== '', 'failed attempt records last_error for merchant');
check(one('SELECT status FROM orders WHERE id=?', [$rfStateId])['status'] === 'paid', 'order stays paid until channel refund succeeds');
$rfNotice = one("SELECT title FROM user_notifications WHERE user_id=? ORDER BY id DESC LIMIT 1", [$pcMerchUid]);
check($rfNotice && $rfNotice['title'] === '渠道退款失败', 'merchant notified when channel refund fails');
// 重试：refund_failed 允许再次发起，幂等号复用，尝试次数累加
try { change_order($rfStateId, $pcMerchUid, 'refund_approve'); check(false, 'retry still fails without sandbox keys'); }
catch (DomainException $e) { check(true, 'retry path reachable from refund_failed'); }
$rfRow2 = one('SELECT status,out_request_no,attempt_count FROM refund_requests WHERE id=?', [$rfId]);
check($rfRow2['attempt_count'] === 2 && $rfRow2['out_request_no'] === $rfRow1['out_request_no'], 'retry reuses out_request_no and bumps attempt_count');
check(strpos((string)file_get_contents(__DIR__.'/../scripts/cron_refund_reconcile.php'), 'refund_failed') !== false, 'reconcile cron scans refund_failed');
check(strpos((string)file_get_contents(__DIR__.'/../scripts/cron_refund_reconcile.php'), 'refunding') !== false, 'reconcile cron rescues stuck refunding');
// ===== 2026-12-17 R2 延伸：退货退款（售后收货）同样走渠道退款 =====
query("INSERT INTO orders(order_no,user_id,total_amount,discount_amount,total_price,status,shop_id,stock_reserved,payment_method,paid_cents,paid_at,created_at)
    VALUES('QA-AS-STATE',?,80.00,0.00,80.00,'shipped',?,0,'alipay_sandbox',8000,NOW(),NOW())", [$stBuyer, $stShop]);
$asOrderId = (int)$conn->insert_id;
query("INSERT INTO after_sale_requests(order_id,user_id,reason,status,return_express_company,return_express_no) VALUES(?,?,'退货退款渠道测试','approved','测试快递','SF1234567890')", [$asOrderId, $stBuyer]);
$asId = (int)$conn->insert_id;
$_SESSION = ['user_id' => $pcMerchUid, 'role' => 'merchant', 'csrf_token' => 'qa-csrf'];
try { change_order($asOrderId, $pcMerchUid, 'after_sale_receive'); check(false, 'after-sale channel refund without keys must not report success'); }
catch (DomainException $e) { check(strpos($e->getMessage(), '待重试') !== false, 'after-sale channel refund failure is retryable'); }
$asRow1 = one('SELECT status,out_request_no,last_error,attempt_count FROM after_sale_requests WHERE id=?', [$asId]);
check($asRow1['status'] === 'refund_failed', 'after-sale refund lands in refund_failed');
check($asRow1['attempt_count'] === 1 && $asRow1['out_request_no'] === 'QA-AS-STATE-A'.$asId, 'after-sale refund stores idempotent out_request_no');
check((string)$asRow1['last_error'] !== '', 'after-sale refund records last_error');
check(one('SELECT status FROM orders WHERE id=?', [$asOrderId])['status'] === 'shipped', 'order stays shipped until after-sale refund succeeds');
$asNotice = one("SELECT title FROM user_notifications WHERE user_id=? ORDER BY id DESC LIMIT 1", [$pcMerchUid]);
check($asNotice && $asNotice['title'] === '退货退款渠道退款失败', 'merchant notified when after-sale refund fails');
try { change_order($asOrderId, $pcMerchUid, 'after_sale_receive'); check(false, 'after-sale retry still fails without keys'); }
catch (DomainException $e) { check(true, 'after-sale retry reachable from refund_failed'); }
$asRow2 = one('SELECT status,out_request_no,attempt_count FROM after_sale_requests WHERE id=?', [$asId]);
check($asRow2['attempt_count'] === 2 && $asRow2['out_request_no'] === $asRow1['out_request_no'], 'after-sale retry reuses out_request_no and bumps attempt_count');
check(strpos((string)file_get_contents(__DIR__.'/../scripts/cron_refund_reconcile.php'), 'after_sale_requests') !== false, 'reconcile cron also scans after-sale refunds');
check(after_sale_status_name('refund_failed') === '渠道退款失败，可重试', 'after-sale status label covers channel failure');
// ===== 首页分工（2026-12-22 用户拍板）：首页=闲置集市，原 B2C 商城整体迁到 mall.php =====
check(strpos(file_get_contents(__DIR__.'/../index.php'), 'c2c_detail.php') !== false && strpos(file_get_contents(__DIR__.'/../index.php'), '担保交易三步走') !== false, 'homepage renders the c2c marketplace');
check(strpos(file_get_contents(__DIR__.'/../mall.php'), "view_render('index'") !== false && strpos(file_get_contents(__DIR__.'/../mall.php'), 'lib/view.php') !== false, 'legacy b2c homepage moved intact to mall.php');
check(strpos(file_get_contents(__DIR__.'/../lib/render.php'), 'href="mall.php"') !== false && strpos(file_get_contents(__DIR__.'/../lib/render.php'), 'href="c2c_publish.php"') !== false, 'nav exposes marketplace home, mall and publish entries');
check(strpos(file_get_contents(__DIR__.'/../product_list.php'), "require_once __DIR__ . '/lib/shop.php'") !== false, 'merchant product page loads shared lib so low_stock_threshold exists');

// ===== C2C 闲置担保交易（2026-12-22）：费率、账本、状态机、越权、裁决、自动确认 =====
require_once __DIR__.'/../lib/c2c.php';
check((int)one('SELECT COUNT(*) AS n FROM c2c_commission_rules')['n'] === 4, 'c2c commission rules seeded with 4 tiers');
check((int)c2c_rule('luxury')['commission_bp'] === 500 && (int)c2c_rule('daily')['deposit_bp'] === 10000, 'c2c rule values match seed');
$c2cSeller = insert_user('qa_c2c_seller','user');
$c2cBuyer = insert_user('qa_c2c_buyer','user');
$c2cOther = insert_user('qa_c2c_other','user');
$c2cPoor = insert_user('qa_c2c_poor','user');
c2c_ledger($c2cSeller, null, 'topup', 50000, 'test topup');
check(c2c_balance($c2cSeller) === 50000, 'c2c balance equals ledger sum after topup');
$c2cInsertItem = function($sellerId, $priceCents, $title, $tier = 'daily') {
    $rule = c2c_rule($tier);
    query('INSERT INTO c2c_items(seller_id,title,description,category_tier,condition_level,price_cents,deposit_bp,commission_bp) VALUES(?,?,?,?,?,?,?,?)',
        [$sellerId, $title, '测试用闲置商品描述十个字以上', $tier, 'used', $priceCents, (int)$rule['deposit_bp'], (int)$rule['commission_bp']]);
    return (int)$GLOBALS['conn']->insert_id;
};
$addr = ['name'=>'测试买家','phone'=>'13800001111','address'=>'测试省测试市测试路 1 号'];
$item1 = $c2cInsertItem($c2cSeller, 10000, 'QA 二手键盘');
$r1 = c2c_order_create($c2cBuyer, $item1, $addr);
check($r1['deposit'] === 10000 && $r1['commission'] === 100, 'c2c order freezes 100% deposit and 1% commission');
$o1 = c2c_order($r1['id']);
check($o1['status'] === 'pending_pay' && (int)$o1['seller_income_cents'] === 9900, 'c2c order opens as pending_pay with net seller income');
check(one('SELECT status FROM c2c_items WHERE id=?', [$item1])['status'] === 'locked', 'c2c item locked once ordered');
check(c2c_balance($c2cSeller) === 40000 && c2c_frozen($c2cSeller) === 10000, 'c2c deposit frozen from seller balance immediately');
$itemSelf = $c2cInsertItem($c2cSeller, 5000, 'QA 自买测试');
rejects(function() use ($c2cSeller, $itemSelf, $addr) { c2c_order_create($c2cSeller, $itemSelf, $addr); }, 'c2c self purchase rejected');
$itemPoor = $c2cInsertItem($c2cPoor, 10000, 'QA 保证金不足商品');
rejects(function() use ($c2cBuyer, $itemPoor, $addr) { c2c_order_create($c2cBuyer, $itemPoor, $addr); }, 'c2c order rejected when seller deposit insufficient');
check(one('SELECT status FROM c2c_items WHERE id=?', [$itemPoor])['status'] === 'on_sale', 'c2c rejected order leaves item on sale');
rejects(function() use ($r1, $c2cSeller) { c2c_order_ship($r1['id'], $c2cSeller, 'express', '顺丰', 'SF001'); }, 'c2c ship requires paid escrow');
c2c_order_pay($r1['id'], $c2cBuyer);
check(c2c_order($r1['id'])['status'] === 'paid_escrow', 'c2c payment moves order into escrow');
rejects(function() use ($r1, $c2cBuyer) { c2c_order_pay($r1['id'], $c2cBuyer); }, 'c2c double payment rejected');
rejects(function() use ($r1, $c2cBuyer) { c2c_order_confirm($r1['id'], $c2cBuyer); }, 'c2c confirm requires shipped');
c2c_order_ship($r1['id'], $c2cSeller, 'express', '顺丰', 'SF12345');
$o1 = c2c_order($r1['id']);
check($o1['status'] === 'shipped' && $o1['auto_confirm_at'] !== null, 'c2c shipment sets 7-day auto confirm deadline');
c2c_order_confirm($r1['id'], $c2cBuyer);
check(c2c_order($r1['id'])['status'] === 'completed', 'c2c buyer confirm completes order');
check(c2c_balance($c2cSeller) === 50000, 'c2c deposit released back after completion');
check(one('SELECT status FROM c2c_items WHERE id=?', [$item1])['status'] === 'sold', 'c2c item marked sold after completion');
$item2 = $c2cInsertItem($c2cSeller, 8800, 'QA 取消订单商品');
$r2 = c2c_order_create($c2cOther, $item2, $addr);
c2c_order_cancel($r2['id'], $c2cOther);
check(c2c_order($r2['id'])['status'] === 'cancelled' && one('SELECT status FROM c2c_items WHERE id=?', [$item2])['status'] === 'on_sale', 'c2c cancel releases item back on sale');
check(c2c_balance($c2cSeller) === 50000, 'c2c cancel releases frozen deposit');
$item3 = $c2cInsertItem($c2cSeller, 20000, 'QA 争议商品');
$r3 = c2c_order_create($c2cBuyer, $item3, $addr);
c2c_order_pay($r3['id'], $c2cBuyer);
c2c_order_ship($r3['id'], $c2cSeller, 'express', '中通', 'ZT8888');
rejects(function() use ($r3, $c2cBuyer) { c2c_dispute_open($r3['id'], $c2cBuyer, 'not_received', '太短'); }, 'c2c dispute requires detailed claim');
rejects(function() use ($r3, $c2cOther) { c2c_dispute_open($r3['id'], $c2cOther, 'not_received', '我根本没收到货，卖家也不理我'); }, 'c2c dispute restricted to buyer');
$d3 = c2c_dispute_open($r3['id'], $c2cBuyer, 'not_received', '快递显示签收但我根本没收到货');
check(c2c_order($r3['id'])['status'] === 'disputed', 'c2c dispute puts order into disputed state');
rejects(function() use ($r3, $c2cBuyer) { c2c_dispute_open($r3['id'], $c2cBuyer, 'damaged', '重复发起争议测试用例'); }, 'c2c duplicate dispute rejected');
c2c_dispute_reply($d3, $c2cSeller, '已按单号发出，请核对快递');
check(one('SELECT status FROM c2c_disputes WHERE id=?', [$d3])['status'] === 'seller_replied', 'c2c seller reply recorded');
$sellerBefore = c2c_balance($c2cSeller);
$judge = c2c_dispute_resolve($d3, $superId, 'buyer', '物流无签收记录，支持买家');
$d3Row = one('SELECT * FROM c2c_disputes WHERE id=?', [$d3]);
check($d3Row['status'] === 'resolved_buyer' && (int)$d3Row['forfeit_cents'] === 20000, 'c2c buyer verdict forfeits frozen deposit');
check(c2c_order($r3['id'])['status'] === 'refunded', 'c2c buyer verdict refunds order');
check(c2c_balance($c2cBuyer) === 20000 && c2c_balance($c2cSeller) === $sellerBefore, 'c2c refund credits buyer without double-charging seller');
rejects(function() use ($d3, $superId) { c2c_dispute_resolve($d3, $superId, 'seller', '重复裁决'); }, 'c2c dispute cannot be judged twice');
$item4 = $c2cInsertItem($c2cSeller, 10000, 'QA 部分赔付商品');
$r4 = c2c_order_create($c2cBuyer, $item4, $addr);
c2c_order_pay($r4['id'], $c2cBuyer);
c2c_order_ship($r4['id'], $c2cSeller, 'express', '圆通', 'YT6666');
$d4 = c2c_dispute_open($r4['id'], $c2cBuyer, 'damaged', '外壳裂了，我只要求赔差价');
c2c_dispute_reply($d4, $c2cSeller, '发货前完好，愿意承担部分');
c2c_dispute_resolve($d4, $superId, 'split', '双方各让一步，部分赔付', 3000);
check(c2c_order($r4['id'])['status'] === 'completed' && c2c_balance($c2cBuyer) === 23000, 'c2c split verdict pays buyer partial amount');
check(c2c_balance($c2cSeller) === $sellerBefore - 3000, 'c2c split verdict only deducts split amount from seller');
$item5 = $c2cInsertItem($c2cSeller, 10000, 'QA 卖家胜诉商品');
$r5 = c2c_order_create($c2cBuyer, $item5, $addr);
c2c_order_pay($r5['id'], $c2cBuyer);
c2c_order_ship($r5['id'], $c2cSeller, 'express', '韵达', 'YD0001');
$d5 = c2c_dispute_open($r5['id'], $c2cBuyer, 'not_as_described', '颜色和图片有差别，我不想要了');
c2c_dispute_resolve($d5, $superId, 'seller', '卖家已提供实拍对比，色差在正常范围');
check(c2c_order($r5['id'])['status'] === 'completed' && c2c_balance($c2cSeller) === $sellerBefore - 3000, 'c2c seller verdict settles normally and releases deposit');
check(one('SELECT status FROM c2c_items WHERE id=?', [$item5])['status'] === 'sold', 'c2c seller verdict marks item sold');
$item6 = $c2cInsertItem($c2cSeller, 10000, 'QA 自动确认商品');
$r6 = c2c_order_create($c2cBuyer, $item6, $addr);
c2c_order_pay($r6['id'], $c2cBuyer);
c2c_order_ship($r6['id'], $c2cSeller, 'express', '极兔', 'JT2222');
query('UPDATE c2c_orders SET auto_confirm_at=DATE_SUB(NOW(), INTERVAL 1 HOUR) WHERE id=?', [$r6['id']]);
check(c2c_auto_confirm() === 1 && c2c_order($r6['id'])['status'] === 'completed', 'c2c cron auto-confirms shipped orders after deadline');
check(c2c_frozen($c2cSeller) === 0, 'c2c no deposit left frozen after all orders closed');
check(c2c_status_text('disputed') === '争议处理中' && c2c_status_text('paid_escrow') === '担保中·待发货', 'c2c status labels readable');
// ===== C2C 二期（2026-12-22 用户拍板）：卖家改价 / 发货方式三选+面交确认码 / 面交低佣金 / 低值免保证金 =====
$s2 = insert_user('qa_c2c_seller2','user');
c2c_ledger($s2, null, 'topup', 50000, 'test topup 2');
$itemA = $c2cInsertItem($s2, 8900, 'QA 议价键盘');
$rA = c2c_order_create($c2cBuyer, $itemA, $addr);
check($rA['deposit'] === 8900 && $rA['commission'] === 89, 'c2c tier defaults applied before reprice');
$rp = c2c_order_reprice($rA['id'], $s2, 6900);
$oA = c2c_order($rA['id']);
check($rp['total'] === 6900 && (int)$oA['total_cents'] === 6900 && (int)$oA['original_total_cents'] === 8900, 'c2c reprice keeps old price and rewrites total');
check((int)$oA['deposit_cents'] === 6900 && (int)$oA['commission_cents'] === 69 && (int)$oA['seller_income_cents'] === 6831, 'c2c reprice recomputes deposit, commission and net income');
check(c2c_balance($s2) === 43100 && c2c_frozen($s2) === 6900, 'c2c reprice releases the surplus deposit immediately');
rejects(function() use ($rA, $s2) { c2c_order_reprice($rA['id'], $s2, 5900); }, 'c2c reprice limited to once per order');
c2c_order_pay($rA['id'], $c2cBuyer);
rejects(function() use ($rA, $s2) { c2c_order_reprice($rA['id'], $s2, 5000); }, 'c2c reprice rejected after buyer paid');
c2c_order_ship($rA['id'], $s2, 'express', '顺丰', 'SF9900');
c2c_order_confirm($rA['id'], $c2cBuyer);
$oA = c2c_order($rA['id']);
check($oA['status'] === 'completed' && (int)$oA['commission_cents'] === 69 && (int)$oA['seller_income_cents'] === 6831, 'c2c express settle keeps the repriced commission');
check(c2c_balance($s2) === 50000 && c2c_frozen($s2) === 0, 'c2c repriced deposit fully released on completion');
$itemB = $c2cInsertItem($s2, 3000, 'QA 三十元小东西');
$rB = c2c_order_create($c2cBuyer, $itemB, $addr);
check((int)c2c_order($rB['id'])['deposit_cents'] === 0 && c2c_balance($s2) === 50000 && c2c_frozen($s2) === 0, 'c2c low value order waives deposit entirely');
rejects(function() use ($rB, $s2) { c2c_order_ship($rB['id'], $s2, 'express', '', ''); }, 'c2c express shipment requires carrier and tracking number');
c2c_order_cancel($rB['id'], $c2cBuyer);
$itemC = $c2cInsertItem($s2, 20000, 'QA 面交相机');
$rC = c2c_order_create($c2cBuyer, $itemC, $addr);
c2c_order_pay($rC['id'], $c2cBuyer);
$code = c2c_order_ship($rC['id'], $s2, 'meet');
$oC = c2c_order($rC['id']);
check(strlen($code) === 6 && $oC['delivery_mode'] === 'meet' && $oC['pickup_code'] === $code, 'c2c meet delivery generates a 6-digit pickup code');
rejects(function() use ($rC, $c2cBuyer) { c2c_order_confirm($rC['id'], $c2cBuyer, '000000'); }, 'c2c meet confirm rejects wrong pickup code');
c2c_order_confirm($rC['id'], $c2cBuyer, $code);
$oC = c2c_order($rC['id']);
check($oC['status'] === 'completed' && (int)$oC['commission_bp'] === 50, 'c2c meet settle drops commission to the meet tier');
check((int)$oC['commission_cents'] === 100 && (int)$oC['seller_income_cents'] === 19900, 'c2c meet commission and net income recomputed at settlement');
check(c2c_balance($s2) === 50000 && c2c_frozen($s2) === 0, 'c2c meet order releases deposit after handover');
rejects(function() use ($rC, $s2) { c2c_order_ship($rC['id'], $s2, 'teleport', 'X', '1'); }, 'c2c unknown delivery mode rejected');

$_SESSION = $_p1Sess;
echo "$assertions integration assertions passed. Test database: $testDb\n";
// 成功即自清理：失败时走到这里之前就抛异常退出，临时库会保留供排查（30 天后由 scripts/cleanup_test_databases.php 兜底清理）
$conn->select_db($source);
foreach ([$testDb, $testDb . '_restore'] as $dropDb) {
    if ($conn->query('DROP DATABASE IF EXISTS `' . str_replace('`', '``', $dropDb) . '`')) {
        echo "已清理测试库：$dropDb\n";
    }
}
