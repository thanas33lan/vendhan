<?php
/**
 * Mobile service jobs (V075), labels of customers / suppliers / phones, dues in the reminder form, statement without a text: everything only
 * with "Mobile phones: IMEI numbers" on. Runs the pages and the app's API on PHP's own server against a throwaway database (dropped at the end).
 *
 *   php tests/service_jobs.php            (--keep: sample data and a running server for a look in the browser)
 */
$testDb = 'vendhan_test_svc'; $port = 8987;
require __DIR__ . '/service_site.php';
$new = ['cust_name' => 'Meena', 'cust_phone' => '+91 91234 56789', 'cust_email' => 'Meena@Example.com', 'brand' => 'Samsung', 'model' => 'Galaxy A54', 'service_need' => 'Battery', 'staff_note' => 'SECRET-NOTE', 'comments' => 'Drains fast', 'estimate' => '1,200'];

echo "Without the IMEI switch (and warranty claims off): nothing of it\n";
$imei(false); save_setting('warranty_on', '0');
test('no pages, no menu, no actions, no labels', function () use ($cust) {
    eq(web('track-service.php')[0], 404); eq(web('service-request.php')[0], 404); eq(web('admin/party/label.php?kind=customer&id=' . $cust, null, 'owner')[1] !== '', true);
    $h = web('admin/customers/view.php?id=' . $cust, null, 'owner'); eq($h[0], 200); yes(!str_contains($h[1], 'admin/service/') && !str_contains($h[1], 'party/label.php'), 'customer page');
    yes(!str_contains(web('')[1], 'track-service'), 'shop home page');
    $me = app('me'); eq([$me['service'], $me['shop']['imei']], [null, false]);
    foreach (['svc_list', 'svc_save', 'label_find'] as $a) eq(app($a)['ok'], false, $a);
    yes(!isset(app('find', ['q' => 'ravi'])['jobs'])); yes(!array_filter(app('role', ['id' => 2])['modules'] ?? [], fn($m) => $m['label'] === 'Service and warranty'), 'roles');
    $t = app('tasks', ['lists' => 1]); yes(!isset($t['customers'][0]['balance']), 'dues in the reminder form'); eq($me['wa_msg']['statement']['on'], true, 'statement text stays on');
});

echo "With it\n";
$imei(true);
$JOB = 0; $CODE = '';
test('the app takes in a phone: number, code, one email; sent twice = one job', function () use ($good, $new, $mails, &$JOB, &$CODE) {
    $mails();
    $r = $good(app('svc_save', $new + ['uuid' => 'aaaa-bbbb-1'])); $JOB = $r['id']; $j = $r['job']; $CODE = $j['code'];
    eq([$j['no'], $j['status'], $j['phone'], $j['email'], $j['estimate'], $r['mailed']], ['SRV/' . fin_year() . '/0001', 'received', '9123456789', 'meena@example.com', 1200, true]);
    yes((bool) preg_match('/^[A-Z2-9]{4}-[A-Z2-9]{4}$/', $CODE), $CODE);
    eq($good(app('svc_save', $new + ['uuid' => 'aaaa-bbbb-1']))['id'], $JOB, 'twice'); eq((int) scalar("SELECT COUNT(*) FROM service_jobs"), 1);
    $m = $mails(); eq(count($m), 1, 'emails'); yes(str_contains($m[0], "To: meena@example.com\nSubject: We have received your Samsung Galaxy A54 | $CODE"), $m[0]);
    yes(str_contains($m[0], "track-service.php?code=$CODE&k=") && !str_contains($m[0], 'SECRET-NOTE'), 'link, no private note');
});
test('a wrong form is refused in words', function () use ($new) {
    foreach ([['cust_name' => ''], ['cust_phone' => '12'], ['cust_email' => 'x@'], ['model' => ''], ['service_need' => ''], ['imei' => '123456789012345'], ['promised_on' => '2026-02-31'], ['cust_phone' => '']] as $x) { $r = app('svc_save', $x + $new); eq($r['ok'], false, json_encode($x)); yes(strlen($r['error']) > 10); }
    eq((int) scalar("SELECT COUNT(*) FROM service_jobs"), 1);
});
test('repair started and waiting: no email; ready: one email, also after going back; handed over: none', function () use ($good, $mails, &$JOB) {
    $go = fn(string $to, string $from, array $x = []) => $good(app('svc_status', ['id' => $JOB, 'to' => $to, 'from' => $from] + $x));
    $go('repairing', 'received', ['note' => 'Opened the phone']); $go('waiting', 'repairing'); eq($mails(), []);
    eq($go('ready', 'waiting')['mailed'], true); $m = $mails(); eq(count($m), 1); yes(str_contains($m[0], 'is ready for collection'));
    $go('repairing', 'ready'); eq($go('ready', 'repairing')['mailed'], false); eq($mails(), [], 'ready again');
    $go('delivered', 'ready'); eq($mails(), []);
    $r = app('svc_status', ['id' => $JOB, 'to' => 'ready', 'from' => 'received']); eq($r['ok'], false); yes(str_contains($r['error'], 'in the meantime'));
    eq(app('svc_status', ['id' => $JOB, 'to' => 'requested', 'from' => 'delivered'])['ok'], false, 'never back to a request');
    $good(app('svc_status', ['id' => $JOB, 'to' => 'ready', 'from' => 'delivered'])); $good(app('svc_mail', ['id' => $JOB])); eq(count($mails()), 1, 'send again');
});
test('declined: a reason is needed; the customer reads it in the email and on the page', function () use ($good, $new, $mails) {
    $r = $good(app('svc_save', ['cust_name' => 'Arun <b>', 'cust_email' => 'arun@example.com'] + $new)); $mails(); $id = $r['id'];
    eq(app('svc_status', ['id' => $id, 'to' => 'declined'])['ok'], false); eq(app('svc_status', ['id' => $id, 'to' => 'declined', 'reason' => 'other'])['ok'], false, 'other needs words');
    $good(app('svc_status', ['id' => $id, 'to' => 'declined', 'reason' => 'no_part', 'note' => 'The display <i>is</i> not made any more']));
    $m = $mails(); eq(count($m), 1); yes(str_contains($m[0], 'Reason: The spare part is not available') && str_contains($m[0], 'Note from the shop: The display <i>is</i>') && str_contains($m[0], 'Please collect your phone'), $m[0]);
    [$s, $h] = web(track_link($id)); eq($s, 200); yes(str_contains($h, 'The spare part is not available') && str_contains($h, 'The display &lt;i&gt;is&lt;/i&gt;') && !str_contains($h, '<b>,'), 'page');
    [, , $html] = service_mail(one("SELECT * FROM service_jobs WHERE id = ?", [$id])); yes(str_contains($html, 'Arun &lt;b&gt;') && !str_contains($html, '<i>is</i>'), 'the email is escaped');
});
test('tracking page: a typed code needs the letters; status and history, nothing private; wrong codes', function () use (&$CODE, &$JOB, $captcha) {
    $l = track_link($JOB);
    foreach (["track-service.php?code=$CODE", "track-service.php?code=$CODE&k=", "track-service.php?code=$CODE&k=" . str_repeat('0', 20), "track-service.php?code=$CODE&k[]=x", 'track-service.php?code[]=x'] as $p) { [$s, $h] = web($p); eq($s, 200, $p); yes(str_contains($h, 'captcha_token') && !str_contains($h, 'Ready for collection'), "open without a key: $p"); }
    eq(web("track-service.php?code=$CODE&s=1")[1], '', 'the poll without a key');
    [$s, $h] = web('track-service.php', ['captcha' => 'WRONG'] + ['code' => $CODE] + $captcha()); yes(str_contains($h, 'letters are not right') && !str_contains($h, 'Meena'), 'wrong letters');
    [$s, $h] = web('track-service.php', ['captcha' => 'WRONG', 'code' => 'AAAA-AAAA'] + $captcha()); yes(!str_contains($h, 'could not find'), 'wrong letters say nothing about the code');
    [$s, $h, $to] = web('track-service.php', ['code' => strtolower(str_replace('-', ' ', $CODE))] + $captcha()); eq($s, 200); yes(str_ends_with($to, $l), $to);
    foreach (['Ready for collection', 'Opened the phone', 'Hello <span translate="no">Meena', '9876500000', 'noindex'] as $x) yes(str_contains($h, $x), "missing: $x");
    foreach (['9123456789', 'meena@example.com', 'SECRET-NOTE', 'Drains fast', 'Owner'] as $x) yes(!str_contains($h, $x), "shows $x");
    foreach (['AAAA-AAAA', "' OR 1=1", '<script>', '0000-1111'] as $c) { [$s, $h] = web('track-service.php', ['code' => $c] + $captcha()); eq($s, 404, $c); yes(str_contains($h, 'could not find') && !str_contains($h, 'value="<script>')); }
    eq(web('track-service.php')[0], 200); yes((bool) preg_match('/^ready\.\d+$/', web("$l&s=1")[1]));
});
$ask = ['cust_name' => 'Web Person', 'cust_phone' => '9876543210', 'cust_email' => 'web@example.com', 'brand' => 'Vivo', 'model' => 'V20', 'service_need' => 'Screen / display', 'comments' => 'Broken glass', 'website' => ''];
$WEB = null;
test('a request on the website: photo and video, no email yet, the admin is told, customer found by phone', function () use ($ask, $captcha, $mails, $pic, $mp4, $cust, &$WEB) {
    $u = bin2hex(random_bytes(16)); $p = $ask + $captcha() + ['uuid' => $u, 'files[0]' => new CURLFile($pic('a.jpg')), 'files[1]' => new CURLFile($mp4('v.mp4'), 'video/mp4', 'v.mp4')];
    [$s, $h, $to] = web('service-request.php', $p); eq($s, 200); yes(str_contains($to, 'track-service.php?code=') && str_contains($h, 'Your request was sent'), $to . substr(strip_tags($h), 0, 900));
    $WEB = one("SELECT * FROM service_jobs WHERE source = 'web'"); eq([$WEB['status'], (int) $WEB['customer_id'], $WEB['received_at']], ['requested', $cust, null]); eq($mails(), []);
    eq(array_column(service_files((int) $WEB['id']), 'kind'), ['photo', 'video']); yes(str_contains((string) scalar("SELECT title FROM app_messages ORDER BY id DESC LIMIT 1"), 'New service request'));
    web('service-request.php', $p); eq((int) scalar("SELECT COUNT(*) FROM service_jobs WHERE source = 'web'"), 1, 'sent twice');
});
test('its files: only for the shop, the video in parts', function () use (&$WEB, $mp4, $good) {
    [$ph, $vi] = array_map('intval', array_column(service_files((int) $WEB['id']), 'id')); $u = "admin/service/file.php?id={$WEB['id']}&f=";
    yes(!str_contains((string) web($u . $vi)[1], 'ftyp'), 'a visitor'); eq(substr(web($u . $ph, null, 'owner')[1], 0, 2), "\xFF\xD8");
    $r = web($u . $vi, null, 'owner', ['Range: bytes=4-11']); eq([$r[0], $r[1]], [206, 'ftypmp42']); eq(web("admin/service/file.php?id=1&f=$vi", null, 'owner')[0], 404, 'another job');
    $l = $good(app('svc_photo', ['id' => $WEB['id'], 'file_id' => $vi]))['url']; eq(strlen(web($l)[1]), 5024 + 0, 'signed link'); eq(web(str_replace("id=$vi", "id=$ph", $l))[0], 403, 'the link is for one file');
});
test('refused: wrong letters, missing email, a robot, a wrong file, too big', function () use ($ask, $captcha, $tmp, $mp4) {
    $n = fn() => (int) scalar("SELECT COUNT(*) FROM service_jobs"); $was = $n();
    $u = fn() => ['uuid' => bin2hex(random_bytes(16))];
    yes(str_contains(web('service-request.php', ['captcha' => 'WRONG'] + $ask + $captcha() + $u())[1], 'letters'));
    web('service-request.php', ['cust_email' => ''] + $ask + $captcha() + $u()); web('service-request.php', ['website' => 'http://spam'] + $ask + $captcha() + $u()); eq($n(), $was);
    [, $h] = web('service-request.php', ['f' => str_repeat('x', 13 * 1048576)] + $ask); yes(str_contains($h, 'too big to send')); eq($n(), $was);
    file_put_contents("$tmp/x.php", '<?php echo 1;'); [, , $to] = web('service-request.php', $ask + $captcha() + $u() + ['files[0]' => new CURLFile("$tmp/x.php", 'image/jpeg', 'x.jpg'), 'files[1]' => new CURLFile($mp4('big.mp4', 7 * 1048576), 'video/mp4', 'big.mp4')]);
    yes(str_contains($to, 'w=1'), 'told'); eq($n(), $was + 1); eq(service_files((int) scalar("SELECT MAX(id) FROM service_jobs")), []);
});
test('not more than SERVICE_WEB_PER_HOUR from one address', function () use ($ask, $captcha) {
    for ($i = 0; $i < SERVICE_WEB_PER_HOUR + 2; $i++) $h = web('service-request.php', $ask + $captcha() + ['uuid' => bin2hex(random_bytes(16))])[1];
    eq((int) scalar("SELECT COUNT(*) FROM service_jobs WHERE source = 'web'"), SERVICE_WEB_PER_HOUR); yes(str_contains($h, 'Many requests'));
});
test('website: list, new, status, decline, label, edit pages', function () use (&$WEB, $mails, $new, $cust, $sup) {
    foreach (['admin/service/index.php', 'admin/service/index.php?f=requested', 'admin/service/index.php?q=galaxy', 'admin/service/edit.php', "admin/service/edit.php?id={$WEB['id']}", "admin/service/edit.php?customer_id=$cust",
        "admin/service/view.php?id={$WEB['id']}", "admin/party/label.php?kind=job&id={$WEB['id']}", "admin/party/label.php?kind=supplier&id=$sup", 'admin/settings/roles.php'] as $p) {
        [$s, $h] = web($p, null, 'owner'); eq($s, 200, $p); yes(!preg_match('/(Warning|Fatal error|Deprecated|Notice)<\/b>|Uncaught/', $h), "$p shows an error"); }
    yes(str_contains(web('admin/customers/view.php?id=' . $cust, null, 'owner')[1], 'party/label.php?kind=customer'));
    [, $h] = web("admin/service/view.php?id={$WEB['id']}", ['action' => 'status', 'to' => 'received', 'from' => 'requested'], 'owner'); yes(str_contains($h, 'told by email')); $m = $mails(); eq(count($m), 1); yes(str_contains($m[0], 'We have received your Vivo V20'));
    [, $h, $to] = web('admin/service/edit.php', ['customer_id' => '', 'uuid' => 'webnew-12345'] + $new, 'owner'); yes(str_contains($to, 'view.php?id='), $to); $mails();
    $l = web("admin/party/label.php?kind=customer&id=$cust", ['layout' => 'a4-24', 'n' => 3, 'name' => 1, 'p[0]' => 'phone'], 'owner')[1]; yes(substr_count($l, 'class="lbl"') === 3 && str_contains($l, 'Ravi Kumar') && str_contains($l, 'CUS-' . sprintf('%04d', $cust)), 'label');
    yes(str_contains(web('')[1], 'track-service'), 'link on the shop home page');
});
test('labels: made and found again by scan and by search', function () use ($good, $cust, $sup, &$JOB, &$CODE) {
    foreach ([['customer', $cust, party_label_code('customer', $cust)], ['supplier', $sup, party_label_code('supplier', $sup)], ['job', $JOB, str_replace('-', '', $CODE)]] as [$k, $id, $c]) {
        eq($good(app('label_info', ['kind' => $k, 'id' => $id]))['code'], $c); eq($good(app('label_find', ['code' => $c]))['found'], ['kind' => $k, 'id' => $id]);
        $f = $good(app('find', ['q' => $c])); eq((int) $f[$k . 's'][0]['id'], $id, "search $c");
    }
    eq(app('label_find', ['code' => "https://x.in/track-service?code=$CODE"])['found']['id'], $JOB); eq(app('label_find', ['code' => '8901234567890'])['found'], null); eq(app('label_find', ['code' => 'CUS-9999'])['found'], null);
    eq($good(app('find', ['q' => 'galaxy']))['jobs'][0]['name'] !== '', true);
});
test('a limited login: its own customers\' jobs, and the requests of new people', function () use ($good, &$JOB, $cust) {
    eq(app('svc_get', ['id' => $JOB], 'stok')['ok'], false); eq(app('label_info', ['kind' => 'customer', 'id' => $cust], 'stok')['ok'], false);
    $r = $good(app('svc_save', ['cust_name' => 'Own', 'cust_phone' => '9111111111', 'model' => 'X', 'service_need' => 'Battery'], 'stok')); eq($r['mailed'], false); eq(count(app('svc_list', [], 'stok')['rows']), 1);
    eq(app('svc_delete', ['id' => $r['id']], 'stok')['ok'], false, 'only the admin'); $good(app('svc_delete', ['id' => $r['id']]));
    q("INSERT INTO role_permissions (role_id, perm, allowed) SELECT id, 'service.manage', 0 FROM roles WHERE slug = 'staff' ON DUPLICATE KEY UPDATE allowed = 0"); eq(app('svc_save', ['cust_name' => 'x'], 'stok')['ok'], false); $good(app('svc_list', [], 'stok'));
});
test('deleting removes the video file too', function () use ($good, &$WEB, $tmp) {
    eq(count(glob("$tmp/pbills/service/{$WEB['id']}_*")), 1); $good(app('svc_delete', ['id' => $WEB['id']])); eq(glob("$tmp/pbills/service/{$WEB['id']}_*"), []); eq((int) scalar("SELECT COUNT(*) FROM service_job_files WHERE job_id = ?", [$WEB['id']]), 0);
});
test('reminder form: the due with days; statement without a text until switched on', function () use ($good, $cust, $sup) {
    $t = $good(app('tasks', ['lists' => 1])); eq(array_column($t['customers'], 'balance', 'id')[$cust], 1500); eq(array_column($t['suppliers'], 'balance', 'id')[$sup], 700); yes(array_key_exists('due_days', $t['customers'][0]));
    $w = $good(app('me'))['wa_msg']; eq([$w['statement']['on'], $w['account']['on'], $w['bill']['on']], [false, false, true]); eq(wa_msg_text('statement', [['', 'x']]), '');
    wa_msg_save(['bill' => ['on' => 1, 'p' => ['greet' => 1]]]); eq(wa_msg('statement')['on'], false, 'saving another message');
    wa_msg_save(['statement' => ['on' => 1, 'p' => ['greet' => 1]]]); eq([wa_msg('statement')['on'], wa_msg('account')['on']], [true, false], 'switched on');
    wa_msg_save(['bill' => ['on' => 1]]); eq(wa_msg('statement')['on'], true, 'stays'); wa_msg_save(['statement' => ['on' => 0]]); eq(wa_msg('statement')['on'], false);
});
test('before the database update: the shop works as before', function () use ($cust) {
    foreach (['service_jobs', 'service_job_events', 'service_job_files', 'service_claims'] as $t) q("RENAME TABLE $t TO x_$t");
    eq(web('track-service.php')[0], 404); eq(web('admin/customers/view.php?id=' . $cust, null, 'owner')[0], 200); eq(app('me')['service'], null); eq(app('svc_list')['ok'], false); eq(app('find', ['q' => 'ravi'])['ok'], true); eq(app('label_info', ['kind' => 'customer', 'id' => $cust])['ok'], true);
    foreach (['service_jobs', 'service_job_events', 'service_job_files', 'service_claims'] as $t) q("RENAME TABLE x_$t TO $t");
});
$log = array_filter(preg_grep('/PHP (Warning|Fatal|Deprecated|Notice)|Uncaught/', file("$tmp/log")), fn($l) => !str_contains($l, 'POST Content-Length'));   // the too big one is meant foreach (array_slice($log, 0, 8) as $l) echo "  LOG $l"; if ($log) $fail++;
echo "\n$pass passed, $fail failed\n";
if (in_array('--keep', $argv, true)) { echo "http://127.0.0.1:$port/  session cookie $cookie=owner, app token tok\n"; while (!file_exists("$tmp/stop")) sleep(1); }
exit($fail ? 1 : 0);
