<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/db.php';
check_super_admin();

if (empty($_SESSION['admin_users_csrf'])) {
    $_SESSION['admin_users_csrf'] = bin2hex(random_bytes(32));
}
$success = '';
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $token = $_POST['csrf_token'] ?? '';
    if (!is_string($token) || !hash_equals($_SESSION['admin_users_csrf'], $token)) {
        $error = 'Your session expired. Refresh the page and try again.';
    } else {
        $action = $_POST['action'] ?? '';
        try {
            if ($action === 'create_admin') {
                $email = strtolower(trim((string)($_POST['email'] ?? '')));
                $password = (string)($_POST['password'] ?? '');
                if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 255) {
                    $error = 'Enter a valid email address.';
                } elseif (strlen($password) < 12) {
                    $error = 'Password must contain at least 12 characters.';
                } else {
                    $check = $db->prepare("SELECT id FROM users WHERE LOWER(email) = LOWER(?) LIMIT 1");
                    $check->execute([$email]);
                    if ($check->fetch()) {
                        $error = 'An account with this email already exists.';
                    } else {
                        $stmt = $db->prepare("INSERT INTO users (email, password, role) VALUES (?, ?, 'admin')");
                        $stmt->execute([$email, password_hash($password, PASSWORD_DEFAULT)]);
                        $success = 'Registration Admin account created successfully.';
                    }
                }
            } elseif ($action === 'delete_admin') {
                $id = (int)($_POST['id'] ?? 0);
                if ($id < 1 || $id === (int)($_SESSION['admin_user_id'] ?? 0)) {
                    $error = 'You cannot remove your own account.';
                } else {
                    $stmt = $db->prepare("DELETE FROM users WHERE id = ? AND role = 'admin'");
                    $stmt->execute([$id]);
                    $success = $stmt->rowCount() ? 'Admin account removed.' : 'No regular admin account was removed.';
                }
            }
        } catch (PDOException $e) {
            error_log('Admin user management error: ' . $e->getMessage());
            $error = 'The request could not be completed. Please try again.';
        }
    }
}

$admins = $db->query("SELECT id, email FROM users WHERE role = 'admin' ORDER BY email ASC")->fetchAll(PDO::FETCH_ASSOC);
require_once __DIR__ . '/includes/header.php';
?>
<main class="mx-auto max-w-5xl px-4 sm:px-6 py-10">
    <div class="flex flex-wrap items-center justify-between gap-4 mb-8">
        <div><p class="text-xs font-black uppercase tracking-widest text-purple-500">Super Admin Control</p><h1 class="text-3xl font-black mt-2">Manage Registration Admins</h1><p class="text-sm opacity-70 mt-2">These accounts can access attendee records only.</p></div>
        <a href="admin.php" class="rounded-xl border border-slate-300 dark:border-white/20 px-4 py-2 text-sm font-bold">Back to Super Admin</a>
    </div>
    <?php if ($success): ?><div class="rounded-xl border border-emerald-500/30 bg-emerald-500/10 p-4 mb-6 text-sm font-bold"><?= htmlspecialchars($success, ENT_QUOTES, 'UTF-8') ?></div><?php endif; ?>
    <?php if ($error): ?><div class="rounded-xl border border-red-500/30 bg-red-500/10 p-4 mb-6 text-sm font-bold"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></div><?php endif; ?>
    <section class="rounded-3xl border border-slate-200 dark:border-white/10 bg-white dark:bg-white/[0.02] p-6 mb-8">
        <h2 class="text-lg font-black mb-4">Create a Registration Admin</h2>
        <form method="post" class="grid gap-4 md:grid-cols-[1fr_1fr_auto] items-end">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['admin_users_csrf'], ENT_QUOTES, 'UTF-8') ?>"><input type="hidden" name="action" value="create_admin">
            <label class="text-xs font-bold">Admin email<input type="email" name="email" required maxlength="255" class="mt-2 w-full rounded-xl border border-slate-300 dark:border-white/15 bg-transparent px-4 py-3 text-sm" placeholder="admin@example.com"></label>
            <label class="text-xs font-bold">Temporary password (12+ characters)<input type="password" name="password" required minlength="12" autocomplete="new-password" class="mt-2 w-full rounded-xl border border-slate-300 dark:border-white/15 bg-transparent px-4 py-3 text-sm"></label>
            <button class="rounded-xl bg-purple-600 hover:bg-purple-700 text-white font-black px-6 py-3 text-sm">Create Admin</button>
        </form>
    </section>
    <section class="rounded-3xl border border-slate-200 dark:border-white/10 overflow-hidden">
        <div class="p-6 border-b border-slate-200 dark:border-white/10"><h2 class="text-lg font-black">Existing Registration Admins</h2></div>
        <?php if (!$admins): ?><p class="p-6 text-sm opacity-70">No registration admins have been created.</p><?php else: ?>
        <div class="overflow-x-auto"><table class="w-full text-sm text-left"><thead class="bg-slate-100 dark:bg-white/5 text-xs uppercase"><tr><th class="p-4">Email</th><th class="p-4">Access</th><th class="p-4">Action</th></tr></thead><tbody>
        <?php foreach ($admins as $admin): ?><tr class="border-t border-slate-200 dark:border-white/10"><td class="p-4 font-semibold"><?= htmlspecialchars($admin['email'], ENT_QUOTES, 'UTF-8') ?></td><td class="p-4">Attendee management only</td><td class="p-4"><form method="post" onsubmit="return confirm('Remove this admin account?');"><input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['admin_users_csrf'], ENT_QUOTES, 'UTF-8') ?>"><input type="hidden" name="action" value="delete_admin"><input type="hidden" name="id" value="<?= (int)$admin['id'] ?>"><button class="rounded-lg border border-red-400 text-red-600 dark:text-red-300 px-3 py-2 text-xs font-bold">Remove</button></form></td></tr><?php endforeach; ?>
        </tbody></table></div><?php endif; ?>
    </section>
</main>
<?php require_once __DIR__ . '/includes/footer.php'; ?>