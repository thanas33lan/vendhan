<?php
// Background exports for the top-bar "Exports" panel (includes/exports.php).
//   GET  ?a=list                                   this user's exports and shared links
//   POST a=start  kind=gst_bills|gst_zip month=YYYY-MM skip=invoice:12,day_bill:5
//   POST a=step   id=…                             do a little more work, return progress
//   GET  ?a=download&id=…                           the finished file (attachment)
//   POST a=delete id=… | a=clear                   remove one / all of this user's exports
//   POST a=share  id=…                             secret link for the auditor (share.php), valid 7 days
//   POST a=unshare hash=…                          stop a shared link
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/exports.php';
$U = require_login();
party_guard_shop_wide();   // V047: shop-wide exports
check_csrf();
$uid = (int) $U['id'];
$a = (string) ($_POST['a'] ?? get('a'));
$out = fn(array $x) => exit(json_encode($x + ['ok' => true]));
$gstPerm = fn() => ($p = page_perm('admin/reports/gst_export.php')) ? need($p) : null;   // same privilege as the GST downloads
header('Content-Type: application/json');
header('Cache-Control: private, no-store');
@set_time_limit(120);

try {
    if ($a === 'download') {
        $j = export_get((string) get('id'), $uid);
        $f = $j && $j['status'] === 'ready' ? export_dir($j['id']) . '/result' : '';
        if (!$f || !is_file($f)) { http_response_code(404); header('Content-Type: text/plain'); exit('This export is no longer available — make it again.'); }
        $j['downloaded'] = true;
        export_save($j);
        header('Content-Type: ' . export_mime($j['name']));
        header('Content-Length: ' . filesize($f));
        header('Content-Disposition: attachment; filename="' . $j['name'] . '"');
        header('X-Content-Type-Options: nosniff');
        readfile($f);
        exit;
    }
    if ($a === 'list') {
        $out(['jobs' => array_map('export_public', export_list($uid)), 'shares' => array_map('export_share_public', export_shares($uid))]);
    }
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') throw new RuntimeException('Unknown request.');

    if ($a === 'start') {
        $gstPerm();
        $M = gst_month((string) post('month'));
        $skip = array_values(array_filter(explode(',', (string) post('skip')), fn($k) => preg_match('/^(invoice|day_bill):\d+$/', $k)));
        $job = match (post('kind')) {
            'gst_bills' => export_start_gst_bills($uid, $M, $skip),
            'gst_zip'   => export_start_gst_zip($uid, $M, $skip, can('reports.gst') && can('reports.export')),
            default     => throw new RuntimeException('Unknown export.'),
        };
        $out(['job' => export_public($job)]);
    }
    if ($a === 'step') {
        $j = export_step((string) post('id'), $uid);
        if (!$j) throw new RuntimeException('This export is no longer available.');
        $out(['job' => export_public($j)]);
    }
    if ($a === 'delete') {
        if (export_get((string) post('id'), $uid)) export_delete((string) post('id'));
        $out([]);
    }
    if ($a === 'clear') {
        foreach (export_list($uid) as $j) export_delete($j['id']);
        $out([]);
    }
    if ($a === 'share') {
        $gstPerm();
        $out(['share' => export_share_public(export_share((string) post('id'), $uid))]);
    }
    if ($a === 'unshare') {
        foreach (export_shares($uid) as $s) if (hash_equals($s['hash'], (string) post('hash'))) export_unshare($s['hash']);
        $out([]);
    }
    throw new RuntimeException('Unknown request.');
} catch (RuntimeException $e) {
    exit(json_encode(['ok' => false, 'error' => $e->getMessage()]));
} catch (Throwable $e) {
    error_log('Exports API: ' . $e->getMessage());
    exit(json_encode(['ok' => false, 'error' => 'Something went wrong — please try again.']));
}
