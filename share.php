<?php
/**
 * Shared GST files for the auditor (no sign-in): share.php?t=<secret> shows what it is, &go=1 downloads it.
 * Links are made from the top-bar Exports panel, last EXPORT_SHARE_DAYS days, and can be stopped there at any time.
 * The landing page keeps chat apps' link previews from downloading the file.
 */
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/exports.php';
header('X-Robots-Tag: noindex, nofollow');
header('Referrer-Policy: no-referrer');
header('Cache-Control: private, no-store');

$t = (string) ($_GET['t'] ?? '');
$s = export_share_find($t);
$f = $s ? export_share_file($s) : '';
if ($s && is_file($f) && ($_GET['go'] ?? '') === '1') {
    export_share_count($s);
    header('Content-Type: ' . export_mime($s['name']));
    header('Content-Length: ' . filesize($f));
    header('Content-Disposition: attachment; filename="' . $s['name'] . '"');
    header('X-Content-Type-Options: nosniff');
    readfile($f);
    exit;
}
if (!$s || !is_file($f)) http_response_code(404);
?><!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title><?= $s ? e($s['title']) : 'Link not available' ?></title>
<style>
  :root { --bg:#f3f5f9; --card:#fff; --ink:#1f2937; --muted:#6b7280; --line:#e5e7eb; --btn:#dc2626; }
  @media (prefers-color-scheme: dark) { :root { --bg:#111827; --card:#1f2937; --ink:#f3f4f6; --muted:#9ca3af; --line:#374151; } }
  body { margin:0; min-height:100vh; display:flex; align-items:center; justify-content:center; background:var(--bg); color:var(--ink);
         font:15px/1.5 system-ui, -apple-system, "Segoe UI", Roboto, sans-serif; padding:16px; box-sizing:border-box; }
  .card { background:var(--card); border:1px solid var(--line); border-radius:14px; padding:28px; max-width:420px; width:100%; box-shadow:0 8px 30px rgba(0,0,0,.06); }
  h1 { font-size:1.15rem; margin:0 0 4px; } .muted { color:var(--muted); font-size:.9rem; }
  .btn { display:block; text-align:center; margin-top:20px; background:var(--btn); color:#fff; text-decoration:none; padding:12px; border-radius:10px; font-weight:600; }
  dl { display:grid; grid-template-columns:auto 1fr; gap:6px 14px; margin:18px 0 0; font-size:.9rem; } dt { color:var(--muted); } dd { margin:0; word-break:break-all; }
</style></head><body><div class="card">
<?php if ($s && is_file($f)): ?>
  <div class="muted"><?= e(company_name()) ?></div>
  <h1><?= e($s['title']) ?></h1>
  <dl><dt>File</dt><dd><?= e($s['name']) ?></dd>
      <dt>Size</dt><dd><?= number_format($s['size'] / 1048576, 1) ?> MB</dd>
      <dt>Link valid till</dt><dd><?= date('d M Y', $s['expires']) ?></dd></dl>
  <a class="btn" href="?t=<?= e($t) ?>&amp;go=1">Download</a>
<?php else: ?>
  <h1>This link is not available</h1>
  <p class="muted">It has expired or was stopped. Please ask for a new link.</p>
<?php endif; ?>
<?= vendor_credit_line() ?>
</div></body></html>
