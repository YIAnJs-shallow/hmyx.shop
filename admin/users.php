<?php
require __DIR__.'/inc/auth.php';require_permission('user.view');require __DIR__.'/inc/forms.php';$page_title='用户管理';
if ($_SERVER['REQUEST_METHOD']==='POST') {
 require_permission('user.manage');
 $id=(int)($_POST['id'] ?? 0);
 // 敏感操作（修改用户角色）：执行前需重新输入当前管理员密码
 require_admin_confirm_password('users.php','user',$id);
 admin_transaction(function(){ $id=(int)($_POST['id'] ?? 0);$role=$_POST['role'] ?? '';if(!in_array($role,['user','merchant'],true))throw new DomainException('只允许买家或商户角色');$u=one('SELECT role FROM users WHERE id=? FOR UPDATE',[$id]);if(!$u)throw new DomainException('用户不存在');query('UPDATE users SET role=? WHERE id=?',[$role,$id]);audit_log('user.role.change','user',$id,['old'=>$u['role'],'new'=>$role],'success',true); });header('Location: users.php',true,303);exit;
}
$page=max(1,(int)($_GET['page'] ?? 1));$offset=($page-1)*20;$q=trim($_GET['q'] ?? '');$status=trim($_GET['status'] ?? '');
$where='1=1';$params=[];
if($q!==''){$where.=' AND username LIKE ?';$params[]=like_contains($q);}
if(in_array($status,['active','disabled'],true)){$where.=' AND status=?';$params[]=$status;}
$count=(int)one('SELECT COUNT(*) n FROM users WHERE '.$where,$params)['n'];
$users=rows('SELECT id,username,role,status,created_at FROM users WHERE '.$where.' ORDER BY id DESC LIMIT 20 OFFSET '.$offset,$params);
$roleLabels=['user'=>'买家','merchant'=>'商户','admin'=>'管理员'];
require __DIR__.'/inc/header.php'; ?>
<h1>用户管理</h1>
<p class="admin-page-sub">这里管理前台买家与商户账号；后台管理员在「管理员账号」页面维护。点用户名可看详情并执行禁用/解禁。</p>
<form method="get">
    <input name="q" value="<?=h($q)?>" placeholder="用户名">
    <select name="status">
        <option value="">全部状态</option>
        <option value="active"<?=$status==='active'?' selected':''?>>正常</option>
        <option value="disabled"<?=$status==='disabled'?' selected':''?>>已禁用</option>
    </select>
    <button>筛选</button>
    <?php if($q!==''||$status!==''){ ?><a href="users.php">清空条件</a><?php } ?>
</form>
<p><a class="export-link" href="export.php?type=users&q=<?=h(rawurlencode($q))?>">导出当前筛选为 CSV</a></p>
<?php if($users): ?>
<table class="crud-table">
    <tr><th>编号</th><th>用户名</th><th>身份</th><th>状态</th><th>注册时间</th><th>操作</th></tr>
    <?php foreach($users as $u): ?>
    <tr>
        <td><?=(int)$u['id']?></td>
        <td><a href="user_detail.php?id=<?=(int)$u['id']?>"><?=h($u['username'])?></a></td>
        <td><?=h($roleLabels[$u['role']] ?? $u['role'])?></td>
        <td><?=$u['status']==='disabled'?'已禁用':'正常'?></td>
        <td><?=h((string)$u['created_at'])?></td>
        <td><a href="user_detail.php?id=<?=(int)$u['id']?>">详情</a><?php if($u['status']==='disabled'){ ?> · <span style="color:#fca5a5;">已禁用</span><?php } ?></td>
    </tr>
    <?php endforeach; ?>
</table>
<?php else: admin_empty_state('没有符合条件的用户', $q!==''||$status!=='' ? '换个关键词或清空筛选条件再试。' : '前台还没有注册买家或商户账号。', 'users.php', '清空筛选条件'); endif; ?>
<?php admin_pagination($page,$count);require __DIR__.'/inc/footer.php'; ?>
