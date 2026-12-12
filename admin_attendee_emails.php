<?php
// Admin-only attendee ID import and email preparation. Sending is disabled until SMTP is configured.
require_once __DIR__ . '/includes/auth.php';
check_admin_access();
require_once __DIR__ . '/includes/db.php';

function esc($value) { return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8'); }

try {
    $column = $db->query("SHOW COLUMNS FROM attendee_eligibility LIKE 'attendee_id'")->fetch();
    if (!$column) {
        $db->exec("ALTER TABLE attendee_eligibility ADD COLUMN attendee_id VARCHAR(100) NULL AFTER attendee_name");
    }
    $index = $db->query("SHOW INDEX FROM attendee_eligibility WHERE Key_name = 'uq_attendee_eligibility_attendee_id'")->fetch();
    if (!$index) {
        $db->exec("ALTER TABLE attendee_eligibility ADD UNIQUE KEY uq_attendee_eligibility_attendee_id (attendee_id)");
    }
    $db->exec("CREATE TABLE IF NOT EXISTS attendee_email_logs (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        campaign_key VARCHAR(100) NOT NULL,
        email VARCHAR(254) NOT NULL,
        attendee_id VARCHAR(100) NOT NULL,
        subject VARCHAR(255) NOT NULL,
        status ENUM('pending','sent','failed') NOT NULL DEFAULT 'pending',
        attempts INT UNSIGNED NOT NULL DEFAULT 0,
        last_error TEXT NULL,
        sent_at DATETIME NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY uq_attendee_email_campaign_recipient (campaign_key,email),
        KEY idx_attendee_email_status (status)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
} catch (Throwable $ex) {
    error_log('Attendee email module setup: '.$ex->getMessage());
    http_response_code(500);
    exit('The attendee email module could not initialize. Please check the server error log.');
}

if (session_status() !== PHP_SESSION_ACTIVE) session_start();
if (empty($_SESSION['attendee_email_csrf'])) $_SESSION['attendee_email_csrf'] = bin2hex(random_bytes(32));
$csrf = $_SESSION['attendee_email_csrf'];
$notice = '';
$error = '';
$rows = $_SESSION['attendee_email_preview'] ?? [];
$stats = $_SESSION['attendee_email_stats'] ?? [];

function csrf_ok($token) {
    return isset($_SESSION['attendee_email_csrf']) && is_string($token)
        && hash_equals($_SESSION['attendee_email_csrf'], $token);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_ok($_POST['csrf_token'] ?? '')) {
        $error = 'Session expired. Refresh the page and try again.';
    } elseif (($_POST['action'] ?? '') === 'preview') {
        unset($_SESSION['attendee_email_preview'], $_SESSION['attendee_email_stats']);
        $rows = []; $stats = [];
        if (!isset($_FILES['mapping_csv']) || $_FILES['mapping_csv']['error'] !== UPLOAD_ERR_OK) {
            $error = 'Choose a valid CSV file.';
        } elseif ($_FILES['mapping_csv']['size'] > 2097152) {
            $error = 'CSV file must be 2 MB or smaller.';
        } elseif (strtolower(pathinfo($_FILES['mapping_csv']['name'], PATHINFO_EXTENSION)) !== 'csv') {
            $error = 'Only CSV files are supported. Save your Excel sheet as CSV first.';
        } else {
            $fh = fopen($_FILES['mapping_csv']['tmp_name'], 'r');
            $header = $fh ? fgetcsv($fh) : false;
            $header = is_array($header) ? array_map(fn($v) => strtolower(trim((string)$v)), $header) : [];
            $emailCol = array_search('email', $header, true);
            $idCol = array_search('attendee_id', $header, true);
            if ($emailCol === false || $idCol === false) {
                $error = 'CSV must contain these exact column headers: email, attendee_id.';
            } else {
                $seenEmails = []; $seenIds = []; $line = 1;
                while (($data = fgetcsv($fh)) !== false) {
                    $line++;
                    $email = strtolower(trim((string)($data[$emailCol] ?? '')));
                    $attendeeId = trim((string)($data[$idCol] ?? ''));
                    if ($email === '' && $attendeeId === '') continue;
                    $r = ['line'=>$line,'email'=>$email,'attendee_id'=>$attendeeId,'status'=>'ready','detail'=>''];
                    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 254) {
                        $r['status']='invalid'; $r['detail']='Invalid email address';
                    } elseif ($attendeeId === '' || strlen($attendeeId) > 100) {
                        $r['status']='invalid'; $r['detail']='Missing or overlong attendee ID';
                    } elseif (isset($seenEmails[$email]) || isset($seenIds[$attendeeId])) {
                        $r['status']='duplicate'; $r['detail']='Duplicate email or attendee ID in this file';
                    } else {
                        $seenEmails[$email]=true; $seenIds[$attendeeId]=true;
                    }
                    $rows[]=$r;
                    if (count($rows)>5000) { $error='Maximum 5,000 rows per import. Split the file.'; $rows=[]; break; }
                }
            }
            if ($fh) fclose($fh);
            if ($error === '' && !$rows) $error='No attendee rows found in the CSV.';
            if ($error === '' && $rows) {
                $verified = $db->query("SELECT LOWER(email) email, attendee_id FROM attendee_eligibility WHERE status='verified'")->fetchAll(PDO::FETCH_ASSOC);
                $verifiedMap=[]; foreach($verified as $v) $verifiedMap[$v['email']]=$v['attendee_id'];
                $assigned = $db->query("SELECT attendee_id FROM attendee_eligibility WHERE attendee_id IS NOT NULL AND attendee_id<>''")->fetchAll(PDO::FETCH_COLUMN);
                $assignedSet=array_fill_keys($assigned,true);
                foreach($rows as &$r) {
                    if ($r['status'] !== 'ready') continue;
                    if (!array_key_exists($r['email'],$verifiedMap)) {
                        $r['status']='unmatched'; $r['detail']='Email is not marked verified';
                    } elseif (isset($assignedSet[$r['attendee_id']]) && $verifiedMap[$r['email']] !== $r['attendee_id']) {
                        $r['status']='conflict'; $r['detail']='Attendee ID is already assigned elsewhere';
                    } else {
                        $r['status']='matched'; $r['detail']='Verified email matched';
                    }
                }
                unset($r);
                $stats=[
                    'total'=>count($rows),
                    'matched'=>count(array_filter($rows,fn($r)=>$r['status']==='matched')),
                    'unmatched'=>count(array_filter($rows,fn($r)=>$r['status']==='unmatched')),
                    'invalid'=>count(array_filter($rows,fn($r)=>$r['status']==='invalid')),
                    'duplicates'=>count(array_filter($rows,fn($r)=>in_array($r['status'],['duplicate','conflict'],true)))
                ];
                $_SESSION['attendee_email_preview']=$rows;
                $_SESSION['attendee_email_stats']=$stats;
                $notice='Preview ready. Only rows marked Matched can be saved.';
            }
        }
    } elseif (($_POST['action'] ?? '') === 'save') {
        $rows=$_SESSION['attendee_email_preview'] ?? [];
        $ready=array_values(array_filter($rows,fn($r)=>$r['status']==='matched'));
        if (!$ready) {
            $error='No matched rows are available to save. Upload and validate a CSV first.';
        } else {
            try {
                $db->beginTransaction();
                $find=$db->prepare("SELECT id FROM attendee_eligibility WHERE LOWER(email)=? AND status='verified' FOR UPDATE");
                $collision=$db->prepare("SELECT id FROM attendee_eligibility WHERE attendee_id=? AND LOWER(email)<>? LIMIT 1");
                $update=$db->prepare("UPDATE attendee_eligibility SET attendee_id=? WHERE id=?");
                $saved=0;
                foreach($ready as $r) {
                    $find->execute([$r['email']]); $id=$find->fetchColumn();
                    if (!$id) continue;
                    $collision->execute([$r['attendee_id'],$r['email']]);
                    if ($collision->fetchColumn()) continue;
                    $update->execute([$r['attendee_id'],$id]); $saved += $update->rowCount();
                }
                $db->commit();
                unset($_SESSION['attendee_email_preview'],$_SESSION['attendee_email_stats']);
                $rows=[]; $stats=[];
                $notice=$saved.' attendee ID mapping(s) saved. No emails were sent.';
            } catch(Throwable $ex) {
                if($db->inTransaction()) $db->rollBack();
                error_log('Attendee ID import save: '.$ex->getMessage());
                $error='Unable to save mappings. Check the file and try again.';
            }
        }
    } elseif (($_POST['action'] ?? '') === 'clear') {
        unset($_SESSION['attendee_email_preview'],$_SESSION['attendee_email_stats']);
        $rows=[]; $stats=[]; $notice='Preview cleared.';
    }
}

$counts=$db->query("SELECT COUNT(*) verified_total, SUM(attendee_id IS NOT NULL AND attendee_id<>'') assigned_total FROM attendee_eligibility WHERE status='verified'")->fetch(PDO::FETCH_ASSOC);
$logs=$db->query("SELECT email,attendee_id,status,attempts,sent_at FROM attendee_email_logs ORDER BY id DESC LIMIT 15")->fetchAll(PDO::FETCH_ASSOC);

$directorySearch = trim((string)($_GET['directory_search'] ?? ''));
$directoryPage = max(1, (int)($_GET['directory_page'] ?? 1));
$directoryPerPage = 50;
$directoryWhere = " WHERE status='verified'";
$directoryParams = [];
if ($directorySearch !== '') {
    $directoryWhere .= " AND (email LIKE ? OR attendee_id LIKE ?)";
    $term = '%' . $directorySearch . '%';
    $directoryParams = [$term, $term];
}
$countDirectory = $db->prepare("SELECT COUNT(*) FROM attendee_eligibility" . $directoryWhere);
$countDirectory->execute($directoryParams);
$directoryTotal = (int)$countDirectory->fetchColumn();
$directoryPages = max(1, (int)ceil($directoryTotal / $directoryPerPage));
$directoryPage = min($directoryPage, $directoryPages);
$directoryOffset = ($directoryPage - 1) * $directoryPerPage;
$listDirectory = $db->prepare(
    "SELECT email, attendee_id, status, verified_at
     FROM attendee_eligibility" . $directoryWhere .
    " ORDER BY email ASC LIMIT " . (int)$directoryPerPage . " OFFSET " . (int)$directoryOffset
);
$listDirectory->execute($directoryParams);
$directoryRows = $listDirectory->fetchAll(PDO::FETCH_ASSOC);

$searchTerm = trim((string)($_GET['search_term'] ?? $_GET['search_email'] ?? ''));
$searchResult = null;
$searchError = '';
if ($searchTerm !== '') {
    if (strlen($searchTerm) > 254 || (strpos($searchTerm, '@') !== false && !filter_var($searchTerm, FILTER_VALIDATE_EMAIL))) {
        $searchError = 'Enter a valid email address or attendee ID.';
    } else {
        if (strpos($searchTerm, '@') !== false) {
            $lookup = $db->prepare("SELECT email, status, attendee_id, verified_at FROM attendee_eligibility WHERE LOWER(email) = ? LIMIT 1");
            $lookup->execute([strtolower($searchTerm)]);
        } else {
            $lookup = $db->prepare("SELECT email, status, attendee_id, verified_at FROM attendee_eligibility WHERE attendee_id = ? LIMIT 1");
            $lookup->execute([$searchTerm]);
        }
        $searchResult = $lookup->fetch(PDO::FETCH_ASSOC) ?: false;
    }
}
?>
<!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Attendee ID Email Manager | AWS SBG BZU</title><script src="https://cdn.tailwindcss.com"></script></head>
<body class="min-h-screen bg-slate-950 text-slate-100"><main class="mx-auto max-w-7xl px-4 py-10 sm:px-6">
<header class="mb-8 flex flex-wrap items-center justify-between gap-4"><div><a href="admin.php" class="text-sm text-blue-300">← Back to Admin Panel</a><p class="mt-5 text-xs font-bold uppercase tracking-widest text-blue-300">AWS Student Community Day</p><h1 class="mt-2 text-3xl font-black">Attendee ID & Email Manager</h1><p class="mt-2 text-sm text-slate-400">Upload attendee IDs, validate verified registrations and prepare personalized emails.</p></div><div class="rounded-xl border border-amber-400/30 bg-amber-400/10 px-4 py-3 text-sm font-bold text-amber-200">SMTP not connected · Sending disabled</div></header>
<?php if($notice): ?><div class="mb-5 rounded-xl border border-emerald-500/30 bg-emerald-500/10 p-4 text-sm text-emerald-200"><?=esc($notice)?></div><?php endif; ?>
<?php if($error): ?><div class="mb-5 rounded-xl border border-red-500/30 bg-red-500/10 p-4 text-sm text-red-200"><?=esc($error)?></div><?php endif; ?>
<section class="mb-8 rounded-2xl border border-white/10 bg-white/5 p-6">
<h2 class="text-xl font-bold">Search attendee by email or ID</h2>
<p class="mt-2 text-sm text-slate-400">Enter either a registered email address or an exact attendee ID to view the registration details.</p>
<form method="get" class="mt-4 flex flex-col gap-3 sm:flex-row">
<input type="text" name="search_term" required maxlength="254" value="<?=esc($searchTerm)?>" placeholder="Enter attendee email or ID (e.g. 342)" class="min-w-0 flex-1 rounded-xl border border-white/10 bg-slate-900 p-3 text-sm">
<button class="rounded-xl bg-blue-600 px-5 py-3 font-bold">Search</button>
<?php if($searchTerm!==''): ?><a href="admin_attendee_emails.php" class="rounded-xl border border-white/20 px-5 py-3 text-center">Clear</a><?php endif; ?>
</form>
<?php if($searchError): ?>
<p class="mt-3 rounded-xl bg-red-500/10 p-3 text-sm font-semibold text-red-200"><?=esc($searchError)?></p>
<?php elseif($searchTerm!=='' && $searchResult===false): ?>
<div class="mt-4 rounded-xl border border-amber-400/30 bg-amber-400/10 p-4 text-sm text-amber-200"><b>No matching attendee found.</b><p class="mt-1">No registration matches the email address or attendee ID you entered.</p></div>
<?php elseif(is_array($searchResult)): ?>
<div class="mt-4 rounded-xl border border-emerald-500/30 bg-emerald-500/10 p-4 text-sm">
<p class="font-bold text-emerald-200">Email found in attendee database</p>
<div class="mt-3 grid gap-2 sm:grid-cols-2">
<p>Email: <b><?=esc($searchResult['email'])?></b></p>
<p>Registration status: <b><?=esc(ucfirst($searchResult['status']))?></b></p>
<p>Attendee ID: <b class="font-mono"><?=esc($searchResult['attendee_id'] ?: 'Not assigned')?></b></p>
<p>ID status: <b><?=!empty($searchResult['attendee_id'])?'Assigned':'Not assigned'?></b></p>
</div>
</div>
<?php endif; ?>
</section>
<section class="mb-8 grid gap-4 sm:grid-cols-3"><?php foreach(['Verified attendees'=>(int)($counts['verified_total']??0),'IDs assigned'=>(int)($counts['assigned_total']??0),'IDs remaining'=>max(0,(int)($counts['verified_total']??0)-(int)($counts['assigned_total']??0))] as $label=>$number): ?><div class="rounded-2xl border border-white/10 bg-white/5 p-5"><p class="text-xs uppercase text-slate-400"><?=esc($label)?></p><p class="mt-2 text-3xl font-black"><?=$number?></p></div><?php endforeach; ?></section>
<section class="mb-8 rounded-2xl border border-white/10 bg-white/5 p-6">
<h2 class="text-xl font-bold">Verified attendee email & ID directory</h2>
<p class="mt-2 text-sm text-slate-400">All verified registrations are listed here. Use search to find an email or attendee ID. Records without an assigned ID are clearly marked.</p>
<form method="get" class="mt-4 flex flex-col gap-3 sm:flex-row">
<input type="search" name="directory_search" value="<?=esc($directorySearch)?>" placeholder="Search email or attendee ID" class="min-w-0 flex-1 rounded-xl border border-white/10 bg-slate-900 p-3 text-sm">
<button class="rounded-xl bg-blue-600 px-5 py-3 font-bold">Search directory</button>
<?php if($directorySearch!==''): ?><a href="admin_attendee_emails.php" class="rounded-xl border border-white/20 px-5 py-3 text-center">Clear</a><?php endif; ?>
</form>
<div class="mt-4 flex flex-wrap items-center justify-between gap-2 text-sm text-slate-400">
<span><?=number_format($directoryTotal)?> verified record(s)</span>
<span>Page <?= (int)$directoryPage ?> of <?= (int)$directoryPages ?> · 50 per page</span>
</div>
<div class="mt-4 overflow-x-auto rounded-xl border border-white/10">
<table class="w-full min-w-[620px] text-left text-sm">
<thead class="bg-slate-900 text-xs uppercase text-slate-400"><tr><th class="p-3">#</th><th class="p-3">Email</th><th class="p-3">Attendee ID</th><th class="p-3">Status</th></tr></thead>
<tbody>
<?php if(!$directoryRows): ?><tr><td colspan="4" class="p-4 text-slate-500">No verified attendees found.</td></tr><?php endif; ?>
<?php foreach($directoryRows as $i=>$person): ?>
<tr class="border-t border-white/5">
<td class="p-3 text-slate-500"><?= (int)($directoryOffset+$i+1) ?></td>
<td class="p-3"><?=esc($person['email'])?></td>
<td class="p-3 font-mono font-bold"><?=esc($person['attendee_id'] ?: 'Not assigned')?></td>
<td class="p-3"><?php if(!empty($person['attendee_id'])): ?><span class="rounded-full bg-emerald-500/10 px-2 py-1 text-xs text-emerald-300">Assigned</span><?php else: ?><span class="rounded-full bg-amber-500/10 px-2 py-1 text-xs text-amber-200">Pending ID</span><?php endif; ?></td>
</tr>
<?php endforeach; ?>
</tbody></table></div>
<?php if($directoryPages>1): ?>
<div class="mt-4 flex flex-wrap items-center justify-between gap-3 text-sm">
<?php if($directoryPage>1): ?><a class="rounded-lg border border-white/20 px-4 py-2" href="?directory_search=<?=urlencode($directorySearch)?>&directory_page=<?=$directoryPage-1?>">← Previous</a><?php else: ?><span></span><?php endif; ?>
<?php if($directoryPage<$directoryPages): ?><a class="rounded-lg border border-white/20 px-4 py-2" href="?directory_search=<?=urlencode($directorySearch)?>&directory_page=<?=$directoryPage+1?>">Next →</a><?php endif; ?>
</div>
<?php endif; ?>
</section>
<section class="mb-8 rounded-2xl border border-white/10 bg-white/5 p-6"><h2 class="text-xl font-bold">1. Upload CSV mapping</h2><p class="mt-2 text-sm text-slate-400">Only addresses already marked <b>verified</b> on the website can receive an ID mapping.</p><div class="mt-4 rounded-xl bg-slate-900 p-4 text-sm"><b>Required headers:</b><code class="mt-2 block text-blue-300">email,attendee_id</code><a class="mt-3 inline-block text-blue-300 underline" href="admin_attendee_email_template.php">Download CSV template</a></div><form method="post" enctype="multipart/form-data" class="mt-5 flex flex-col gap-3 sm:flex-row sm:items-end"><input type="hidden" name="csrf_token" value="<?=esc($csrf)?>"><input type="hidden" name="action" value="preview"><label class="flex-1 text-sm">Choose CSV file<input class="mt-2 block w-full rounded-xl border border-white/10 bg-slate-900 p-3" type="file" name="mapping_csv" accept=".csv,text/csv" required></label><button class="rounded-xl bg-blue-600 px-5 py-3 font-bold">Validate & Preview</button></form></section>
<?php if($rows): ?><section class="mb-8 rounded-2xl border border-blue-400/30 bg-blue-400/5 p-6"><h2 class="text-xl font-bold">2. Review import</h2><div class="mt-4 grid grid-cols-2 gap-3 sm:grid-cols-5"><?php foreach(['total'=>'Rows','matched'=>'Ready','unmatched'=>'Not verified','invalid'=>'Invalid','duplicates'=>'Duplicate/conflict'] as $k=>$label): ?><div class="rounded-xl bg-slate-900 p-3"><p class="text-xs text-slate-400"><?=esc($label)?></p><p class="text-2xl font-black"><?= (int)($stats[$k]??0) ?></p></div><?php endforeach; ?></div><div class="mt-5 overflow-x-auto rounded-xl border border-white/10"><table class="w-full min-w-[650px] text-left text-sm"><thead class="bg-slate-900 text-xs uppercase text-slate-400"><tr><th class="p-3">Line</th><th class="p-3">Email</th><th class="p-3">Attendee ID</th><th class="p-3">Status</th><th class="p-3">Details</th></tr></thead><tbody><?php foreach($rows as $r): ?><tr class="border-t border-white/5"><td class="p-3"><?=$r['line']?></td><td class="p-3"><?=esc($r['email'])?></td><td class="p-3 font-mono"><?=esc($r['attendee_id'])?></td><td class="p-3"><?=esc(ucfirst($r['status']))?></td><td class="p-3 text-slate-400"><?=esc($r['detail'])?></td></tr><?php endforeach; ?></tbody></table></div><div class="mt-5 flex flex-wrap gap-3"><form method="post"><input type="hidden" name="csrf_token" value="<?=esc($csrf)?>"><input type="hidden" name="action" value="save"><button <?=empty($stats['matched'])?'disabled':''?> onclick="return confirm('Save only verified matched attendee IDs?')" class="rounded-xl bg-emerald-600 px-5 py-3 font-bold disabled:opacity-40">Save matched mappings</button></form><form method="post"><input type="hidden" name="csrf_token" value="<?=esc($csrf)?>"><input type="hidden" name="action" value="clear"><button class="rounded-xl border border-white/20 px-5 py-3">Clear preview</button></form></div></section><?php endif; ?>
<section class="mb-8 rounded-2xl border border-white/10 bg-white/5 p-6"><h2 class="text-xl font-bold">3. Email preview</h2><p class="mt-2 text-sm text-slate-400">Preview only. When enabled, each participant will receive a separate email.</p><div class="mt-4 rounded-xl bg-slate-900 p-5 text-sm leading-7"><p class="text-xs uppercase tracking-widest text-slate-500">Subject</p><p class="font-bold">AWS Student Community Day 2026 – Your Attendee ID & Important Instructions</p><hr class="my-4 border-white/10"><p>Dear Participant,</p><p>Your registration has been verified for AWS Student Community Day 2026.</p><p><b>Attendee ID:</b> <span class="font-mono text-blue-300">[ATTENDEE_ID]</span><br><b>Registered Email:</b> [EMAIL]</p><p>Please keep your attendee ID and digital or printed attendee card available at the registration desk. Entry is limited to verified participants. Please follow the event team's instructions at the venue.</p><p>Regards,<br>AWS Student Builder Group – BZU</p></div><button disabled class="mt-4 cursor-not-allowed rounded-xl bg-slate-700 px-5 py-3 font-bold text-slate-400">Send emails — disabled until official SMTP is configured</button></section>
<section class="rounded-2xl border border-white/10 bg-white/5 p-6"><h2 class="text-xl font-bold">4. Email activity log</h2><p class="mt-2 text-sm text-slate-400">Individual delivery results will appear here after SMTP is configured.</p><div class="mt-4 overflow-x-auto"><table class="w-full min-w-[600px] text-left text-sm"><thead class="text-xs uppercase text-slate-500"><tr><th class="p-3">Email</th><th class="p-3">Attendee ID</th><th class="p-3">Status</th><th class="p-3">Attempts</th><th class="p-3">Sent at</th></tr></thead><tbody><?php if(!$logs): ?><tr><td colspan="5" class="p-4 text-slate-500">No email activity yet. Sending is disabled.</td></tr><?php endif; ?><?php foreach($logs as $log): ?><tr class="border-t border-white/5"><td class="p-3"><?=esc($log['email'])?></td><td class="p-3 font-mono"><?=esc($log['attendee_id'])?></td><td class="p-3"><?=esc($log['status'])?></td><td class="p-3"><?=$log['attempts']?></td><td class="p-3"><?=esc($log['sent_at']??'—')?></td></tr><?php endforeach; ?></tbody></table></div></section>
<p class="mt-8 text-center text-xs text-slate-500">SMTP credentials will be stored in server environment variables, never in this page or GitHub.</p></main></body></html>
