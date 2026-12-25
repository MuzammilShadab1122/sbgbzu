<?php
require_once __DIR__.'/includes/auth.php'; require_once __DIR__.'/includes/db.php'; check_super_admin();
if(empty($_SESSION['admin_users_csrf'])) $_SESSION['admin_users_csrf']=bin2hex(random_bytes(32));
$roles=['admin'=>'Registration Admin','events_admin'=>'Events Admin','blog_admin'=>'Blog Admin']; $success=''; $error='';
if($_SERVER['REQUEST_METHOD']==='POST'){
 $token=$_POST['csrf_token']??'';
 if(!is_string($token)||!hash_equals($_SESSION['admin_users_csrf'],$token)) $error='Session expired. Refresh and try again.';
 else try{
  if(($_POST['action']??'')==='create_admin'){
   $email=strtolower(trim((string)($_POST['email']??'')));$password=(string)($_POST['password']??'');$role=(string)($_POST['role']??'');
   if(!filter_var($email,FILTER_VALIDATE_EMAIL)||strlen($email)>255)$error='Enter a valid email.';
   elseif(strlen($password)<12)$error='Password must be at least 12 characters.';
   elseif(!isset($roles[$role]))$error='Select a valid role.';
   else{$q=$db->prepare("SELECT id FROM users WHERE LOWER(email)=LOWER(?)");$q->execute([$email]);if($q->fetch())$error='This email already has an account.';else{$q=$db->prepare("INSERT INTO users(email,password,role) VALUES(?,?,?)");$q->execute([$email,password_hash($password,PASSWORD_DEFAULT),$role]);$success=$roles[$role].' created.';}}
  }elseif(($_POST['action']??'')==='delete_admin'){
   $id=(int)($_POST['id']??0);if($id<1||$id===(int)($_SESSION['admin_user_id']??0))$error='You cannot remove your own account.';
   else{$q=$db->prepare("DELETE FROM users WHERE id=? AND role IN ('admin','events_admin','blog_admin')");$q->execute([$id]);$success=$q->rowCount()?'Admin removed.':'No eligible admin was removed.';}
  }
 }catch(PDOException $e){error_log('Admin user management error: '.$e->getMessage());$error='Request failed. Please try again.';}
}
$admins=$db->query("SELECT id,email,role FROM users WHERE role IN ('admin','events_admin','blog_admin') ORDER BY role,email")->fetchAll(PDO::FETCH_ASSOC);
require_once __DIR__.'/includes/header.php';?>
<main class="mx-auto max-w-5xl px-4 sm:px-6 py-10">
<div class="flex justify-between flex-wrap gap-4 mb-8"><div><p class="text-xs font-black uppercase tracking-widest text-purple-500">Super Admin Control</p><h1 class="text-3xl font-black mt-2">Manage Admin Accounts</h1><p class="text-sm opacity-70 mt-2">Each account can access only its assigned section.</p></div><a href="admin.php" class="rounded-xl border px-4 py-2 text-sm font-bold">Back to Super Admin</a></div>
<?php if($success):?><p class="p-4 mb-5 rounded-xl bg-emerald-500/10 text-emerald-600"><?=htmlspecialchars($success,ENT_QUOTES,'UTF-8')?></p><?php endif;?><?php if($error):?><p class="p-4 mb-5 rounded-xl bg-red-500/10 text-red-600"><?=htmlspecialchars($error,ENT_QUOTES,'UTF-8')?></p><?php endif;?>
<section class="rounded-3xl border p-6 mb-8"><h2 class="text-lg font-black mb-4">Create Admin</h2><form method="post" class="grid gap-4 md:grid-cols-2"><input type="hidden" name="csrf_token" value="<?=htmlspecialchars($_SESSION['admin_users_csrf'],ENT_QUOTES,'UTF-8')?>"><input type="hidden" name="action" value="create_admin">
<label class="text-xs font-bold">Email<input type="email" name="email" required maxlength="255" class="mt-2 w-full rounded-xl border bg-transparent p-3"></label>
<label class="text-xs font-bold">Role<select name="role" required class="mt-2 w-full rounded-xl border bg-transparent p-3"><option value="admin">Registration Admin</option><option value="events_admin">Events Admin</option><option value="blog_admin">Blog Admin</option></select></label>
<label class="text-xs font-bold md:col-span-2">Temporary password (12+ characters)<input type="password" name="password" required minlength="12" autocomplete="new-password" class="mt-2 w-full rounded-xl border bg-transparent p-3"></label><button class="md:col-span-2 rounded-xl bg-purple-600 text-white font-bold p-3">Create Admin</button></form></section>
<section class="rounded-3xl border overflow-hidden"><h2 class="p-6 text-lg font-black">Existing Admins</h2><div class="overflow-x-auto"><table class="w-full text-sm"><thead><tr class="bg-slate-100 dark:bg-white/5"><th class="p-4 text-left">Email</th><th class="p-4 text-left">Role</th><th class="p-4 text-left">Permissions</th><th class="p-4">Action</th></tr></thead><tbody><?php foreach($admins as $a):?><tr class="border-t"><td class="p-4"><?=htmlspecialchars($a['email'],ENT_QUOTES,'UTF-8')?></td><td class="p-4"><?=htmlspecialchars($roles[$a['role']],ENT_QUOTES,'UTF-8')?></td><td class="p-4"><?=$a['role']==='admin'?'Attendees and cards':($a['role']==='events_admin'?'Events and recap galleries':'Blog posts only')?></td><td class="p-4"><form method="post" onsubmit="return confirm('Remove this account?')"><input type="hidden" name="csrf_token" value="<?=htmlspecialchars($_SESSION['admin_users_csrf'],ENT_QUOTES,'UTF-8')?>"><input type="hidden" name="action" value="delete_admin"><input type="hidden" name="id" value="<?=(int)$a['id']?>"><button class="border border-red-400 text-red-600 rounded-lg px-3 py-2">Remove</button></form></td></tr><?php endforeach;?></tbody></table></div></section></main><?php require_once __DIR__.'/includes/footer.php';?>