<?php
/**
 * Delete requests (migration V045). Since app 1.14 only a PURCHASE waits for review; customers, suppliers, products and
 * payments (cpay / spay) are deleted from the app at once (API delete_now: the same plan — deleted, or hidden when used —
 * logged here as a request answered by the same login). Apps before 1.14 still only ask, as described below.
 * The mobile app never deletes a purchase at once:
 * "Ask to delete" leaves the record exactly as it is (stock, dues, bills unchanged) and marks it "Delete requested"
 * on the website. The top bar shows reviewers (privilege deletions.review) how many are waiting; on the review page
 * (admin/deletions/index.php) they:
 *   - Delete for good   — only when nothing else points at the record;
 *   - Hide              — when it is already used (on bills, payments, stock moves …): active = 0, so it leaves the
 *                         lists and pickers while old bills, ledgers and reports keep working (no broken links);
 *   - Keep it           — the request is closed, the record stays.
 * A purchase whose goods are already sold (or that has returns / came from an order) can't be deleted: it is edited from the
 * app instead. The app is told so when it asks (API delete_request), so such a request no longer reaches the website. Statuses: pending → deleted / hidden / kept, or cancelled by the asker.
 */

const DELREQ_KINDS = [   // kind => [label, icon, privilege needed to ask]
    'purchase' => ['Purchase bill', 'bi-truck',     'purchases.delete'],
    'customer' => ['Customer',      'bi-person',    'customers.edit'],
    'supplier' => ['Supplier',      'bi-shop',      'suppliers.edit'],
    'item'     => ['Product',       'bi-box-seam',  'items.edit'],
    'cpay'     => ['Customer payment', 'bi-cash-coin', 'payments.delete'],   // money received from a customer (its receipt)
    'spay'     => ['Supplier payment', 'bi-cash-stack', 'payments.delete'],  // money given to (or got from) a supplier
    'bill'     => ['Bill',          'bi-receipt',   'bills.delete'],         // cancelled: goods back in stock (includes/invoice_cancel.php)
    'quote'    => ['Quotation',     'bi-file-earmark-text', 'quotes.edit'],  // quotation, proforma or delivery challan
];

/** True once migration V045 made the table. */
function delreq_ready(): bool
{
    static $ok = [];
    $k = defined('TENANT') ? (string) TENANT : '';
    if (!isset($ok[$k])) {
        try { scalar("SELECT 1 FROM delete_requests LIMIT 1"); $ok[$k] = true; } catch (PDOException $e) { $ok[$k] = false; }
    }
    return $ok[$k];
}

function delreq_can_review(): bool
{
    return delreq_ready() && can('deletions.review');
}

/** May the signed-in user ask to delete this kind? */
function delreq_can_ask(string $kind): bool
{
    if ($kind === 'quote') {   // a route user's quotation is locked once the admin saw it: route users never delete one (as How to use says)
        require_once __DIR__ . '/route_collection.php';
        if (is_route_user()) return false;
    }
    return isset(DELREQ_KINDS[$kind]) && delreq_ready() && can(DELREQ_KINDS[$kind][2]);
}

function delreq_pending_count(): int
{
    if (!delreq_ready()) return 0;
    try { return (int) scalar("SELECT COUNT(*) FROM delete_requests WHERE status = 'pending'"); } catch (PDOException $e) { return 0; }
}

/** The waiting request of one record (with the asker's name), or null. */
function delreq_pending(string $kind, int $id): ?array
{
    if (!delreq_ready()) return null;
    return one("SELECT d.*, u.name asked_by FROM delete_requests d LEFT JOIN users u ON u.id = d.requested_by
                WHERE d.kind = ? AND d.record_id = ? AND d.status = 'pending' ORDER BY d.id DESC LIMIT 1", [$kind, $id]) ?: null;
}

/** [record_id => true] of every waiting request of a kind (for list pages). */
function delreq_pending_ids(string $kind): array
{
    if (!delreq_ready()) return [];
    $out = [];
    foreach (all("SELECT record_id FROM delete_requests WHERE kind = ? AND status = 'pending'", [$kind]) as $r) $out[(int) $r['record_id']] = true;
    return $out;
}

/** The record as it is now, or null when it is gone. */
function delreq_record(string $kind, int $id): ?array
{
    $sql = [
        'purchase' => "SELECT p.*, s.name supplier FROM purchases p LEFT JOIN suppliers s ON s.id = p.supplier_id WHERE p.id = ?",
        'customer' => "SELECT * FROM customers WHERE id = ?",
        'supplier' => "SELECT * FROM suppliers WHERE id = ?",
        'item'     => "SELECT * FROM items WHERE id = ?",
        'cpay'     => "SELECT p.*, c.name party, i.invoice_no bill_no FROM customer_payments p LEFT JOIN customers c ON c.id = p.customer_id LEFT JOIN invoices i ON i.id = p.invoice_id WHERE p.id = ?",
        'spay'     => "SELECT p.*, s.name party, pu.bill_no FROM supplier_payments p LEFT JOIN suppliers s ON s.id = p.supplier_id LEFT JOIN purchases pu ON pu.id = p.purchase_id WHERE p.id = ?",
        'bill'     => "SELECT * FROM invoices WHERE id = ?",
        'quote'    => "SELECT * FROM quotations WHERE id = ?",
    ][$kind] ?? null;
    return $sql ? (one($sql, [$id]) ?: null) : null;
}

/** The parts that are not empty, with ' · ' between (safe for Tamil / Hindi names: never cuts a letter). */
function delreq_join(array $parts): string
{
    return implode(' · ', array_filter(array_map(fn($p) => trim((string) $p), $parts), 'strlen'));
}

/** Short text naming the record (kept on the request, so it still reads well after the record is gone). */
function delreq_label(string $kind, array $r): string
{
    switch ($kind) {
        case 'purchase': return delreq_join([$r['bill_no'] ?: 'Purchase #' . $r['id'], $r['supplier'] ?? '', date('d-M-Y', strtotime($r['bill_date'])), '₹' . money($r['total'])]);
        case 'customer': return $r['name'] . (trim((string) $r['phone']) !== '' ? ' · ' . $r['phone'] : '');
        case 'supplier': return $r['name'] . (trim((string) $r['phone']) !== '' ? ' · ' . $r['phone'] : '');
        case 'item':     return $r['name'] . (trim((string) $r['part_number']) !== '' ? ' · ' . $r['part_number'] : '');
        case 'cpay':
        case 'spay':
            return delreq_join([($kind === 'cpay' ? ((float) $r['amount'] < 0 ? 'Paid to ' : 'Received from ') : ((float) $r['amount'] < 0 ? 'Received from ' : 'Paid to ')) . ($r['party'] ?? ''),
                '₹' . money(abs((float) $r['amount'])) . ' ' . $r['mode'], date('d-M-Y', strtotime($r['paid_on'])), $r['bill_no'] ?? '']);
        case 'bill':     return $r['invoice_no'] . ' · ' . ($r['customer_name'] ?: 'Walk-in') . ' · ' . date('d-M-Y', strtotime($r['invoice_date'])) . ' · ₹' . money($r['total']);
        case 'quote':    return delreq_join([$r['quote_no'], $r['customer_name'], date('d-M-Y', strtotime($r['quote_date'])), '₹' . money($r['total'])]);
    }
    return '#' . ($r['id'] ?? '');
}

function delreq_url(string $kind, int $id): string
{
    if ($kind === 'cpay' || $kind === 'spay') {   // the party's page (payments are listed there)
        $r = delreq_record($kind, $id);
        if (!$r) return url($kind === 'cpay' ? 'admin/customers/index.php' : 'admin/suppliers/index.php');
        return $kind === 'cpay' ? url('admin/customers/view.php?id=' . $r['customer_id']) : url('admin/suppliers/view.php?id=' . $r['supplier_id'] . '&tab=payments');
    }
    return url([
        'purchase' => 'admin/purchases/view.php?id=',
        'customer' => 'admin/customers/view.php?id=',
        'supplier' => 'admin/suppliers/view.php?id=',
        'item'     => 'admin/items/ledger.php?id=',
        'bill'     => 'admin/invoices/view.php?id=',
        'quote'    => 'admin/quotations/view.php?id=',
    ][$kind] . $id);
}

/**
 * What still points at the record: ['3 bills', '2 payments', …]. [] = nothing, it may be deleted for good.
 * Tables an older copy doesn't have yet are skipped.
 */
function delreq_uses(string $kind, int $id): array
{
    $checks = [
        'customer' => [['invoices', 'customer_id', 'bill'], ['quotations', 'customer_id', 'quotation / challan'], ['customer_payments', 'customer_id', 'payment'],
                       ['credit_notes', 'customer_id', 'sales return'], ['customer_goods', 'customer_id', 'goods entry'], ['stock_issues', 'customer_id', 'stock issue'],
                       ['group_quote_parties', 'customer_id', 'group quote'], ['task_reminders', 'customer_id', 'reminder'], ['service_jobs', 'customer_id', 'service / warranty job']],
        'supplier' => [['purchases', 'supplier_id', 'purchase bill'], ['supplier_payments', 'supplier_id', 'payment'], ['purchase_returns', 'supplier_id', 'purchase return'],
                       ['purchase_orders', 'supplier_id', 'purchase order'], ['supplier_goods', 'supplier_id', 'goods entry'], ['task_reminders', 'supplier_id', 'reminder'], ['service_claims', 'supplier_id', 'unit sent to the company']],
        'item'     => [['invoice_items', 'item_id', 'bill line'], ['purchase_items', 'item_id', 'purchase line'], ['quotation_items', 'item_id', 'quotation line'],
                       ['credit_note_items', 'item_id', 'sales return line'], ['purchase_return_items', 'item_id', 'purchase return line'],
                       ['purchase_order_items', 'item_id', 'purchase order line'], ['customer_goods_items', 'item_id', 'goods entry line'],
                       ['supplier_goods_items', 'item_id', 'goods entry line'], ['stock_issue_items', 'item_id', 'stock issue line'],
                       ['stock_transfer_items', 'item_id', 'stock transfer line'], ['item_serials', 'item_id', 'serial number'], ['service_jobs', 'item_id', 'warranty claim'], ['service_claims', 'item_id', 'unit sent to the company'],
                       ['group_quote_lines', 'item_id', 'group quote line'], ['stock_movements', 'item_id', 'stock move']],
    ][$kind] ?? [];
    $uses = [];
    foreach ($checks as [$table, $col, $what]) {
        try { $n = (int) scalar("SELECT COUNT(*) FROM `$table` WHERE `$col` = ?", [$id]); } catch (PDOException $e) { continue; }   // table not in this copy yet
        if ($n) $uses[] = $n . ' ' . $what . ($n === 1 ? '' : 's');
    }
    $r = delreq_record($kind, $id);
    if ($r && in_array($kind, ['customer', 'supplier'], true) && abs((float) ($r['opening_balance'] ?? 0)) > 0.004) $uses[] = 'an opening balance';
    if ($r && $kind === 'item' && abs((float) $r['stock_qty']) > 0.0005) $uses[] = qty_fmt($r['stock_qty']) . ' ' . ($r['unit'] ?? '') . ' in stock';
    return $uses;
}

/**
 * What the reviewer can do now: ['do' => 'delete' | 'hide' | 'none' | 'gone', 'why' => text].
 * purchase: delete, or none (with the reason) — a purchase is never hidden.
 */
function delreq_plan(string $kind, int $id): array
{
    $r = delreq_record($kind, $id);
    if (!$r) return ['do' => 'gone', 'why' => 'It is no longer there (deleted another way).'];
    if ($kind === 'purchase') {
        require_once __DIR__ . '/purchase.php';
        $why = purchase_delete_blocked($id);
        return $why ? ['do' => 'none', 'why' => str_replace(' Edit it instead.', ' To correct it, open the bill and press Edit.', $why)]
                    : ['do' => 'delete', 'why' => 'Nothing from it is sold yet. Deleting takes its stock back out and removes it from the supplier\'s account.'];
    }
    if ($kind === 'cpay') {
        require_once __DIR__ . '/credit_notes.php';
        if (credit_notes_ready() && ($cn = scalar("SELECT note_no FROM credit_notes WHERE refund_payment_id = ?", [$id])))
            return ['do' => 'none', 'why' => 'This is the refund of sales return ' . $cn . ' — delete that credit note on the website instead, or keep it.'];
        return ['do' => 'delete', 'why' => 'Deleting it puts ₹' . money(abs((float) $r['amount'])) . ' back on ' . ($r['party'] ?? 'the customer') . '\'s balance' . ($r['bill_no'] ? ' and bill ' . $r['bill_no'] . ' is due again' : '') . '.'];
    }
    if ($kind === 'spay') return ['do' => 'delete', 'why' => 'Deleting it changes what we owe ' . ($r['party'] ?? 'the supplier') . ' by ₹' . money(abs((float) $r['amount'])) . ($r['bill_no'] ? ' (bill ' . $r['bill_no'] . ')' : '') . '.'];
    if ($kind === 'bill') {
        require_once __DIR__ . '/invoice_cancel.php';
        if ($why = invoice_cancel_blocked($r)) return ['do' => 'none', 'why' => $why];
        $xp = invoice_extra_paid($r);
        return ['do' => 'delete', 'why' => 'The bill and the payments on it are removed and the goods come back into stock. This cannot be undone.'
            . ($xp > 0 ? ' ₹' . money($xp) . ' paid extra with it stays on the customer\'s account.' : '')];
    }
    if ($kind === 'quote') {
        if ($r['status'] === 'converted') return ['do' => 'none', 'why' => 'A bill was already made from it, so it is kept.'];
        return ['do' => 'delete', 'why' => $r['doc_kind'] === 'challan' && $r['status'] !== 'rejected'
            ? 'The challan is deleted and its goods come back into stock. This cannot be undone.' : 'It is deleted for good. Stock and balances do not change.'];
    }
    require_once __DIR__ . '/day_bill.php';
    if ($kind === 'customer' && $id === (int) direct_customer_id()) return ['do' => 'none', 'why' => 'This is the account for walk-in customers. The software needs it.'];
    $uses = delreq_uses($kind, $id);
    if ($uses) {
        $bal = $kind === 'customer' ? customer_balance($id) : ($kind === 'supplier' ? supplier_balance($id) : 0.0);
        return ['do' => 'hide', 'why' => 'Already used: ' . implode(', ', $uses) . '. It will be hidden (made inactive) so old records keep working.'
            . (abs($bal) > 0.5 ? ' Its balance of ₹' . money(abs($bal)) . ' is not settled yet.' : '')];
    }
    return ['do' => 'delete', 'why' => 'Not used anywhere — it can be deleted for good.'];
}

/** New request from the app (or the website). Returns its id; one waiting request per record. */
function delreq_create(string $kind, int $id, int $userId, string $reason = '', string $via = 'app'): int
{
    if (!isset(DELREQ_KINDS[$kind])) throw new RuntimeException('This can\'t be deleted from here.');
    $r = delreq_record($kind, $id);
    if (!$r) throw new RuntimeException(DELREQ_KINDS[$kind][0] . ' not found.');
    if ($old = delreq_pending($kind, $id)) return (int) $old['id'];
    return (int) insert('delete_requests', ['kind' => $kind, 'record_id' => $id, 'label' => mb_substr(delreq_label($kind, $r), 0, 200),
        'reason' => mb_substr(trim($reason), 0, 250) ?: null, 'requested_by' => $userId ?: null, 'via' => $via, 'status' => 'pending']);
}

/** The asker changes their mind. */
function delreq_cancel(string $kind, int $id): void
{
    q("UPDATE delete_requests SET status = 'cancelled', reviewed_at = NOW() WHERE kind = ? AND record_id = ? AND status = 'pending'", [$kind, $id]);
}

/**
 * Reviewer's answer. $action: 'confirm' (delete for good, or hide when used — whatever delreq_plan() says) or 'keep'.
 * Returns a message for the page. MUST run outside a transaction (it opens its own).
 */
function delreq_review(int $reqId, string $action, int $userId, string $note = ''): string
{
    $d = one("SELECT * FROM delete_requests WHERE id = ?", [$reqId]);
    if (!$d) throw new RuntimeException('Request not found.');
    if ($d['status'] !== 'pending') throw new RuntimeException('This request was already handled.');
    $kind = $d['kind']; $id = (int) $d['record_id'];
    $close = fn(string $st) => q("UPDATE delete_requests SET status = ?, reviewed_by = ?, reviewed_at = NOW(), review_note = ? WHERE id = ?",
        [$st, $userId ?: null, mb_substr(trim($note), 0, 250) ?: null, $reqId]);
    if ($action === 'keep') { $close('kept'); return 'Kept: ' . $d['label'] . '. The request is closed.'; }
    if ($action !== 'confirm') throw new RuntimeException('Choose delete or keep.');

    $plan = delreq_plan($kind, $id);
    if ($plan['do'] === 'gone') { $close('deleted'); return 'It was already gone — request closed.'; }
    if ($plan['do'] === 'none') throw new RuntimeException($plan['why']);
    $pdo = db();
    $pdo->beginTransaction();
    try {
        if ($plan['do'] === 'hide') {
            q("UPDATE " . ['customer' => 'customers', 'supplier' => 'suppliers', 'item' => 'items'][$kind] . " SET active = 0 WHERE id = ?", [$id]);
            $close('hidden');
            $msg = 'Hidden: ' . $d['label'] . '. Its old bills and records stay as they were.';
        } else {
            delreq_delete_record($kind, $id);
            $close('deleted');
            $msg = 'Deleted for good: ' . $d['label'] . '.';
        }
        q("UPDATE delete_requests SET status = 'cancelled', reviewed_at = NOW() WHERE kind = ? AND record_id = ? AND status = 'pending' AND id <> ?", [$kind, $id, $reqId]);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        if ($kind === 'bill') invoice_cancel_files(null, true);
        throw $e;
    }
    if ($kind === 'bill') invoice_cancel_files();   // the bill's PDF goes only after the commit
    return $msg;
}

/**
 * Delete (or hide) at once, logged as a request answered by the same login (website and app). When it fails, that request
 * is closed again, so no "Delete requested" is left waiting that nobody made. Returns delreq_review()'s message.
 */
function delreq_do_now(string $kind, int $id, int $userId, string $reason, string $via, string $note): string
{
    delreq_cancel($kind, $id);   // an older request for it is answered by this
    $req = delreq_create($kind, $id, $userId, $reason, $via);
    try { return delreq_review($req, 'confirm', $userId, $note); }
    catch (Throwable $e) {
        q("UPDATE delete_requests SET status = 'cancelled', reviewed_at = NOW(), review_note = ? WHERE id = ? AND status = 'pending'", [mb_substr('Not done: ' . $e->getMessage(), 0, 250), $req]);
        throw $e;
    }
}

/** Removes an unused record and its own small rows (photos, vehicles, price history). Inside a transaction. */
function delreq_delete_record(string $kind, int $id): void
{
    $try = function (string $sql, array $p) { try { q($sql, $p); } catch (PDOException $e) { /* table not in this copy yet */ } };
    switch ($kind) {
        case 'bill':
            require_once __DIR__ . '/invoice_cancel.php';
            invoice_cancel(delreq_record('bill', $id));
            return;
        case 'quote':
            $r = delreq_record('quote', $id);
            require_once __DIR__ . '/sales_docs.php';
            if ($r['doc_kind'] === 'challan' && $r['status'] !== 'rejected') challan_stock($id, -1, 'Delivery challan deleted:');
            $try("DELETE FROM quotation_files WHERE quotation_id = ?", [$id]);
            q("DELETE FROM quotation_items WHERE quotation_id = ?", [$id]);
            q("DELETE FROM quotations WHERE id = ?", [$id]);
            return;
        case 'purchase':
            require_once __DIR__ . '/purchase.php';
            delete_purchase($id);
            return;
        case 'customer':
            if (delreq_uses('customer', $id)) throw new RuntimeException('This customer is used now — hide instead.');
            $try("DELETE FROM party_files WHERE party_type = 'customer' AND party_id = ?", [$id]);
            $try("DELETE FROM service_reminders WHERE customer_id = ?", [$id]);
            $try("DELETE FROM reminder_log WHERE customer_id = ?", [$id]);
            $try("DELETE FROM customer_vehicles WHERE customer_id = ?", [$id]);
            $try("UPDATE suppliers SET customer_id = NULL WHERE customer_id = ?", [$id]);
            q("DELETE FROM customers WHERE id = ?", [$id]);
            return;
        case 'supplier':
            if (delreq_uses('supplier', $id)) throw new RuntimeException('This supplier is used now — hide instead.');
            $try("DELETE FROM party_files WHERE party_type = 'supplier' AND party_id = ?", [$id]);
            $try("UPDATE items SET supplier_id = NULL WHERE supplier_id = ?", [$id]);
            $try("UPDATE item_price_changes SET supplier_id = NULL WHERE supplier_id = ?", [$id]);
            q("DELETE FROM suppliers WHERE id = ?", [$id]);
            return;
        case 'cpay':   // same as the website's Delete on the customer's Payments tab
            $p = one("SELECT * FROM customer_payments WHERE id = ?", [$id]);
            q("DELETE FROM customer_payments WHERE id = ?", [$id]);
            require_once __DIR__ . '/payment_files.php';
            payment_files_drop('customer');
            if ($p && $p['invoice_id']) { refresh_invoice_status((int) $p['invoice_id']); q("UPDATE invoices SET updated_at = NOW() WHERE id = ?", [$p['invoice_id']]); }
            return;
        case 'spay':   // same as the website's Delete on the supplier's Payments tab
            $p = one("SELECT * FROM supplier_payments WHERE id = ?", [$id]);
            if ($p && $p['purchase_id'] && $p['amount'] > 0) q("UPDATE purchases SET paid_amount = GREATEST(0, paid_amount - ?) WHERE id = ?", [$p['amount'], $p['purchase_id']]);
            q("DELETE FROM supplier_payments WHERE id = ?", [$id]);
            require_once __DIR__ . '/payment_files.php';
            payment_files_drop('supplier');
            return;
        case 'item':
            if (delreq_uses('item', $id)) throw new RuntimeException('This product is used now — hide instead.');
            $try("DELETE FROM offers WHERE item_id = ?", [$id]);
            $try("DELETE FROM item_price_changes WHERE item_id = ?", [$id]);
            $try("DELETE FROM godown_stock WHERE item_id = ?", [$id]);
            q("DELETE FROM items WHERE id = ?", [$id]);
            require_once __DIR__ . '/item_photos.php';
            item_photos_drop($id);
            return;
    }
    throw new RuntimeException('Unknown kind.');
}

/** Red "Delete requested" mark for list pages. */
function delreq_badge(): string
{
    return ' <span class="badge bg-danger-subtle text-danger border border-danger-subtle" title="Asked to delete from the app — waiting for review"><i class="bi bi-trash3"></i> Delete requested</span>';
}

/** Warning strip on a record's own page while a request waits. */
function delreq_banner(string $kind, int $id): string
{
    $d = delreq_pending($kind, $id);
    if (!$d) return '';
    $who = trim((string) ($d['asked_by'] ?? '')) ?: 'someone';
    return '<div class="alert alert-danger d-flex flex-wrap align-items-center gap-2 py-2"><i class="bi bi-trash3-fill"></i><div class="flex-grow-1">'
        . '<b>Delete requested</b> by ' . e($who) . ' from the ' . ($d['via'] === 'web' ? 'website' : 'app') . ' on ' . date('d-M-Y h:i A', strtotime($d['requested_at']))
        . ($d['reason'] ? ' — “' . e($d['reason']) . '”' : '') . '. Nothing is changed until it is reviewed.</div>'
        . (delreq_can_review() ? '<a class="btn btn-sm btn-danger" href="' . url('admin/deletions/index.php#req' . (int) $d['id']) . '">Review</a>' : '')
        . '</div>';
}

// ---------------------------------------------------------------- Delete on the website's own pages

/** A purchase is deleted at once only by someone who may review deletes; anyone else asks. The rest is deleted at once, as in the app. */
function delreq_direct(string $kind): bool { return $kind !== 'purchase' || delreq_can_review(); }

/** POST delete_record / show_record of a record's page. Call it after the page checked that this login may see the record. */
function delreq_web_post(string $kind, int $id, string $list, int $userId): void
{
    $a = $_SERVER['REQUEST_METHOD'] === 'POST' ? (string) post('action') : '';
    if ($a !== 'delete_record' && $a !== 'show_record') return;
    $page = substr(delreq_url($kind, $id), strlen(url('')));
    if ($kind === 'item') $page = 'admin/items/view.php?id=' . $id;
    if (!delreq_can_ask($kind)) { flash('Your role may not delete this. Ask the admin of your shop.', 'danger'); redirect($page); }
    if ($a === 'show_record') {
        if ($t = ['customer' => 'customers', 'supplier' => 'suppliers', 'item' => 'items'][$kind] ?? '') { q("UPDATE $t SET active = 1 WHERE id = ?", [$id]); flash('It is back in the lists.'); }
        redirect($page);
    }
    try {
        $plan = delreq_plan($kind, $id);
        if ($plan['do'] === 'none') throw new RuntimeException($plan['why']);
        if (!delreq_direct($kind)) {
            delreq_create($kind, $id, $userId, (string) post('reason'), 'web');
            flash('Sent for review: the admin confirms it in Delete requests.', 'info');
            redirect($page);
        }
        flash(e(delreq_do_now($kind, $id, $userId, (string) post('reason'), 'web', 'Deleted on the website')), 'warning');
    } catch (PDOException $e) { throw $e; } catch (RuntimeException $e) { flash(e($e->getMessage()), 'danger'); redirect($page); }
    redirect($list);
}

/** Round Delete button for a "+" sheet, or null. */
function delreq_round(string $kind): ?array
{
    return delreq_can_ask($kind) ? ['bi-trash3', 'Delete', 'red', '', 'data-ua-open="#delSheet"'] : null;
}

/** The box behind Delete: what will happen, then the button. '' when this login may not. */
function delreq_web_sheet(string $kind, int $id): string
{
    if (!delreq_can_ask($kind)) return '';
    $plan = delreq_plan($kind, $id); $direct = delreq_direct($kind);
    $h = '<p>' . e($plan['why']) . '</p>';
    if (in_array($plan['do'], ['delete', 'hide'], true)) {
        $h .= ($direct ? '' : '<p class="small text-muted">Nothing changes now. The admin confirms it in Delete requests.</p>')
            . '<form method="post">' . csrf_field() . '<input type="hidden" name="action" value="delete_record">'
            . '<label class="form-label" for="delWhy">Reason (optional)</label><input class="form-control mb-3" id="delWhy" name="reason" maxlength="250" autocomplete="off">'
            . '<button class="btn btn-danger w-100"><i class="bi ' . ($plan['do'] === 'hide' ? 'bi-eye-slash' : 'bi-trash3') . '"></i> '
            . ($direct ? ($plan['do'] === 'hide' ? 'Hide it' : 'Yes, delete') : 'Ask to delete') . '</button></form>';
    }
    return ua_modal('delSheet', 'Delete this ' . strtolower(DELREQ_KINDS[$kind][0]) . '?', $h . '<button type="button" class="btn btn-light w-100 mt-2" data-bs-dismiss="modal">Keep it</button>');
}

/** Strip on the page of a hidden customer / supplier / product, with Show again. */
function delreq_hidden_strip(string $kind, array $r): string
{
    if ((int) ($r['active'] ?? 1) === 1) return '';
    return '<div class="alert alert-warning d-flex flex-wrap align-items-center gap-2 py-2"><i class="bi bi-eye-slash"></i><div class="flex-grow-1">Hidden: it is not in the lists and cannot be chosen on new bills. Old records stay.</div>'
        . (delreq_can_ask($kind) ? '<form method="post">' . csrf_field() . '<input type="hidden" name="action" value="show_record"><button class="btn btn-sm btn-outline-primary"><i class="bi bi-eye"></i> Show again</button></form>' : '') . '</div>';
}
