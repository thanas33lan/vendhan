<?php
/**
 * Warranty claims and units at the company (V075), in a shop without IMEI numbers: the product's warranty from the bill, the customer's claim
 * from the website to the hand-over, which serial number went to the company and what came back, the register of serial numbers, and that a
 * bill changed or cancelled afterwards stays right. The website and the app's API on PHP's own server, throwaway database.
 *
 *   php tests/warranty.php            (--keep: sample data and a running server for a look in the browser)
 */
$testDb = 'vendhan_test_war'; $port = 8986;
require __DIR__ . '/service_site.php';
require_once __DIR__ . '/../includes/credit_notes.php';
save_setting('business_type', 'spares');
$bat = insert('items', ['name' => 'EXIDE 35AH BATTERY', 'brand' => 'EXIDE', 'part_number' => 'B1', 'unit' => 'pcs', 'stock_qty' => 5, 'sale_price' => 3500, 'gst_rate' => 28, 'has_serial' => 1, 'supplier_id' => $sup, 'warranty_months' => 24]);
$day = fn(int $n) => date('Y-m-d', strtotime("$n days"));
$sell = function (string $no, string $date, string $serials) use ($bat, $cust): int {
    $i = insert('invoices', ['invoice_no' => $no, 'invoice_date' => $date, 'customer_id' => $cust, 'customer_name' => 'Ravi Kumar', 'total' => 4480]);
    insert('invoice_items', ['invoice_id' => $i, 'item_id' => $bat, 'description' => 'EXIDE 35AH BATTERY', 'qty' => 1, 'rate' => 3500, 'gst_rate' => 28, 'amount' => 4480, 'serials' => $serials]);
    serials_sell_invoice($i, $date); return $i;
};
$reg = fn(string $s) => one("SELECT status, invoice_id, sold_on, warranty_until, claim_id FROM item_serials WHERE item_id = ? AND serial = ?", [$bat, $s]) ?? [];
serials_add_to_item($bat, ['ST-1', 'ST-2', 'ST-3', 'EX-1', 'EX-OLD']);
$INV = $sell('B/1', $day(-100), "EX-1"); $OLD = $sell('B/2', $day(-900), 'EX-OLD');
$post = ['cust_name' => 'Ravi Kumar', 'cust_phone' => '9876543210', 'cust_email' => 'ravi@example.com', 'model' => 'EXIDE 35AH BATTERY', 'service_need' => 'Low backup'];

test('on by itself where serial numbers are used; the switch turns it off everywhere', function () use ($good) {
    eq([service_on(), service_kind()], [true, 'warranty']); eq($good(app('me'))['service']['kind'], 'warranty'); eq(web('track-warranty.php')[0], 200); eq(web('warranty-request.php')[0], 200);
    $h = web('')[1]; yes(str_contains($h, 'track-warranty') && str_contains($h, 'warranty-request') && !str_contains($h, 'track-service'), 'home page'); yes(str_contains(web('admin/service/index.php', null, 'owner')[1], 'Warranty claims'));
    save_setting('warranty_on', '0'); eq(web('track-warranty.php')[0], 404); eq(web('warranty-request.php')[0], 404); eq($good(app('me'))['service'], null); eq(app('svc_list')['ok'], false); yes(!str_contains(web('')[1], 'warranty-request'));
    yes(!str_contains(web('admin/index.php', null, 'owner')[1], 'admin/service/claims'), 'menu');
    eq($good(app('company_full'))['company']['warranty'] ?? 'x', false); save_setting('warranty_on', '1');
});
test('warranty dates: from the bill, end of month, over', function () use ($reg, $day) {
    eq(warranty_end('2026-01-31', 1), '2026-02-28'); eq(warranty_end('2024-02-29', 12), '2025-02-28'); eq(warranty_end('2026-11-15', 14), '2028-01-15'); eq(warranty_end('2026-12-01', 12), '2027-12-01'); eq(warranty_end('2026-01-01', 0), null);
    eq($reg('EX-1')['warranty_until'], warranty_end($day(-100), 24)); eq(warranty_state($reg('EX-OLD')['warranty_until']), 'over');
});
test('the search: serial number, bill number, product', function () use ($good, $bat, $INV, $cust, $sup) {
    $r = $good(app('svc_lookup', ['q' => 'EX-1']))['rows'][0]; eq([$r['type'], $r['item_id'], $r['bill_no'], $r['invoice_id'], $r['customer_id'], $r['supplier_id'], $r['state']], ['unit', $bat, 'B/1', $INV, $cust, $sup, 'in']);
    eq($good(app('svc_lookup', ['q' => 'B/2']))['rows'][0]['state'], 'over'); eq($good(app('svc_lookup', ['q' => 'exide 35']))['rows'][0]['type'], 'item'); eq($good(app('svc_lookup', ['q' => 'zzzz9']))['rows'], []);
    $j = json_decode(web('admin/api/warranty_lookup.php?q=EX-1', null, 'owner')[1], true); eq($j['rows'][0]['serial'], 'EX-1'); yes(!str_contains((string) web('admin/api/warranty_lookup.php?q=EX-1')[1], 'EX-1"'), 'a visitor');
});
$WEB = 0; $LINK = '';
test('claimed on the website: captcha, nothing of the shop\'s records shown, one request', function () use ($post, $captcha, $mails, $day, &$WEB, &$LINK) {
    $mails(); $p = $post + ['imei' => 'EX-1', 'bill_no' => 'WRONG-9', 'sold_on' => $day(-5), 'website' => '', 'uuid' => bin2hex(random_bytes(16))];
    yes(str_contains(web('warranty-request.php', ['captcha' => 'NOPE1'] + $p + $captcha())[1], 'letters')); eq((int) scalar("SELECT COUNT(*) FROM service_jobs"), 0);
    [$s, $h, $to] = web('warranty-request.php', $p + $captcha()); eq($s, 200); yes(str_contains($to, 'track-warranty.php?code=') && str_contains($to, '&k='), $to . strip_tags($h));
    $j = one("SELECT * FROM service_jobs"); $WEB = (int) $j['id']; $LINK = track_link($WEB); eq([$j['kind'], $j['status'], $j['item_id'], $j['warranty_until']], ['warranty', 'requested', null, null]); yes(str_starts_with($j['job_no'], 'WAR/'));
    foreach (['Warranty until', 'B/1', 'Cell Agency'] as $x) yes(!str_contains($h, $x), "shows $x"); eq($mails(), []);
    yes(!str_contains(web('track-warranty.php?code=' . service_code_show($j['track_code']))[1], 'low backup'), 'a code alone');
});
test('taken in: the shop\'s records count, the customer\'s other words stay in the private note; one email', function () use ($good, $mails, $INV, $bat, $reg, &$WEB, &$LINK) {
    $j = $good(app('svc_status', ['id' => $WEB, 'to' => 'received', 'from' => 'requested']))['job']; $r = one("SELECT * FROM service_jobs WHERE id = ?", [$WEB]);
    eq([(int) $r['item_id'], (int) $r['invoice_id'], $r['bill_no'], $r['warranty_until']], [$bat, $INV, 'B/1', $reg('EX-1')['warranty_until']]); yes(str_contains($r['staff_note'], 'WRONG-9')); eq($j['warranty'], 'in');
    $m = $mails(); eq(count($m), 1); yes(str_contains($m[0], 'warranty claim is registered') && !str_contains($m[0], 'WRONG-9') && !str_contains(strtolower($m[0]), 'your phone'), $m[0]);
    yes(str_contains(web($LINK)[1], 'Warranty until')); yes(!str_contains(web($LINK)[1], 'WRONG-9'));
});
$C = 0;
test('sent to the company: number, date, once only; the customer does not see to whom', function () use ($good, $mails, $sup, $day, $reg, &$WEB, &$LINK, &$C) {
    $s = ['id' => $WEB, 'serial' => 'EX-1', 'supplier_id' => $sup, 'ref_no' => 'CMP-77', 'courier' => 'ST Courier 123', 'sent_on' => $day(-3), 'uuid' => 'send-000001'];
    foreach ([['supplier_id' => ''], ['sent_on' => $day(1)], ['sent_on' => '2026-02-31'], ['supplier_id' => 999], ['serial' => "A\nB"]] as $x) { $r = app('svc_claim_send', $x + $s); eq($r['ok'], false, json_encode($x)); }
    $j = $good(app('svc_claim_send', $s))['job']; eq([$j['status'], $j['can_send'], $j['claims'][0]['serial'], $j['claims'][0]['days'], $j['claims'][0]['company']], ['sent', false, 'EX-1', 3, 'Cell Agency']); $C = $j['claims'][0]['id'];
    app('svc_claim_send', $s); app('svc_claim_send', ['uuid' => 'send-000002'] + $s); eq((int) scalar("SELECT COUNT(*) FROM service_claims"), 1, 'twice'); eq($mails(), []); eq($reg('EX-1')['status'], 'sold');
    $h = web($LINK)[1]; yes(str_contains($h, 'Sent to the company') && str_contains($h, 'At the company')); foreach (['Cell Agency', 'CMP-77', 'ST Courier'] as $x) yes(!str_contains($h, $x), "shows $x");
    eq($good(app('svc_lookup', ['q' => 'EX-1']))['rows'][0]['away']['id'], $C); eq(app('svc_status', ['id' => $WEB, 'to' => 'back', 'from' => 'sent'])['ok'], false, 'back only by the form');
});
test('a new one came: its number is on the bill and under the same warranty, the old one is away', function () use ($good, $INV, $day, $reg, &$WEB, &$LINK, &$C) {
    foreach ([['outcome' => ''], ['outcome' => 'replaced'], ['outcome' => 'replaced', 'serial_in' => 'EX-1'], ['outcome' => 'replaced', 'serial_in' => 'ST-1'], ['outcome' => 'repaired', 'back_on' => $day(-9)]] as $x) eq(app('svc_claim_back', $x + ['id' => $WEB, 'claim_id' => $C])['ok'], false, json_encode($x));
    eq($reg('EX-1')['status'], 'sold'); $old = $reg('EX-1');
    $j = $good(app('svc_claim_back', ['id' => $WEB, 'claim_id' => $C, 'outcome' => 'replaced', 'serial_in' => 'NEW-1', 'back_on' => $day(0), 'note' => 'PRIVATE']))['job']; eq([$j['status'], $j['claims'][0]['new']], ['back', 'NEW-1']);
    $n = $reg('NEW-1'); eq([$n['status'], (int) $n['invoice_id'], $n['sold_on'], $n['warranty_until']], ['sold', $INV, $old['sold_on'], $old['warranty_until']]); eq([$reg('EX-1')['status'], $reg('EX-1')['invoice_id']], ['returned', null]);
    $h = web($LINK)[1]; yes(str_contains($h, 'New serial number') && str_contains($h, 'NEW-1') && !str_contains($h, 'PRIVATE')); yes(str_contains($good(app('svc_lookup', ['q' => 'EX-1']))['rows'][0]['text'], 'NEW-1'));
    eq(app('svc_claim_back', ['id' => $WEB, 'claim_id' => $C, 'outcome' => 'repaired'])['ok'], false, 'twice'); eq(app('svc_claim_off', ['id' => $WEB, 'claim_id' => $C])['ok'], false, 'not off the list any more');
});
test('the bill is saved again, cancelled, given back: always the new unit', function () use ($INV, $cust, $bat, $reg, $day) {
    serials_release_invoice($INV); eq([$reg('NEW-1')['status'], $reg('EX-1')['status']], ['in_stock', 'returned'], 'cancelled'); eq(serials_sell_invoice($INV, $day(-100)), [], 'saved again: no warning');
    eq([$reg('NEW-1')['status'], (int) $reg('NEW-1')['invoice_id'], $reg('EX-1')['status']], ['sold', $INV, 'returned']); yes($reg('NEW-1')['warranty_until'] !== null);
    eq(credit_serials_back($bat, ['EX-1']), []); eq([$reg('NEW-1')['status'], $reg('EX-1')['status']], ['in_stock', 'returned'], 'sales return'); credit_serials_resold($bat, ['EX-1'], $INV, $day(-100)); eq($reg('NEW-1')['status'], 'sold');
});
test('a wrong entry put right, then ready and handed over with one email', function () use ($good, $mails, $reg, $INV, &$WEB, &$LINK, &$C) {
    $j = $good(app('svc_claim_undo', ['id' => $WEB, 'claim_id' => $C]))['job']; eq([$j['status'], $j['claims'][0]['new']], ['sent', '']); eq([$reg('NEW-1'), $reg('EX-1')['status'], (int) $reg('EX-1')['invoice_id']], [[], 'sold', $INV]);
    $good(app('svc_claim_back', ['id' => $WEB, 'claim_id' => $C, 'outcome' => 'replaced', 'serial_in' => 'NEW-2'])); $mails(); eq($good(app('svc_status', ['id' => $WEB, 'to' => 'ready', 'from' => 'back']))['mailed'], true);
    $m = $mails(); eq(count($m), 1); yes(str_contains($m[0], 'NEW-2') && str_contains($m[0], 'warranty claim is finished') && !str_contains(strtolower($m[0]), 'your phone is'), $m[0]); $good(app('svc_status', ['id' => $WEB, 'to' => 'delivered', 'from' => 'ready'])); eq($mails(), []);
    eq($good(app('find', ['q' => 'NEW-2']))['jobs'][0]['id'], $WEB, 'found by the new number');
    // the new one fails too: sent again, replaced again
    $r = $good(app('svc_save', ['cust_name' => 'Ravi Kumar', 'cust_phone' => '9876543210', 'model' => 'EXIDE', 'service_need' => 'Not working', 'imei' => 'NEW-2'])); eq($r['job']['bill_no'], 'B/1'); $id = $r['id'];
    $c = $good(app('svc_claim_send', ['id' => $id, 'company' => 'Exide service']))['job']['claims'][0]['id']; $good(app('svc_claim_back', ['id' => $id, 'claim_id' => $c, 'outcome' => 'replaced', 'serial_in' => 'NEW-3']));
    eq(serials_current((int) scalar("SELECT item_id FROM service_claims LIMIT 1"), 'EX-1'), 'NEW-3'); eq(app('svc_claim_undo', ['id' => $WEB, 'claim_id' => $C])['ok'], false, 'an old one stays');
});
test('the shop\'s own stock: not for sale while away, back on the shelf, a new one, a credit', function () use ($good, $bat, $sup, $reg, $day) {
    $qty = scalar("SELECT stock_qty FROM items WHERE id = ?", [$bat]); $send = fn(string $s) => $good(app('svc_claim_send', ['item_id' => $bat, 'product' => 'x', 'serial' => $s, 'supplier_id' => $sup]))['id']; $back = fn(int $c, array $x) => $good(app('svc_claim_back', ['claim_id' => $c] + $x));
    $a = $send('ST-1'); eq($reg('ST-1')['status'], 'returned'); yes(!in_array('ST-1', serials_in_stock($bat), true)); eq(app('svc_claim_send', ['item_id' => $bat, 'serial' => 'ST-1', 'supplier_id' => $sup])['ok'], false);
    $back($a, ['outcome' => 'repaired', 'amount' => '250']); eq($reg('ST-1')['status'], 'in_stock'); $good(app('svc_claim_undo', ['claim_id' => $a])); eq($reg('ST-1')['status'], 'returned'); $back($a, ['outcome' => 'rejected']); eq($reg('ST-1')['status'], 'in_stock');
    $b = $send('ST-2'); $back($b, ['outcome' => 'replaced', 'serial_in' => 'SW-2']); eq([$reg('SW-2')['status'], $reg('ST-2')['status']], ['in_stock', 'returned']);
    $c = $send('ST-3'); $good(app('svc_claim_off', ['claim_id' => $c])); eq($reg('ST-3')['status'], 'in_stock'); $c = $send('ST-3'); $back($c, ['outcome' => 'credit', 'amount' => 3000]); eq($reg('ST-3')['status'], 'returned');
    eq(scalar("SELECT stock_qty FROM items WHERE id = ?", [$bat]), $qty, 'the stock count'); $l = $good(app('svc_claims', ['f' => 'out'])); eq([$l['rows'], $l['counts']['replaced'], $l['counts']['credit']], [[], 3, 1]); eq(count($good(app('svc_claims', ['q' => 'SW-2']))['rows']), 1);
});
test('website: claim form, send, back, the list with days, late ones', function () use ($post, $sup, $bat, $day, $mails, $reg) {
    [, $h, $to] = web('admin/service/edit.php', $post + ['customer_id' => '', 'imei' => 'EX-OLD', 'item_id' => $bat, 'uuid' => 'webnew-12345'], 'owner'); yes(str_contains($to, 'view.php?id=') && str_contains($h, 'Warranty was over on'), $to . strip_tags($h)); $mails(); preg_match('/id=(\d+)/', $to, $m); $v = 'admin/service/view.php?id=' . $m[1];
    [, $h] = web($v, ['action' => 'claim_send', 'serial' => 'EX-OLD', 'supplier_id' => $sup, 'sent_on' => $day(-30), 'company' => ''], 'owner'); yes(str_contains($h, 'Marked as sent') && str_contains($h, 'It came back') && str_contains($h, '30 days'));
    foreach (['admin/service/claims.php', 'admin/service/claims.php?f=all', 'admin/service/claims.php?f=replaced&supplier=' . $sup, 'admin/service/claims.php?q=EX-OLD', 'admin/service/index.php?f=sent', 'admin/service/edit.php?id=' . $m[1], 'admin/service/edit.php', "admin/party/label.php?kind=job&id={$m[1]}", "admin/items/edit.php?id=$bat", 'admin/settings/index.php', 'admin/settings/roles.php'] as $p) {
        [$s, $x] = web($p, null, 'owner'); eq($s, 200, $p); yes(!preg_match('/(Warning|Fatal error|Deprecated|Notice)<\/b>|Uncaught/', $x), "$p shows an error"); }
    $x = web('admin/service/claims.php', null, 'owner')[1]; yes(str_contains($x, 'EX-OLD') && str_contains($x, 'more than 15 days') && str_contains($x, 'our stock') === false);
    $c = (int) scalar("SELECT id FROM service_claims WHERE back_on IS NULL"); [, $h] = web('admin/service/claims.php', ['action' => 'claim_back', 'claim' => $c, 'outcome' => 'rejected', 'back_on' => $day(0)], 'owner'); yes(str_contains($h, 'Not accepted'), 'back'); eq($reg('EX-OLD')['status'], 'sold');
    [, $h] = web($v, ['action' => 'status', 'to' => 'declined', 'from' => 'back', 'reason' => 'company'], 'owner'); $m = $mails(); eq(count($m), 1); yes(str_contains($m[0], 'The company did not accept the claim'), $m[0]);
    [, $h] = web('admin/service/claims.php', ['action' => 'claim_send', 'item_id' => '', 'product' => '<b>Lamp</b>', 'serial' => '', 'supplier_id' => '', 'company' => 'Lamp <i>Co</i>', 'sent_on' => $day(0)], 'owner'); yes(str_contains($h, '&lt;b&gt;Lamp') && !str_contains($h, '<i>Co</i>'), 'escaped');
});
test('product form keeps the warranty months, app and website; label scan', function () use ($good, $bat, &$WEB) {
    $it = $good(app('item_get', ['id' => $bat]))['item']; eq($it['warranty'], 24); $good(app('item_update', ['id' => $bat, 'name' => $it['name'], 'gst' => 28, 'sale' => 4480, 'warranty_months' => '36'])); eq((int) scalar("SELECT warranty_months FROM items WHERE id = ?", [$bat]), 36);
    $good(app('item_update', ['id' => $bat, 'name' => $it['name'], 'gst' => 28, 'sale' => 4480])); eq((int) scalar("SELECT warranty_months FROM items WHERE id = ?", [$bat]), 36, 'an older app leaves it');
    $code = str_replace('-', '', $good(app('svc_get', ['id' => $WEB]))['job']['code']); eq($good(app('label_find', ['code' => $code]))['found'], ['kind' => 'job', 'id' => $WEB]); eq(app('label_info', ['kind' => 'customer', 'id' => 1])['ok'], false, 'customer labels stay with mobile shops');
});
test('a limited login: not the units and claims of others', function () use ($good, &$WEB, &$C) {
    eq(app('svc_get', ['id' => $WEB], 'stok')['ok'], false); eq($good(app('svc_claims', ['f' => 'all'], 'stok'))['rows'], []); eq(app('svc_claim_undo', ['claim_id' => $C], 'stok')['ok'], false); $r = $good(app('svc_lookup', ['q' => 'NEW-3'], 'stok'))['rows'][0] ?? null; if ($r) eq([$r['cust_name'], $r['bill_no'], $r['supplier']], ['', '', '']);
});
test('before the database update: bills with serial numbers are saved as before', function () use ($INV, $bat, $day) {
    q("RENAME TABLE service_claims TO x_claims"); eq(web('track-warranty.php')[0], 404); eq(app('me')['service'], null); foreach (['admin/items/edit.php?id=' . $bat, 'admin/settings/index.php', 'admin/index.php'] as $p) { [$s, $h] = web($p, null, 'owner'); eq($s, 200, $p); yes(!str_contains($h, 'Uncaught'), $p); }
    eq(app('item_get', ['id' => $bat])['ok'], true); eq(app('company_full')['ok'], true); q("RENAME TABLE x_claims TO service_claims");
});
test('a mobile phone shop: phones for service and warranty claims side by side', function () use ($good, $post, $captcha, $mails, $imei, $cust) {
    q("DELETE FROM settings WHERE k = 'warranty_on'"); $imei(true); $mails();
    eq($good(app('me'))['service'], ['manage' => true, 'kinds' => ['phone', 'warranty'], 'kind' => 'phone']); eq($good(app('company_full'))['company']['warranty'], true, 'the switch, on by itself');
    $w = count($good(app('svc_list', ['kind' => 'warranty', 'f' => 'all']))['rows']); yes($w > 0, 'claims from before'); eq($good(app('svc_list', ['kind' => 'phone', 'f' => 'all']))['rows'], []);
    $phone = ['cust_name' => 'Meena', 'cust_phone' => '9123456789', 'cust_email' => 'm@example.com', 'brand' => 'Vivo', 'model' => 'Y20', 'imei' => '490154203237518', 'service_need' => 'Battery'];
    $a = $good(app('svc_save', ['kind' => 'phone', 'uuid' => 'both-0001'] + $phone))['job']; $b = $good(app('svc_save', ['kind' => 'warranty', 'uuid' => 'both-0002', 'imei' => 'EX-OLD'] + $post))['job'];
    eq([$a['kind'], substr($a['no'], 0, 4), $b['kind'], substr($b['no'], 0, 4), $b['bill_no']], ['phone', 'SRV/', 'warranty', 'WAR/', 'B/2']); yes(str_contains($a['link'], 'track-service') && str_contains($b['link'], 'track-warranty'), 'links');
    $m = implode($mails()); yes(str_contains($m, 'track-service.php?code=' . $a['code']) && str_contains($m, 'track-warranty.php?code=' . $b['code']), 'links in the emails');
    eq(array_column($good(app('svc_list', ['kind' => 'phone']))['rows'], 'id'), [$a['id']]); eq(count($good(app('svc_list', ['kind' => 'warranty', 'f' => 'all']))['rows']), $w + 1);
    eq([$good(app('svc_form', ['kind' => 'phone']))['needs'][1], $good(app('svc_form', ['kind' => 'warranty']))['needs'][0], $good(app('svc_form', ['kind' => 'xx']))['needs'][1]], ['Battery', 'Not working', 'Battery']);
    foreach (['service-request.php' => 'Your phone', 'warranty-request.php' => 'Your product', 'track-service.php' => 'Track your service or warranty claim', 'track-warranty.php' => 'Track your service or warranty claim'] as $p => $t) { [$s, $h] = web($p); eq($s, 200, $p); yes(str_contains($h, $t) && str_contains($h, 'href="/warranty-request.php"') && str_contains($h, 'href="/service-request.php"'), $p); }
    [, $h, $to] = web('track-service.php', ['code' => $b['code']] + $captcha()); yes(str_contains($to, 'track-warranty.php') && str_contains($h, 'EXIDE'), "one page finds both: $to");
    [, $h, $to] = web('warranty-request.php', $post + ['imei' => '', 'website' => '', 'uuid' => bin2hex(random_bytes(16))] + $captcha()); yes(str_contains($to, 'track-warranty'), $to); [, $h, $to] = web('service-request.php', $phone + ['website' => '', 'uuid' => bin2hex(random_bytes(16))] + $captcha()); yes(str_contains($to, 'track-service'), $to);
    eq(array_column(all("SELECT kind FROM service_jobs ORDER BY id DESC LIMIT 2"), 'kind'), ['phone', 'warranty']);
    $h = web('')[1]; yes(str_contains($h, 'track-service') && str_contains($h, 'warranty-request') && str_contains($h, 'service-request'), 'home page');
    $l = web('admin/service/index.php', null, 'owner')[1]; yes(str_contains($l, 'Service jobs') && str_contains($l, $a['code']) && !str_contains($l, $b['code'])); $l = web('admin/service/index.php?kind=warranty', null, 'owner')[1]; yes(str_contains($l, $b['code']) && !str_contains($l, $a['code']) && str_contains($l, 'IMEI') !== null);
    yes(str_contains(web('admin/service/edit.php?kind=warranty', null, 'owner')[1], 'Find it in your bills') && !str_contains(web('admin/service/edit.php?kind=phone', null, 'owner')[1], 'Find it in your bills'), 'forms');
    [, , $to] = web('admin/service/edit.php?kind=warranty', $post + ['customer_id' => '', 'imei' => 'EX-OLD', 'uuid' => 'both-0003'], 'owner'); preg_match('/id=(\d+)/', $to, $m); eq(scalar("SELECT kind FROM service_jobs WHERE id = ?", [$m[1] ?? 0]), 'warranty');
    $h = web('admin/customers/view.php?id=' . $cust, null, 'owner')[1]; yes(str_contains($h, 'kind=phone') && str_contains($h, 'kind=warranty'), 'customer page'); foreach ([$a['id'], $b['id']] as $i) eq(web('admin/service/view.php?id=' . $i, null, 'owner')[0], 200);
    save_setting('warranty_on', '0'); eq($good(app('me'))['service']['kinds'], ['phone']); yes(!str_contains(web('service-request.php')[1], 'warranty-request'), 'switched off'); eq(count($good(app('svc_list', ['f' => 'all']))['rows']) > 1, true, 'old claims stay in the one list');
    q("DELETE FROM settings WHERE k = 'warranty_on'");
});
$log = array_filter(preg_grep('/PHP (Warning|Fatal|Deprecated|Notice)|Uncaught/', file("$tmp/log")));
foreach (array_slice($log, 0, 8) as $l) echo "  LOG $l"; if ($log) $fail++;
echo "\n$pass passed, $fail failed\n";
if (in_array('--keep', $argv, true)) { echo "http://127.0.0.1:$port/  session cookie $cookie=owner, app token tok\n"; while (!file_exists("$tmp/stop")) sleep(1); }
