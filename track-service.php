<?php
/**
 * Where is my phone / my warranty claim? A link from the shop (email, WhatsApp) carries a key and opens the status at once. A typed code
 * needs the letters in a picture too, so codes cannot be tried by machine. Shows the status, the history, the reason of a declined job and
 * how to reach the shop; never a phone number, an email, photos or the name of a supplier. The same page is track-warranty.php.
 */
require_once __DIR__ . '/includes/service_page.php';
service_page_start();
header('Cache-Control: private, no-store');

$war = service_kind() === 'warranty';
$typed = is_string($_POST['code'] ?? $_GET['code'] ?? '') ? trim(mb_substr((string) ($_POST['code'] ?? $_GET['code'] ?? ''), 0, 40)) : '';
$code = service_code_norm($typed);
$find = fn() => $code !== '' ? one("SELECT * FROM service_jobs WHERE track_code = ?", [$code]) : null;
$err = ''; $capErr = ''; $j = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!captcha_check((string) post('captcha_token'), (string) post('captcha'))) $capErr = 'These letters are not right. Please type the new ones.';
    elseif ($r = $find()) redirect(service_track_path($code, $r['kind']));
    else { http_response_code(404); $err = 'We could not find this code. Check the 8 letters and numbers and try again.'; }
} elseif ($code !== '' && is_string($_GET['k'] ?? null) && hash_equals(service_link_key($code), $_GET['k'])) $j = $find();
if (get('s') !== '') { header('Content-Type: text/plain'); exit($j ? $j['status'] . '.' . (int) scalar("SELECT MAX(id) FROM service_job_events WHERE job_id = ?", [$j['id']]) : ''); }   // the open page asks whether something changed

if (!$j) {
    service_page_top(service_w('track_h'), 'Enter your tracking code to see the status.', 'track', $typed === ''); ?>
  <section class="svc-find">
    <div class="svc-anim" aria-hidden="true"><?= service_art('find', $war) ?></div>
    <h1><?= service_w('track_h') ?></h1>
    <p class="svc-lead">Enter the tracking code from your email or from the shop.</p>
    <form class="form-card svc-code" method="post" action="<?= url(service_track_page()) ?>">
      <div class="field"><label for="code">Tracking code</label>
        <input id="code" name="code" value="<?= e($typed) ?>" placeholder="ABCD-2345" maxlength="9" required autocomplete="off" autocapitalize="characters" spellcheck="false" translate="no" <?= $err !== '' ? 'aria-invalid="true" aria-describedby="codeErr"' : ($typed === '' ? 'autofocus' : '') ?>></div>
      <?php if ($err !== ''): ?><p class="svc-err" id="codeErr" role="alert"><i class="bi bi-exclamation-circle"></i> <?= $err ?></p><?php endif; ?>
      <?= captcha_html($capErr, 'field') ?>
      <button class="btn btn-p" type="submit"><i class="bi bi-search"></i>Show the status</button>
    </form>
    <p class="svc-alt"><?= count(service_kinds()) > 1 ? 'Is something wrong?' : ($war ? 'Is something wrong with a product?' : 'Need a repair?') ?> <?php foreach (service_kinds() as $i => $k): ?><?= $i ? ' · ' : '' ?><a href="<?= url(service_request_page($k)) ?>"><?= service_w('request', $k) ?></a><?php endforeach; ?></p>
  </section>
  <script>
  (function () { var c = document.getElementById('code'); c.addEventListener('input', function () { var v = c.value.toUpperCase().replace(/[^A-Z0-9]/g, '').slice(0, 8); c.value = v.length > 4 ? v.slice(0, 4) + '-' + v.slice(4) : v; }); })();
  </script>
<?php service_page_end(); exit;
}

$war = $j['kind'] === 'warranty';
[$title, $text] = service_words($j);
$st = $j['status']; $events = service_events((int) $j['id']);
$no = $st === 'declined';
$been = array_column($events, 'status');
$S = service_w('steps', $j['kind']);
if (in_array('sent', $been, true)) { if (!array_intersect(['repairing', 'waiting'], $been)) unset($S['repairing']); $S['sent'] = ['At the company', 'bi-truck']; }
// the way of a phone or a product: a request from the website has one step more; "waiting" is a part of the repair
$steps = ($j['source'] === 'web' ? ['requested' => ['Requested', 'bi-send']] : []) + $S + ['ready' => ['Ready', 'bi-check2-circle'], 'delivered' => ['Handed over', 'bi-bag-check']];
$at = ['waiting' => isset($steps['sent']) ? 'sent' : 'repairing', 'repairing' => isset($steps['sent']) ? 'sent' : 'repairing', 'back' => 'sent'][$st] ?? $st;   // work after the company's answer does not go a step back
if ($no) {   // as far as it came, then declined
    $steps = array_filter($steps, fn($k) => in_array($k, $been, true) || ($k === 'repairing' && in_array('waiting', $been, true)), ARRAY_FILTER_USE_KEY);
    unset($steps['ready'], $steps['delivered']);
    $steps['declined'] = [$j['reason'] === 'cancelled' ? 'Cancelled' : 'Declined', 'bi-x-lg'];
}
$pos = (int) array_search($at, array_keys($steps), true);
$pct = count($steps) > 1 ? $pos / (count($steps) - 1) * 100 : 100;
$first = strtok((string) $j['cust_name'], ' ');
service_page_top($title, $war ? 'The status of your warranty claim.' : 'The status of your phone service.', 'track', false); ?>
<?php if (get('new') !== ''): ?>
  <div class="svc-saved" role="status"><i class="bi bi-check-circle-fill"></i><div><strong>Your request was sent.</strong> Please save your tracking code: <b translate="no"><?= e(service_code_show($j['track_code'])) ?></b>. We will email you when the shop accepts your request.
    <?php if (get('w') !== ''): ?><br>Some of your files could not be added. You can show them at the shop.<?php endif; ?></div></div>
<?php endif; ?>
<section class="svc-now is-<?= $st ?>">
  <div class="svc-anim" aria-hidden="true"><?= service_art($st, $war) ?></div>
  <div>
    <p class="svc-hi">Hello <span translate="no"><?= e($first) ?></span>, this is the status of your <span translate="no"><?= e(service_device($j)) ?></span></p>
    <h1><?= e($title) ?></h1>
    <p class="svc-lead"><?= e($text) ?></p>
    <?php if ($no && $j['reason'] !== 'cancelled'): [$r, $own] = service_reason($j); ?><div class="svc-why"><small>Reason</small><strong><?= e($r) ?></strong><?= $own !== '' ? '<p>' . nl2br(e($own)) . '</p>' : '' ?></div>
    <?php elseif ($no && trim((string) $j['reason_note']) !== ''): ?><div class="svc-why"><small>Note from the shop</small><p><?= nl2br(e($j['reason_note'])) ?></p></div><?php endif; ?>
  </div>
</section>
<ol class="svc-steps<?= $no ? ' no' : '' ?>" style="--n:<?= count($steps) ?>;--done:<?= round($pct, 2) ?>%;--part:<?= round($pct / 100, 4) ?>">
  <?php $i = 0; foreach ($steps as $k => [$l, $ic]): $c = $i < $pos ? 'done' : ($i === $pos ? 'now' : ''); ?>
  <li class="<?= $c ?>" style="--i:<?= $i ?>"<?= $c === 'now' ? ' aria-current="step"' : '' ?>><span class="dot"><i class="bi <?= $c === 'done' ? 'bi-check-lg' : $ic ?>"></i></span><b><?= e($l) ?></b></li>
  <?php $i++; endforeach; ?>
</ol>
<div class="svc-cols">
  <div>
    <section class="form-card">
      <h2><?= $war ? 'Your claim' : 'Your service' ?></h2>
      <dl class="svc-facts"><?php foreach (service_facts($j) as $k => $v): ?><div><dt><?= e($k) ?></dt><dd translate="no"><?= e($v) ?></dd></div><?php endforeach; ?></dl>
    </section>
    <section class="form-card">
      <h2>History</h2>
      <ul class="svc-log"><?php $n = 0; foreach (array_reverse($events) as $ev): ?>
        <li class="is-<?= $ev['status'] ?>" style="--i:<?= $n++ ?>"><span class="dot"><i class="bi <?= service_status($ev['status'], $j['kind'])[1] ?>"></i></span><div><strong><?= e($ev['status'] === 'declined' ? service_words(['status' => 'declined'] + $j)[0] : service_status($ev['status'], $j['kind'])[3]) ?></strong>
          <time datetime="<?= date('c', strtotime($ev['created_at'])) ?>"><?= date('d M Y, h:i A', strtotime($ev['created_at'])) ?></time><?= $ev['note'] ? '<p translate="no">' . nl2br(e($ev['note'])) . '</p>' : '' ?></div></li>
      <?php endforeach; ?></ul>
    </section>
  </div>
  <?= service_shop_card() ?>
</div>
<p class="svc-alt"><a href="<?= url(service_track_page()) ?>"><?= $war ? 'Track another claim' : 'Track another phone' ?></a></p>
<script>
(function () {   // the page follows the shop: a new status shows without a reload by hand
  var u = <?= json_encode(url(service_track_path($code, $j['kind'])) . '&s=1', JSON_UNESCAPED_SLASHES | JSON_HEX_TAG) ?>, was = <?= json_encode($st . '.' . (int) end($events)['id']) ?>;
  setInterval(function () {
    if (document.hidden) return;
    fetch(u, { cache: 'no-store' }).then(function (r) { return r.ok ? r.text() : was; }).then(function (t) { if (/^[a-z]+\.\d+$/.test(t) && t !== was) location.replace(<?= json_encode(url(service_track_path($code, $j['kind'])), JSON_UNESCAPED_SLASHES | JSON_HEX_TAG) ?>); }).catch(function () {});
  }, 45000);
})();
</script>
<?php service_page_end();

/** The moving picture of a status: a phone (or a box, under warranty), and what happens to it. Colours follow the website's theme. */
function service_art(string $st, bool $box = false): string
{
    $mark = [
        'find' => '<g class="a-find"><circle cx="104" cy="92" r="26"/><path d="M123 111l20 20"/></g>',
        'requested' => '<g class="a-wait"><circle cx="110" cy="100" r="5"/><circle cx="128" cy="100" r="5"/><circle cx="92" cy="100" r="5"/></g>',
        'received' => '<path class="a-draw" d="M92 101l13 13 25-28"/>',
        'repairing' => '<path class="a-gear" d="' . site_gear_path(110, 100, 27, 20, 9) . '"/><circle class="a-hole" cx="110" cy="100" r="8"/>',
        'waiting' => '<g class="a-glass"><path d="M96 78h28M96 122h28M99 78c0 13 11 16 11 22s-11 9-11 22M121 78c0 13-11 16-11 22s11 9 11 22"/></g>',
        'sent' => '<g class="a-road"><path d="M84 84h30v28H84zM114 93h12l9 10v9h-21z"/><circle cx="95" cy="114" r="5"/><circle cx="124" cy="114" r="5"/></g>',
        'back' => '<path class="a-draw" d="M128 112H98a12 12 0 0 1 0-24h28M116 78l11 10-11 10"/>',
        'ready' => '<path class="a-draw" d="M92 101l13 13 25-28"/>',
        'delivered' => '<path class="a-draw" d="M92 101l13 13 25-28"/>',
        'declined' => '<path class="a-draw" d="M97 87l26 26M123 87l-26 26"/>',
    ][$st] ?? '';
    return '<svg viewBox="0 0 220 200" class="a-' . e($st) . '"><circle class="a-halo" cx="110" cy="100" r="88"/><circle class="a-ring" cx="110" cy="100" r="88"/>'
        . ($box ? '<g class="a-phone"><path class="a-body" d="M52 62 66 40h88l14 22v92a8 8 0 0 1-8 8H60a8 8 0 0 1-8-8z"/><path class="a-line" d="M52 62h116M110 40v22"/><rect class="a-screen" x="62" y="70" width="96" height="78" rx="7"/>' . $mark . '</g></svg>'
        : '<g class="a-phone"><rect class="a-body" x="66" y="22" width="88" height="156" rx="16"/><rect class="a-screen" x="73" y="34" width="74" height="126" rx="7"/><path class="a-line" d="M102 169h16"/>' . $mark . '</g></svg>');
}
