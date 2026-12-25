<?php
/**
 * App 1.56 — what the new Home, reports, reminders, product page and Bill button ask for:
 *
 *   tile_report {kind, from, to}          the report behind a Home tile (includes/tile_reports.php)
 *   tile_file   {kind, from, to, fmt}     its Excel / PDF as a signed link
 *   task_settle {id, amount, mode, …}     "Done" on a payment reminder: the money goes into the ledger (task_reminder_settle())
 *   task_move   {id, date}                change the due date
 *   bills       {q, sort, show}           bills list: search, sort, unpaid / GST / cash
 *   docs {kind, q} · doc {id} · doc_save · doc_share · doc_convert      quotations, proforma invoices, delivery challans
 *   item_view   {id}                      one product with its serial numbers in stock
 */
require_once __DIR__ . '/tile_reports.php';
require_once __DIR__ . '/sales_docs.php';
require_once __DIR__ . '/task_reminders.php';

/** from / to of a list's date filter: both, in order; ['', ''] = all dates. */
function mobile_list_dates(): array
{
    $f = clean_date(in('from')); $t = clean_date(in('to'));
    if (!$f && !$t) return ['', ''];
    $f = $f ?: $t; $t = $t ?: today();
    return $f > $t ? [$t, $f] : [$f, $t];
}

/** Kinds this login may make with the Bill button, beside the bills themselves. */
function mobile_doc_kinds(): array
{
    if (is_route_user() || !can('quotes.create')) return [];
    return sales_docs_ready() ? ['quote', 'proforma', 'challan'] : ['quote'];
}

/** A quotation / proforma / challan this login may see. */
function mobile_doc_row(int $id): array
{
    $qn = one("SELECT * FROM quotations WHERE id = ?", [$id]);
    if (!$qn || (party_scoped() && (int) $qn['created_by'] !== (int) current_user()['id'] && !($qn['customer_id'] && party_allowed('customer', (int) $qn['customer_id'])))) fail('Not found.', 404);
    return $qn;
}

function mobile_doc_out(array $qn): array
{
    $kind = sales_doc_kind($qn['doc_kind'] ?? 'quote');
    return ['id' => (int) $qn['id'], 'no' => $qn['quote_no'], 'kind' => $kind, 'label' => sales_doc_label($kind), 'date' => $qn['quote_date'], 'valid' => $qn['valid_until'],
            'customer' => $qn['customer_name'], 'customer_id' => (int) $qn['customer_id'] ?: null, 'phone' => (string) $qn['customer_phone'], 'total' => fnum($qn['total']), 'gst' => fnum($qn['gst_amount']),
            'status' => $qn['status'], 'status_text' => sales_doc_status($kind, $qn['status']), 'bill_id' => (int) $qn['converted_invoice_id'] ?: null, 'notes' => (string) $qn['notes'], 'vehicle' => serials_imei() ? '' : (string) ($qn['vehicle_no'] ?? '')];
}

/** Signed file links of this module: the key that is signed, for a=pdf. */
function mobile_home_file_key(string $what, int $id, string $kind, string $from, string $to, string $fmt, bool $view): string
{
    return $what === 'doc' ? "doc:$id" : "rep:$kind:$from:$to:$fmt:" . ($view ? 1 : 0);
}

/** a=pdf&w=doc|rep after the signature and the sign-in were checked. */
function mobile_home_file(string $what, int $id, string $kind, string $from, string $to, string $fmt, bool $view): never
{
    if ($what === 'doc') {
        mobile_need('quotes.view');
        $qn = mobile_doc_row($id);
        $bytes = sales_doc_pdf_bytes($qn);
        header('Content-Type: application/pdf');
        header('Content-Length: ' . strlen($bytes));
        header('Content-Disposition: inline; filename="' . preg_replace('/[^A-Za-z0-9-]+/', '-', $qn['quote_no']) . '.pdf"');
        header('Cache-Control: private, no-store');
        echo $bytes;
        exit;
    }
    mobile_need('mobile.reports');
    if (!tile_report_allowed($kind)) fail('Your login may not open this report.', 403);
    tile_send(tile_report($kind, $from, $to, TILE_ROWS_MAX), $fmt, $view);
}

function mobile_home_action(string $a, array $U): void
{
    switch ($a) {
    case 'tile_report':
    case 'tile_file':
        mobile_need('mobile.reports');
        $kind = (string) in('kind');
        if (!isset(TILE_KINDS[$kind])) fail('Unknown report.');
        if (!tile_report_allowed($kind)) fail('Your login may not open this report. Ask the admin.', 403);
        $from = clean_date(in('from')) ?: date('Y-m-01'); $to = clean_date(in('to')) ?: today();
        if ($a === 'tile_report') out(['ok' => true, 'kinds' => tile_report_kinds()] + tile_report($kind, $from, $to));
        $fmt = in('fmt') === 'xlsx' ? 'xlsx' : 'pdf'; $view = (bool) in('view');
        $exp = time() + MOBILE_PDF_MINUTES * 60; $tid = (int) $U['tid'];
        $head = ['title' => TILE_KINDS[$kind][0], 'dated' => TILE_KINDS[$kind][2], 'from' => $from, 'to' => $to];
        out(['ok' => true, 'file' => tile_file_name($head, $fmt), 'url' => self_base() . 'admin/api/mobile.php?' . http_build_query(['a' => 'pdf', 'w' => 'rep', 'r' => $kind, 'id' => 0, 'from' => $from, 'to' => $to,
            'fmt' => $fmt, 'view' => $view ? 1 : 0, 'tid' => $tid, 'exp' => $exp, 'sig' => pdf_sig(mobile_home_file_key('rep', 0, $kind, $from, $to, $fmt, $view), $tid, $exp)])]);

    case 'task_settle':
    case 'task_move':
        mobile_need('reminders.view');
        $id = (int) in('id');
        $r = task_reminders_ready() ? one("SELECT * FROM task_reminders WHERE id = ? AND status = 'open'", [$id]) : null;
        if (!$r || (party_scoped() && (int) $r['created_by'] !== (int) $U['id'] && !($r['customer_id'] ? party_allowed('customer', (int) $r['customer_id']) : party_allowed('supplier', (int) $r['supplier_id'])))) fail('This reminder is already closed.', 404);
        try {
            if ($a === 'task_move') { mobile_need('reminders.send'); task_reminder_move($id, clean_date(in('date'))); out(['ok' => true, 'date' => clean_date(in('date'))]); }
            $cus = (int) $r['customer_id'];
            if (!$cus && !$r['supplier_id']) fail('This reminder has no customer or supplier.');
            mobile_need($cus ? 'payments.receive' : 'suppliers.pay');
            party_guard($cus ? 'customer' : 'supplier', $cus ?: (int) $r['supplier_id']);
            $s = task_reminder_settle($id, ['amount' => num(in('amount')), 'mode' => in('mode'), 'paid_on' => clean_date(in('paid_on')), 'note' => in('note'), 'next_date' => clean_date(in('next_date')), 'seen' => in('seen'), 'acc' => pay_account_input('in')], (int) $U['id']);
        } catch (PDOException $e) { throw $e; } catch (RuntimeException $e) { fail($e->getMessage()); }
        $warn = mobile_payment_photos_save($s['kind'], $s['pay_id'], (int) $U['id']);
        require_once APP_ROOT . '/includes/reminder_files.php';
        reminder_files_to_payment($id, $s['kind'], $s['pay_id']);   // app 1.68: the cheque's photo goes with the payment
        $pk = $s['kind'] === 'customer' ? 'cpay' : 'spay';
        $slip = $s['kind'] === 'customer' ? customer_payment_slip($s['pay_id']) : supplier_slip($s['pay_id']);
        if ($slip && $s['kind'] === 'customer') $slip['wa'] = wa_chat_phone($slip['wa']);   // as in bill_share
        out(['ok' => true, 'next' => $s['next'], 'amount' => $s['amount'], 'balance' => fnum($s['balance']), 'kind' => $s['kind'], 'warn' => $warn,
             'slip' => $slip ? $slip + mobile_payment_photos($s['kind'], $s['pay_id']) + ['shop' => share_shop(), 'del' => mobile_del($pk, $s['pay_id']), 'edit' => mobile_pay_edit($pk, $s['pay_id'])] : null]);

    case 'bills':
        mobile_need('bills.view');
        $q = trim((string) in('q')); $P = [];
        $w = 'account_only = 0 AND ' . party_bill_sql();
        if ($q !== '') { $w .= " AND (invoice_no LIKE ? OR customer_name LIKE ? OR customer_phone LIKE ?)"; $P = array_fill(0, 3, "%$q%"); }
        [$from, $to] = mobile_list_dates();   // app 1.69.1: by bill date
        if ($from) { $w .= ' AND invoice_date BETWEEN ? AND ?'; array_push($P, $from, $to); }
        $w .= ['unpaid' => in('show') === 'unpaid' ? ' AND ' . bill_status_sql('open') : '', 'gst' => " AND invoice_type = 'gst'", 'cash' => " AND invoice_type <> 'gst'"][in('show')] ?? '';
        $order = ['amount' => 'total DESC, id DESC', 'due' => in('sort') === 'due' ? bill_due_order_sql() : '', 'name' => 'customer_name, id DESC', 'old' => 'invoice_date, id', 'date' => 'invoice_date DESC, id DESC'][in('sort')] ?? 'id DESC';
        out(['ok' => true, 'rows' => array_map(fn($b) => ['id' => (int) $b['id'], 'no' => $b['invoice_no'], 'date' => $b['invoice_date'], 'type' => $b['invoice_type'],
                'customer' => $b['customer_name'], 'total' => fnum($b['total']), 'paid' => fnum($b['total'] - $b['due']), 'due' => fnum($b['due']), 'status' => $b['status']],
            bills_with_due(all("SELECT id, invoice_no, invoice_date, invoice_type, customer_id, customer_name, total, status FROM invoices WHERE $w ORDER BY $order LIMIT " . ($from ? 500 : 100), $P)))]);

    case 'purchases':   // app 1.69.1: the purchase bills of some dates (Purchases → sort button → Purchase date)
        mobile_need('purchases.view');
        [$from, $to] = mobile_list_dates();
        $q = trim((string) in('q')); $P = [$from ?: '1000-01-01', $to ?: '9999-12-31'];
        if ($q !== '') $P = [...$P, ...array_fill(0, 4, "%$q%")];
        // We owe most = what is left on the bill (as the website's Purchases list: goods sent back settle it too), not the bill total
        $left = '(p.total - p.paid_amount - COALESCE((SELECT SUM(r.total) FROM purchase_returns r WHERE r.purchase_id = p.id), 0))';
        $order = ['due' => "$left DESC, p.bill_date DESC, p.id DESC", 'most' => 'p.total DESC, p.id DESC', 'az' => 's.name, p.bill_date DESC, p.id DESC', 'new' => 'p.id DESC'][in('sort')] ?? 'p.bill_date DESC, p.id DESC';
        out(['ok' => true, 'rows' => array_map(fn($r) => ['id' => (int) $r['id'], 'no' => (string) $r['bill_no'], 'date' => $r['bill_date'], 'supplier' => $r['supplier'], 'total' => fnum($r['total']), 'due' => fnum(max(0, (float) $r['due']))],
            all("SELECT p.id, p.bill_no, p.bill_date, p.total, ROUND($left, 2) due, s.name supplier FROM purchases p JOIN suppliers s ON s.id = p.supplier_id
                 WHERE " . party_purchase_sql('p.') . " AND p.bill_date BETWEEN ? AND ?" . ($q !== '' ? ' AND (s.name LIKE ? OR s.phone LIKE ? OR s.gstin LIKE ? OR p.bill_no LIKE ?)' : '') . " ORDER BY $order LIMIT 500", $P))]);

    case 'docs':
        mobile_need('quotes.view');
        $kind = (string) in('kind'); $q = trim((string) in('q')); $P = [];
        $w = party_scoped() ? '(' . party_sql('customer', 'customer_id') . ' OR created_by = ' . (int) $U['id'] . ')' : '1=1';
        if (isset(SALES_DOC_KINDS[$kind]) && sales_docs_ready()) { $w .= ' AND doc_kind = ?'; $P[] = $kind; }
        if ($q !== '') { $w .= ' AND (quote_no LIKE ? OR customer_name LIKE ?)'; array_push($P, "%$q%", "%$q%"); }
        out(['ok' => true, 'kinds' => sales_docs_ready() ? array_keys(SALES_DOC_KINDS) : ['quote'], 'rows' => array_map('mobile_doc_out', all("SELECT * FROM quotations WHERE $w ORDER BY id DESC LIMIT 100", $P))]);

    case 'doc':
        mobile_need('quotes.view');
        $qn = mobile_doc_row((int) in('id'));
        $open = $qn['status'] !== 'converted' && !(($qn['doc_kind'] ?? '') === 'challan' && $qn['status'] === 'rejected');
        out(['ok' => true, 'doc' => mobile_doc_out($qn), 'can_convert' => $open && can('quotes.convert') && gst_on(), 'lines' => array_map(fn($l) => ['name' => $l['description'], 'hsn' => (string) $l['hsn_code'], 'qty' => fqty($l['qty']),
            'rate' => (float) $l['qty'] > 0 ? fnum($l['amount'] / $l['qty']) : 0.0, 'gst' => fnum($l['gst_rate']), 'amount' => fnum($l['amount'])], all("SELECT * FROM quotation_items WHERE quotation_id = ? ORDER BY id", [$qn['id']]))]);

    case 'doc_save':
        $kind = (string) in('kind');
        if (!in_array($kind, mobile_doc_kinds(), true)) fail('Your login may not make this. Ask the admin.', 403);
        if ($lim = edition_limit_msg('quotations')) fail(html_entity_decode(strip_tags($lim)), 403);
        if ((int) in('customer_id')) party_guard('customer', (int) in('customer_id'));
        try {
            $id = sales_doc_create($kind, (array) in('lines', []), ['date' => clean_date(in('date')), 'valid_until' => clean_date(in('valid_until'))]
                + array_combine($k = ['customer_id', 'customer_name', 'customer_phone', 'vehicle_no', 'extra_discount', 'notes', 'uuid'], array_map(fn($x) => in($x), $k)), (int) $U['id']);
        } catch (PDOException $e) { throw $e; } catch (RuntimeException $e) { fail($e->getMessage()); }
        out(['ok' => true] + mobile_doc_out(one("SELECT * FROM quotations WHERE id = ?", [$id])));

    case 'doc_share':
        mobile_need('quotes.view');
        $qn = mobile_doc_row((int) in('id')); $d = mobile_doc_out($qn);
        $exp = time() + MOBILE_PDF_MINUTES * 60; $tid = (int) $U['tid'];
        $ph = preg_replace('/\D+/', '', $d['phone']);
        out(['ok' => true, 'file' => preg_replace('/[^A-Za-z0-9-]+/', '-', $d['no']) . '.pdf', 'phone' => strlen($ph) === 10 ? '91' . $ph : $ph,
             'text' => quote_wa_text((string) $d['customer'], strtolower($d['label']), $d['no'], date('d-M-Y', strtotime($d['date'])), (float) $d['total']),
             'url' => self_base() . 'admin/api/mobile.php?' . http_build_query(['a' => 'pdf', 'w' => 'doc', 'id' => $d['id'], 'tid' => $tid, 'exp' => $exp, 'sig' => pdf_sig('doc:' . $d['id'], $tid, $exp)])]);

    case 'doc_convert':
        mobile_need('quotes.convert');
        $qn = mobile_doc_row((int) in('id'));
        if (!gst_on()) fail('GST billing is switched off for this shop. Make a cash bill instead.');
        if ($lim = edition_limit_msg('invoices')) fail(html_entity_decode(strip_tags($lim)), 403);
        try { [$inv, $no] = sales_doc_convert((int) $qn['id'], (int) $U['id']); } catch (PDOException $e) { throw $e; } catch (RuntimeException $e) { fail($e->getMessage()); }
        out(['ok' => true, 'id' => $inv, 'no' => $no]);

    case 'item_view':
        mobile_need('items.view');
        $r = one("SELECT * FROM items WHERE id = ? AND active = 1", [(int) in('id')]) ?: fail('Product not found.', 404);
        require_once APP_ROOT . '/includes/item_photos.php';
        require_once APP_ROOT . '/includes/delete_requests.php';
        require_once APP_ROOT . '/includes/serials.php';
        $id = (int) $r['id'];
        $pic = item_main_photos([$r])[$id] ?? null;
        $sn = serials_ready() && !empty($r['has_serial']) ? all("SELECT s.serial, s.purchase_id, p.bill_no, p.bill_date, u.name sup FROM item_serials s LEFT JOIN purchases p ON p.id = s.purchase_id LEFT JOIN suppliers u ON u.id = p.supplier_id
                 WHERE s.item_id = ? AND s.status = 'in_stock' ORDER BY s.purchase_id IS NOT NULL, s.id LIMIT 500", [$id]) : [];
        $sold = can('bills.view') ? one("SELECT COALESCE(SUM(ii.qty), 0) q, MAX(i.invoice_date) last FROM invoice_items ii JOIN invoices i ON i.id = ii.invoice_id WHERE ii.item_id = ? AND i.account_only = 0 AND i.invoice_date >= ? AND " . party_bill_sql('i.'),
                 [$id, date('Y-m-d', strtotime('-30 days'))]) : null;
        $pur = can('purchases.view');
        out(['ok' => true, 'item' => ['id' => $id, 'part' => $r['part_number'], 'name' => $r['name'], 'brand' => $r['brand'], 'category' => (string) $r['category'], 'hsn' => (string) $r['hsn_code'], 'unit' => $r['unit'], 'qty' => fqty($r['stock_qty']),
                'low_at' => fqty($r['reorder_level']), 'state' => $r['stock_qty'] <= 0 ? 'out' : ($r['stock_qty'] <= $r['reorder_level'] ? 'low' : 'ok'), 'price' => with_gst($r['sale_price'], $r['gst_rate']), 'mrp' => fnum($r['mrp']),
                'rack' => $r['rack_location'], 'gst' => fnum($r['gst_rate']), 'cost' => can('items.cost') ? with_gst($r['purchase_price'], $r['gst_rate']) : null, 'serial' => serials_ready() && !empty($r['has_serial']), 'serials_ok' => serials_ready(),
                'dealer' => with_gst($r['dealer_price'], $r['gst_rate']), 'dealer_edit' => true,   // app 1.69: shown and changed in the app
                'mrp_edit' => true,   // app 1.58: item_prices takes the MRP
                'photo' => $pic ? abs_url(item_photo_url($pic)) : null, 'sold30' => $sold ? fqty($sold['q']) : null, 'last_sold' => $sold['last'] ?? null,
                'del_ok' => delreq_can_ask('item'), 'del_direct' => true, 'del_asked' => (bool) delreq_pending('item', $id)],
             'serials' => array_map(fn($s) => ['sn' => $s['serial'], 'free' => $s['purchase_id'] === null, 'can' => serials_can_change((int) $s['purchase_id']), 'from' => $pur && $s['bill_date'] ? ['sup' => (string) $s['sup'], 'date' => $s['bill_date']] : null], $sn)]);
    }
}
