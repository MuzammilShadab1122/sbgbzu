<?php
// CSV template download for the admin-only attendee ID import module.
require_once __DIR__ . '/includes/auth.php';
check_auth(true);
header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename="attendee-id-mapping-template.csv"');
header('X-Content-Type-Options: nosniff');
$out = fopen('php://output', 'w');
fputcsv($out, ['email', 'attendee_id']);
fputcsv($out, ['participant@example.com', 'SBG-CD-001']);
fclose($out);
exit;
