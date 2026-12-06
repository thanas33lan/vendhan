<?php
/**
 * Approved app reviews (admin/licence/reviews.php) — public, no ids, no contact details.
 *   fetch() from the product websites (codewemedia.com strip, landing.php) → JSON:
 *     {"ok":true,"count":n,"average":4.6,"reviews":[{rating, comment, name, shop, city, date}]}
 *   opened in a browser (Accept: text/html) → a readable page of the same reviews. ?json=1 forces the JSON.
 */
define('LICENCE_NO_GUARD', true);
require_once __DIR__ . '/includes/owner_messages.php';
header('Access-Control-Allow-Origin: *');
header('Cache-Control: public, max-age=600');
header('Vary: Accept');
header('X-Robots-Tag: noindex');
try {
    $rows = licence_is_server() ? reviews_public(40) : [];
} catch (Throwable $e) {
    $rows = [];
}
$avg = $rows ? round(array_sum(array_column($rows, 'rating')) / count($rows), 1) : null;

$browser = !isset($_GET['json']) && str_contains((string) ($_SERVER['HTTP_ACCEPT'] ?? ''), 'text/html');
if (!$browser) {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['ok' => true, 'count' => count($rows), 'average' => $avg, 'reviews' => $rows], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
header('Content-Type: text/html; charset=utf-8');
$h = fn($s) => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
$stars = fn(int $n) => str_repeat('★', max(0, min(5, $n))) . '<span class="off">' . str_repeat('★', 5 - max(0, min(5, $n))) . '</span>';
?><!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex"><title>Billora reviews</title>
<style>
:root { --bg:#f3f5f9; --card:#fff; --text:#16181d; --muted:#667085; --line:#e6e9ef; --brand:#1d4ed8; --star:#f59e0b; }
@media (prefers-color-scheme: dark) { :root { --bg:#111214; --card:#1c1d21; --text:#efefef; --muted:#9ca3af; --line:#2c2e33; --brand:#60a5fa; } }
* { box-sizing:border-box; } body { margin:0; background:var(--bg); color:var(--text); font:16px/1.5 system-ui,-apple-system,"Segoe UI",Roboto,sans-serif; }
.wrap { max-width:960px; margin:0 auto; padding:32px 16px 48px; }
h1 { margin:0 0 4px; font-size:28px; } .sub { color:var(--muted); margin:0 0 24px; }
.big { color:var(--star); font-size:22px; letter-spacing:2px; } .off { color:var(--line); }
.grid { display:grid; grid-template-columns:repeat(auto-fill,minmax(260px,1fr)); gap:16px; }
.card { background:var(--card); border:1px solid var(--line); border-radius:14px; padding:18px; display:flex; flex-direction:column; gap:10px; }
.card .st { color:var(--star); letter-spacing:2px; } .card p { margin:0; flex:1; }
.who { font-size:14px; color:var(--muted); } .who b { color:var(--text); }
.empty { background:var(--card); border:1px dashed var(--line); border-radius:14px; padding:32px; text-align:center; color:var(--muted); }
a.btn { display:inline-block; margin-top:28px; background:var(--brand); color:#fff; text-decoration:none; padding:10px 18px; border-radius:10px; font-weight:600; }
</style></head><body><div class="wrap">
<h1>What shop owners say about Billora</h1>
<p class="sub"><?php if ($rows): ?><span class="big"><?= $stars((int) round($avg)) ?></span> <?= $h(number_format((float) $avg, 1)) ?> out of 5 · <?= count($rows) ?> review<?= count($rows) === 1 ? '' : 's' ?><?php else: ?>Reviews from the Billora app show here once they are approved.<?php endif; ?></p>
<?php if ($rows): ?><div class="grid">
<?php foreach ($rows as $r): ?>
  <div class="card"><div class="st"><?= $stars((int) $r['rating']) ?></div><p>“<?= nl2br($h($r['comment'])) ?>”</p>
    <div class="who"><b><?= $h($r['name'] ?: 'A Billora user') ?></b><?= $r['shop'] ? ' · ' . $h($r['shop']) : '' ?><?= $r['city'] ? ', ' . $h($r['city']) : '' ?><br><?= $h(date('d M Y', strtotime($r['date']))) ?></div></div>
<?php endforeach; ?>
</div><?php else: ?><div class="empty">No reviews yet.</div><?php endif; ?>
<a class="btn" href="https://billora.codewemedia.com/">About Billora</a>
</div></body></html>
