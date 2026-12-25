<?php
$id = (int) ($_GET['id'] ?? 0);   // set = edit an existing bill
$PAGE_TITLE = $id ? 'Edit Bill' : 'New Bill';
$NAV = 'invoices';
require_once __DIR__ . '/../../includes/header.php';
require_once __DIR__ . '/../../includes/books.php';   // the account money is received in (merchant QR)
require_once __DIR__ . '/../../includes/invoice_calc.php';
require_once __DIR__ . '/../../includes/serials.php';
require_once __DIR__ . '/../../includes/bill_files.php';   // photos on the bill (warranty card …)
need($id ? 'bills.edit' : 'bills.create');

$customers = all("SELECT id, name, customer_type, day_bill, phone, whatsapp, gstin, state_code, vehicle_no FROM customers WHERE active = 1 AND " . party_sql('customer', 'id') . " ORDER BY " . customer_last_activity_sql() . " DESC, name");   // recently active first
$preCust = (int) get('customer_id');
// customers with an advance (they paid us before): a new bill is taken from it, not paid again in cash. Negative = they owe us
require_once APP_ROOT . '/includes/credit_notes.php';
$advances = array_column(all("SELECT c.id, -ROUND(c.opening_balance + COALESCE(i.billed, 0) - COALESCE(i.paid, 0) - COALESCE(p.paid, 0) - COALESCE(g.goods, 0) - COALESCE(cn.cn, 0), 2) AS adv
    FROM customers c
    LEFT JOIN (SELECT customer_id, SUM(total) billed, SUM(paid_amount) paid FROM invoices GROUP BY customer_id) i ON i.customer_id = c.id
    LEFT JOIN (SELECT customer_id, SUM(amount) paid FROM customer_payments GROUP BY customer_id) p ON p.customer_id = c.id
    LEFT JOIN (SELECT customer_id, SUM(total) goods FROM customer_goods GROUP BY customer_id) g ON g.customer_id = c.id
    " . credit_notes_join_sql() . "
    WHERE c.active = 1
    HAVING ABS(adv) > 0.5"), 'adv', 'id');
$companyStateCode = setting('company_state_code', '33');
require_once __DIR__ . '/../../includes/day_bill.php';
$directId = direct_customer_id();
if ($n = close_stale_day_bills(today(), (int) $U['id'])) flash("Closed $n earlier day bill" . ($n > 1 ? 's' : '') . ' for direct customers.', 'info');

// Edit: bill number, date, customer and bill type stay as they are; lines, discounts, notes and payment can change.
$edit = $id ? one("SELECT * FROM invoices WHERE id = ?", [$id]) : null;
party_guard_bill($edit ?: null);
if ($id && !$edit) { flash('Bill not found', 'danger'); redirect('admin/invoices/index.php'); }
$editDayBill = $edit && $edit['day_bill_id'] ? one("SELECT * FROM day_bills WHERE id = ?", [$edit['day_bill_id']]) : null;
$editLater = $edit ? (float) scalar("SELECT COALESCE(SUM(amount),0) FROM customer_payments WHERE invoice_id = ?", [$id]) : 0;   // collected after billing
if ($edit) $preCust = (int) $edit['customer_id'];
if ($edit) {
    require_once __DIR__ . '/../../includes/credit_notes.php';
    if (invoice_credit_notes($id)) {   // its lines are referred to by the returns: editing would lose what came back
        flash('This bill has sales returns (credit notes), so it cannot be edited. Make another sales return or a new bill instead.', 'warning');
        redirect('admin/invoices/view.php?id=' . $id);
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $lines = []; $lineErr = [];
    foreach ((array) post('desc', []) as $i => $desc) {
        $desc = trim($desc);
        $qty  = num(post('qty')[$i] ?? 0);
        if ($desc === '') continue;   // an empty row
        // a filled row that cannot be billed: say which and why (it used to be dropped without a word)
        $n = 'Line ' . (count($lines) + count($lineErr) + 1) . ' (' . e(mb_strimwidth($desc, 0, 40, '…')) . ')';
        $rateIn = num(post('rate')[$i] ?? 0); $discIn = num(post('disc')[$i] ?? 0); $gstIn = num(post('gst')[$i] ?? 0);
        $why = match (true) {
            $qty <= 0 => 'the quantity must be more than 0 — or delete the line',
            $qty > 1000000 => 'the quantity is too large',
            $rateIn < 0 => 'the rate cannot be below 0',
            $rateIn > 100000000 => 'the rate is too large',
            $discIn < 0 => 'the discount cannot be below 0',
            !gst_rate_ok($gstIn) => 'GST ' . e((string) $gstIn) . ' % is not a GST rate',
            mb_strlen($desc) > 255 => 'the description is too long (255 characters at most)',
            default => null,
        };
        if ($why) { $lineErr[] = "$n: $why."; continue; }
        $lines[] = [
            'item_id' => (int) (post('item_id')[$i] ?? 0) ?: null,
            'pn'   => trim(post('pn')[$i] ?? ''),
            'desc' => $desc,
            'hsn'  => trim(post('hsn')[$i] ?? ''),
            'qty'  => $qty,
            'rate' => num(post('rate')[$i] ?? 0),
            'disc' => num(post('disc')[$i] ?? 0),
            'gst'  => num(post('gst')[$i] ?? 0),
            // "Save as new price": '' / 'retail' / 'dealer' — the typed rate becomes the product's price
            'set_price' => in_array(post('set_price')[$i] ?? '', ['retail', 'dealer'], true) ? post('set_price')[$i] : '',
            'serials' => (string) (post('serials')[$i] ?? ''),   // battery … serial numbers (includes/serials.php)
        ];
    }
    $errors = $lineErr;
    if (!$lines && !$lineErr) $errors[] = 'Add at least one line item.';

    if ($edit) {
        $custId = $edit['customer_id'] ? (int) $edit['customer_id'] : null;
        $custName = $edit['customer_name']; $custPhone = $edit['customer_phone'];
        $type = $edit['invoice_type'];
        $isInter = post('is_interstate') ? 1 : 0;
        if ($editDayBill) $isInter = 0;
    } else {
        // resolve customer
        $custId = (int) post('customer_id') ?: null;
        $custName = trim(post('customer_name'));
        $custPhone = trim(post('customer_phone'));
        // the customer typed on the bill: same checks as the customer form (includes/validate.php)
        [$cp, $why] = v_phone($custPhone, 'Customer phone');
        if ($why) $errors[] = e($why); elseif ($cp) $custPhone = $cp;
        [$cg, $why] = v_gstin(post('customer_gstin'));
        if ($why && !$custId && post('save_customer')) $errors[] = e('Customer ' . $why);
        if (mb_strlen($custName) > 150) $errors[] = 'Customer name is too long — 150 characters at most.';
        if (!$custId && $custName !== '' && post('save_customer') && !$errors) {
            $custId = insert('customers', [
                'name' => $custName, 'phone' => $custPhone ?: null, 'whatsapp' => $custPhone && preg_match('/^[6-9]\d{9}$/', $custPhone) ? $custPhone : null,
                'gstin' => $cg, 'state_code' => $cg ? substr($cg, 0, 2) : null, 'vehicle_no' => strtoupper(trim(post('vehicle_no'))) ?: null,
                'customer_type' => post('new_dealer') ? 'dealer' : 'retail',
                'legal_name' => trim(post('customer_legal_name')) ?: null,
            ]);
            party_map_new('customer', (int) $custId);
        }
        if ($custId) {
            $c = one("SELECT * FROM customers WHERE id = ?", [$custId]);
            $custName = $c['name']; $custPhone = $c['whatsapp'] ?: $c['phone'];
        }
        $isInter = post('is_interstate') ? 1 : 0;
        $type = post('invoice_type') === 'non_gst' || !gst_on() ? 'non_gst' : 'gst';   // GST billing off (Settings): cash bills only
        if (is_direct_sale($custId, $type)) $isInter = 0;   // day-bill receipts: over-the-counter B2C sale, always CGST + SGST
    }
    // late bill: GST bill dated in a month already filed (always), or ticked for an earlier month
    $billDate = !$edit && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) post('invoice_date')) && strtotime(post('invoice_date')) ? post('invoice_date') : today();
    $late = !$edit && $type === 'gst' && $billDate < date('Y-m-01') && (gst_month_filed($billDate) || post('late_bill'));
    if ($late && $billDate > today()) $late = false;
    if ($late && !gst_late_ready()) {
        $errors[] = 'Late bills need a database update first: run  php tools/migrate.php  on the server (it takes a backup), then save again.';
    }
    if (!$edit && ($lim = edition_limit_msg('invoices'))) $errors[] = $lim;   // Demo: only the first 2 bills
    $incl = post('prices_include_gst') && $type === 'gst' ? 1 : 0;   // rates typed including GST (cash bills have no GST)
    $vehicleNo = mb_substr(strtoupper(trim((string) post('vehicle_no'))), 0, 20) ?: null;   // transport details (Tally-style bill)
    $lrNo = mb_substr(trim((string) post('lr_no')), 0, 40) ?: null;
    if (serials_imei()) { $vehicleNo = $edit['vehicle_no'] ?? null; $lrNo = $edit['lr_no'] ?? null; }   // mobile phone shop: no transport fields on the form, keep what was there
    $orderDate = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) post('order_date')) && strtotime(post('order_date')) ? post('order_date') : null;
    $custNote = $custId && (int) $custId === $directId ? (mb_substr(trim(preg_replace('/\s+/', ' ', (string) post('customer_note'))), 0, 200) ?: null) : null;

    if (!$errors) {
        $pdo = db();
        $pdo->beginTransaction();
        try {
            // product prices to update from this bill (rate as typed, before the incl-GST conversion below)
            $priceUpdates = [];
            foreach ($lines as $l) {
                if ($l['set_price'] && $l['item_id'] && can('bills.price_save')) $priceUpdates[] = [(int) $l['item_id'], $l['set_price'], $l['rate']];
            }
            [$lines, $tot] = compute_bill($lines, $type, (bool) $incl, (bool) $isInter, num(post('extra_discount')));
            $roundedTotal = $tot['total'];

            if ($edit) {
                $invId = $id;
                $invNo = $edit['invoice_no'];
                q("SELECT id FROM invoices WHERE id = ? FOR UPDATE", [$invId]);
                // "paid at billing" can change; payments collected later stay. Never more paid than the new total.
                $paid = max(0, min(num(post('paid_amount')), $roundedTotal - $editLater));
                $old = [];
                foreach (all("SELECT item_id, qty FROM invoice_items WHERE invoice_id = ? AND item_id IS NOT NULL", [$invId]) as $li) {
                    $old[(int) $li['item_id']] = ($old[(int) $li['item_id']] ?? 0) + (float) $li['qty'];
                }
                $new = [];
                foreach ($lines as $l) if ($l['item_id']) $new[(int) $l['item_id']] = ($new[(int) $l['item_id']] ?? 0) + $l['qty'];
                // stock moves only by the difference per product
                foreach ($old + $new as $iid => $_) {
                    $back = round(($old[$iid] ?? 0) - ($new[$iid] ?? 0), 3);
                    if (abs($back) < 0.0005) continue;
                    move_stock($iid, $back, $back > 0 ? 'sale_return' : 'sale', 'invoice', $invId, 'Bill ' . $invNo . ' edited');
                }
                q("DELETE FROM invoice_items WHERE invoice_id = ?", [$invId]);
                serials_release_invoice($invId);   // its serials back to stock; the lines below take theirs again
                q("UPDATE invoices SET " . implode(', ', array_map(fn($k) => "$k = ?", array_keys($tot))) .
                  ", is_interstate = ?, prices_include_gst = ?, order_date = ?, vehicle_no = ?, lr_no = ?, paid_amount = ?, payment_mode = ?, notes = ?, customer_note = ?, updated_at = NOW() WHERE id = ?",
                  [...array_values($tot), $isInter, $incl, $orderDate, $vehicleNo, $lrNo, $paid, post('payment_mode') ?: $edit['payment_mode'] ?: 'Cash',
                   trim(post('notes')) ?: null, $custNote, $invId]);
                foreach ($lines as $l) insert('invoice_items', bill_line_row($invId, $l, $type));
                $snWarn = serials_sell_invoice($invId, $edit['invoice_date']);
                bill_account_set((int) $invId, pay_account_input('post'));
                refresh_invoice_status($invId);
            } else {
                // DIRECT CUSTOMERS: a receipt (26A, 26B …) of the day bill; everyone else: the next GST bill number
                // late bill: its own number after that date's last bill (…/12LT001); never joins a day bill
                $dayBill = !$late && is_direct_sale($custId, $type) ? open_day_bill($billDate, (int) $U['id']) : null;
                $invNo = $late ? next_late_invoice_no(setting('invoice_prefix', 'VEN'), $billDate)
                    : ($dayBill ? next_receipt_no($dayBill)
                    : ($type === 'gst'
                        ? next_invoice_no(setting('invoice_prefix', 'VEN'), $billDate)
                        : next_doc_no('invoices', 'invoice_no', setting('invoice_prefix', 'VEN') . '/C')));
                require_once APP_ROOT . '/includes/customer_ledger.php';
                [$paid, $oldFirst] = bill_paid_split($custId ? (int) $custId : null, num(post('paid_amount')), $roundedTotal, (string) post('paid_for'));   // for this bill, or the old dues first

                $invId = insert('invoices', [
                    'invoice_no' => $invNo, 'invoice_type' => $type, 'day_bill_id' => $dayBill['id'] ?? null,
                    'customer_id' => $custId, 'customer_name' => $custName ?: 'Walk-in', 'customer_phone' => $custPhone ?: null,
                    'invoice_date' => $billDate,
                    'order_date'   => $orderDate,
                    'vehicle_no'   => $vehicleNo, 'lr_no' => $lrNo,
                    'is_interstate' => $isInter, 'prices_include_gst' => $incl,
                ] + $tot + [
                    'paid_amount' => $paid, 'payment_mode' => $oldFirst > 0 && $paid < 0.01 ? 'Credit' : (post('payment_mode') ?: 'Cash'),
                    'status' => $paid <= 0 ? 'unpaid' : ($paid + 0.01 >= $roundedTotal ? 'paid' : 'partial'),
                    'notes' => trim(post('notes')) ?: null,
                    'customer_note' => $custNote,
                    'created_by' => $U['id'],
                ] + ($late ? ['gst_period' => gst_late_period()] : []));   // late bill: reported in this month's GST, not the filed month

                foreach ($lines as $l) {
                    insert('invoice_items', bill_line_row($invId, $l, $type));
                    if ($l['item_id']) {
                        move_stock((int) $l['item_id'], -$l['qty'], 'sale', 'invoice', $invId, 'Bill ' . $invNo);
                    }
                }
                bill_account_set((int) $invId, $billAcc = pay_account_input('post'));   // merchant QR or a bank account
                $snWarn = serials_sell_invoice((int) $invId, $billDate);
                $extraMsg = bill_extra_paid($custId ? (int) $custId : null, num(post('paid_amount')), $roundedTotal, (string) post('payment_mode'), $billDate, $invNo, (int) $U['id'], $oldFirst, false, bill_account_for((string) post('payment_mode'), $billAcc));   // more than the bill: to the old balance

                // optional service reminder
                if (post('rem_type') && $custId) {
                    $months = max(1, (int) post('rem_months') ?: 3);
                    insert('service_reminders', [
                        'customer_id' => $custId, 'invoice_id' => $invId,
                        'service_type' => post('rem_type'),
                        'vehicle_no' => strtoupper(trim(post('vehicle_no'))) ?: ($c['vehicle_no'] ?? null),
                        'last_service_date' => post('invoice_date') ?: today(),
                        'due_date' => date('Y-m-d', strtotime("+$months months", strtotime(post('invoice_date') ?: today()))),
                        'note' => 'Auto-created from bill ' . $invNo,
                        'created_by' => $U['id'],
                    ]);
                }
            }

            // offers (buy N get M free): the free goods go out of stock as a free entry linked to this bill and customer
            require_once __DIR__ . '/../../includes/stock_ops.php';
            $freeGiven = [];
            if (post('apply_offers', '1') !== '0') $freeGiven = apply_bill_offers((int) $invId, (int) $U['id']);
            else remove_invoice_free((int) $invId, true);

            $changedPrices = [];
            foreach ($priceUpdates as [$pid, $ptype, $typed]) {
                if ($ch = save_item_price_from_bill($pid, $ptype, $typed, (bool) $incl, (int) $invId)) $changedPrices[] = $ch;
            }

            $pdo->commit();
            // photos on the bill (warranty card …): after the bill is safe, so a bad photo never loses the bill
            require_once APP_ROOT . '/includes/bill_files.php';
            [$nPh, $badPh] = bill_files_save_upload((int) $invId, 'bill_photos', (int) $U['id']);
            foreach ($badPh as $b) flash('Photo not added — ' . e($b), 'warning');
            foreach ($extraMsg ?? [] as $m) flash(e($m), 'info');
            if ($edit && num(post('paid_amount')) > $paid + 0.01) flash('Only ' . inr($paid) . ' is kept as paid on this bill. Enter the extra ' . inr(num(post('paid_amount')) - $paid) . ' with Receive payment on the customer\'s page.', 'warning');
            if (!empty($snWarn)) flash('<i class="bi bi-upc-scan"></i> Serial numbers: ' . e(implode(' · ', $snWarn)) . '.', 'warning');
            if ($freeGiven) {
                flash('<i class="bi bi-gift-fill"></i> Offer — given free: ' . implode(', ', array_map(fn($f) => '<strong>' . e($f[0]) . '</strong> × ' . qty_fmt($f[1]), $freeGiven))
                    . '. Hand these over with the bill.', 'info');
            }
            if ($changedPrices) {
                flash('<i class="bi bi-tag-fill"></i> New price saved: ' . implode(', ', array_map(
                    fn($c) => '<strong>' . e($c[0]) . '</strong> ' . ($c[1] === 'dealer' ? biz('dealer') : 'Retail') . ' ' . inr($c[2]) . ' incl. GST', $changedPrices)), 'info');
            }
            if ($edit) {
                require_once __DIR__ . '/../../includes/invoice_pdf.php';
                delete_invoice_pdf($edit);   // old A4 + receipt PDFs; they are rebuilt from the new lines
                flash('Bill ' . $invNo . ' updated.' . ($editLater > $roundedTotal + 0.01
                    ? ' Note: ₹' . money($editLater) . ' was already collected against it — more than the new total ₹' . money($roundedTotal) . '.' : ''),
                    $editLater > $roundedTotal + 0.01 ? 'warning' : 'success');
                try {
                    if ($editDayBill && $editDayBill['status'] === 'closed') save_day_bill_pdf((int) $editDayBill['id']);   // the day's GST bill changes too
                    elseif (!$editDayBill) save_invoice_pdf($invId);
                } catch (Throwable $pe) {
                    flash('Bill saved, but its PDF could not be saved: ' . $pe->getMessage(), 'warning');
                }
                redirect('admin/invoices/view.php?id=' . $invId);
            }
            $quick = post('after') === 'quick';   // sent from the Quick Bill screen: go back there, ready for the next bill
            if ($dayBill) {
                if ($quick) redirect('admin/invoices/quick.php?saved=' . $invId);
                flash('Receipt ' . $invNo . ' saved — it joins the day bill ' . $dayBill['invoice_no'] . ' (GST bill for direct customers, made when the day is closed).');
                redirect('admin/invoices/view.php?id=' . $invId . '&receipt=1');
            }
            flash($late ? 'Late bill ' . $invNo . ' created, dated ' . date('d-M-Y', strtotime($billDate)) . ' — it is reported in the '
                          . date('F Y', strtotime(gst_late_period() . '-01')) . ' GST return (Previous-period bills), not in '
                          . date('F Y', strtotime($billDate)) . '.' : 'Bill ' . $invNo . ' created.');
            try {
                require_once __DIR__ . '/../../includes/invoice_pdf.php';
                save_invoice_pdf((int) $invId);
            } catch (Throwable $pe) {
                flash('Bill saved, but its PDF could not be saved: ' . $pe->getMessage(), 'warning');
            }
            redirect($quick ? 'admin/invoices/quick.php?saved=' . $invId : 'admin/invoices/view.php?id=' . $invId);
        } catch (Throwable $ex) {
            $pdo->rollBack();
            flash('Error: ' . $ex->getMessage(), 'danger');
            if ($edit) redirect('admin/invoices/edit.php?id=' . $id);
            if (post('after') === 'quick') redirect('admin/invoices/quick.php');   // the quick screen keeps its cart as a draft
        }
    } else {
        foreach ($errors as $er) flash($er, 'danger');
        if ($edit) redirect('admin/invoices/edit.php?id=' . $id);
        if (post('after') === 'quick') redirect('admin/invoices/quick.php');
    }
}
if ($edit) [$editRows, $editExtra] = bill_form_lines($edit, all("SELECT * FROM invoice_items WHERE invoice_id = ? ORDER BY id", [$id]));
if ($edit && serials_ready()) {   // serial numbers of the saved lines (products with "Has serial numbers")
    $snItems = array_column(all("SELECT id FROM items WHERE has_serial = 1"), 'id', 'id');
    $snLines = all("SELECT item_id, serials FROM invoice_items WHERE invoice_id = ? ORDER BY id", [$id]);
    foreach ($editRows as $k => &$er) {
        $er['has_sn'] = isset($snItems[(int) ($er['iid'] ?: 0)]) || (serials_all_lines() && $er['iid']) || (string) ($snLines[$k]['serials'] ?? '') !== '';
        $er['sn'] = (string) ($snLines[$k]['serials'] ?? '');
    }
    unset($er);
}
?>
<?php if ($edit): ?>
<h4 class="mb-1">Edit Bill <?= e($edit['invoice_no']) ?></h4>
<p class="text-muted small mb-3">Add, remove or change items. Bill number, date and customer stay the same; stock is adjusted by the difference.
  <?php if ($editDayBill && $editDayBill['status'] === 'closed'): ?><br><span class="text-warning-emphasis"><i class="bi bi-exclamation-triangle"></i>
  This receipt is part of the closed day bill <?= e($editDayBill['invoice_no']) ?> — its GST bill will be rebuilt with these changes.</span><?php endif; ?></p>
<?php else: ?>
<h4 class="mb-3">New Bill</h4>
<?php endif; ?>
<?= $edit ? '' : ua_paid_for_sheet() ?>
<form method="post" class="card" id="billForm" enctype="multipart/form-data"><div class="card-body"><input type="hidden" name="paid_for" id="paidFor" value="bill">
  <?= csrf_field() ?>
  <div class="row g-3 mb-2">
    <div class="col-md-3"><label class="form-label">Bill Type</label>
      <select class="form-select" name="invoice_type" id="invType"<?= $edit ? ' disabled' : '' ?>>
        <?php if ($edit ? $edit['invoice_type'] === 'gst' : gst_on()): ?><option value="gst">GST Invoice</option><?php endif; ?>
        <?php if (!$edit || $edit['invoice_type'] === 'non_gst'): ?><option value="non_gst"<?= !$edit && get('type') === 'cash' ? ' selected' : '' ?>>Cash Bill (no GST)</option><?php endif; ?>
      </select></div>
    <?php if ($edit): ?>
    <div class="col-md-2"><label class="form-label">Date</label><input type="text" class="form-control" value="<?= date('d-M-Y', strtotime($edit['invoice_date'])) ?>" readonly disabled title="The bill date does not change"></div>
    <?php else: ?>
    <div class="col-md-2"><label class="form-label">Date</label><input type="date" class="form-control" name="invoice_date" id="invDate" value="<?= today() ?>">
      <div class="form-check mt-1 d-none" id="lateWrap"><input type="checkbox" class="form-check-input" name="late_bill" value="1" id="lateBill">
        <label class="form-check-label small fw-semibold" for="lateBill">Late bill</label>
        <div class="form-text mt-0" id="lateHint"></div></div></div>
    <?php endif; ?>
    <div class="col-md-2"><label class="form-label" title="Customer order date">Order Date</label><input type="date" class="form-control" name="order_date" value="<?= e($edit['order_date'] ?? '') ?>" data-optional>
      <div class="form-text">Customer's order · optional</div></div>
    <div class="col-md-5">
      <div class="form-check form-switch mt-2 gstopt"><input type="checkbox" class="form-check-input" name="prices_include_gst" id="inclGst" role="switch"<?= $edit && $edit['prices_include_gst'] ? ' checked' : '' ?>>
        <label class="form-check-label fw-semibold" for="inclGst">Rates include GST</label>
        <small class="text-muted" id="inclHint"></small></div>
      <div class="form-check"><input type="checkbox" class="form-check-input" name="is_interstate" id="inter"<?= $edit && $edit['is_interstate'] ? ' checked' : '' ?><?= $editDayBill ? ' disabled title="Day-bill receipts are always CGST + SGST"' : '' ?>>
        <label class="form-check-label" for="inter">Inter-state sale (charge IGST instead of CGST+SGST)</label></div>
    </div>
  </div>

  <div class="row g-3 mb-3 align-items-end">
    <div class="col-md-4"><label class="form-label">Customer</label>
      <select class="form-select js-search" name="customer_id" id="custSelect"<?= $edit ? ' disabled' : '' ?>>
        <?php if ($edit):   // the customer stays: only this bill's customer is listed
          $ec = $edit['customer_id'] ? one("SELECT id, name, customer_type, day_bill, phone, whatsapp, gstin, state_code, vehicle_no FROM customers WHERE id = ?", [$edit['customer_id']]) : null;
          $customers = $ec ? [$ec] : []; ?>
        <?php if (!$ec): ?><option value=""><?= e($edit['customer_name']) ?></option><?php endif; ?>
        <?php else: ?>
        <option value="">Walk-in / New</option>
        <?php endif; ?>
        <?php require_once APP_ROOT . '/includes/vehicles.php'; $vehMap = customer_vehicles_map(array_column($customers, 'id')); ?>
        <?php $dueOf = party_due_options('customer'); foreach ($customers as $c): ?>
          <option value="<?= $c['id'] ?>"<?= $dueOf($c['id']) ?> data-vehicles="<?= e(implode('|', $vehMap[(int) $c['id']] ?? [])) ?>" data-phone="<?= e($c['whatsapp'] ?: $c['phone']) ?>" data-state="<?= e($c['state_code']) ?>" data-vehicle="<?= e($c['vehicle_no']) ?>" data-type="<?= e($c['customer_type']) ?>" data-daybill="<?= $c['day_bill'] && trim((string) $c['gstin']) === '' ? 1 : 0 ?>" data-adv="<?= max(0, (float) ($advances[(int) $c['id']] ?? 0)) ?>" data-due="<?= max(0, -(float) ($advances[(int) $c['id']] ?? 0)) ?>" <?= $preCust === (int) $c['id'] ? 'selected' : '' ?>>
            <?= e($c['name']) ?><?= $c['customer_type'] === 'dealer' ? ' [' . biz('dealer') . ']' : '' ?><?= $c['phone'] ? ' · ' . e($c['phone']) : '' ?>
          </option>
        <?php endforeach; ?>
      </select>
      <div class="small mt-1">Price list: <span id="priceTypeBadge"></span> <span id="repriceNote" class="text-muted"></span></div>
      <?php
        $openDb = one("SELECT * FROM day_bills WHERE bill_date = ? AND status = 'open' ORDER BY id DESC LIMIT 1", [today()]);
        $nextRcpt = $openDb ? $openDb['invoice_no'] . receipt_suffix((int) $openDb['next_seq'])
                            : next_invoice_no(setting('invoice_prefix', 'VEN'), today()) . 'A';   // first receipt of a new day bill
      ?>
      <div class="small mt-1 d-none" id="directNote"><span class="badge badge-soft-warning">Direct sale</span>
        Saved as receipt <strong><?= e($nextRcpt) ?></strong>; merged into one GST bill when the day is closed
        (<a href="<?= url('admin/invoices/day_bills.php') ?>" target="_blank">Day Bills</a>).</div>
    </div>
    <div class="col-md-4 d-none" id="custNoteWrap"><label class="form-label">Customer Note <span class="fw-normal text-muted">(printed under DIRECT CUSTOMERS)</span></label>
      <input class="form-control" name="customer_note" id="custNote" maxlength="200" value="<?= e($edit['customer_note'] ?? '') ?>" placeholder="e.g. Ramesh · 98xxxxxxxx<?= feature_on('vehicles') && !serials_imei() ? ' · TN45 AB 1234' : '' ?>"></div>
    <div class="col-md-3 newcust"><label class="form-label">Name</label><input class="form-control" name="customer_name" id="custName"></div>
    <div class="col-md-2 newcust"><label class="form-label">Phone</label><input class="form-control" name="customer_phone" id="custPhone"></div>
    <div class="col-md-3 newcust"><label class="form-label">GSTIN</label><input class="form-control" name="customer_gstin"></div>
    <?php if (!serials_imei()): /* mobile phone shop (IMEI numbers): no vehicle / LR-RR */ ?>
    <div class="col-md-2"><label class="form-label">Vehicle No.</label><input class="form-control text-uppercase" name="vehicle_no" id="vehNo" maxlength="20" value="<?= e($edit['vehicle_no'] ?? '') ?>" list="vehList" autocomplete="off"><datalist id="vehList"></datalist></div>
    <div class="col-md-2"><label class="form-label">LR / RR No.</label><input class="form-control" name="lr_no" maxlength="40" value="<?= e($edit['lr_no'] ?? '') ?>" placeholder="optional" title="Bill of lading / LR-RR no. (transport)"></div>
    <?php endif; ?>
    <div class="col-md-3 newcust"><div class="form-check"><input type="checkbox" class="form-check-input" name="save_customer" id="saveCust" checked>
      <label class="form-check-label" for="saveCust">Save as customer</label></div>
      <div class="form-check"><input type="checkbox" class="form-check-input" name="new_dealer" id="newDealer">
      <label class="form-check-label" for="newDealer"><?= biz('dealer') ?> (use <?= strtolower(biz('dealer_price')) ?>)</label></div></div>
    <div class="col-md-4 newcust d-none" id="newLegalWrap"><label class="form-label required">Legal Name <span class="fw-normal text-muted">(as per GST)</span></label>
      <input class="form-control" name="customer_legal_name" id="newLegal" maxlength="200"></div>
  </div>

  <div class="table-responsive">
    <table class="table table-sm line-table" id="lines">
      <thead><tr>
        <th style="width:13%"><?= biz('code') ?></th><th style="min-width:200px">Description</th>
        <th style="width:7%">Qty</th><th style="width:11%" class="rexhead">Rate <span class="fw-normal">(excl. GST)</span></th>
        <th style="width:11%" class="gstcol">Net rate <span class="fw-normal">(incl. GST)</span></th><th style="width:9%" title="Discount in percent: 10 = 10 % off quantity × rate">Disc <span class="fw-normal">%</span></th>
        <th style="width:6%" class="gstcol">GST%</th><th class="num" style="width:11%">Amount <span class="fw-normal gstcol">(incl. GST)</span></th><th class="no-sort text-nowrap">Action</th>
      </tr></thead>
      <tbody></tbody>
    </table>
  </div>
  <button type="button" class="btn btn-sm btn-outline-primary" onclick="addRow().querySelector('.pn').focus()"><i class="bi bi-plus"></i> Add Row</button>

  <div class="row g-3 mt-2">
    <div class="col-md-5">
      <label class="form-label">Notes (on bill)</label>
      <textarea class="form-control" name="notes" rows="2"><?= e($edit['notes'] ?? '') ?></textarea>
      <div class="mt-2"><?= bill_files_input_html() ?></div>
      <div class="border rounded p-2 mt-2 bg-light<?= $edit || !feature_on('vehicles') ? ' d-none' : '' ?>">
        <label class="form-label">Set Service Reminder (WhatsApp later)</label>
        <div class="row g-2">
          <div class="col-6"><select class="form-select form-select-sm" name="rem_type">
            <option value="">— none —</option>
            <option value="oil">Engine Oil change</option>
            <option value="battery">Battery check</option>
            <option value="tyre">Tyre rotation</option>
            <option value="general">General service</option>
          </select></div>
          <div class="col-6"><div class="input-group input-group-sm"><input class="form-control" name="rem_months" value="3"><span class="input-group-text">months</span></div></div>
        </div>
      </div>
    </div>
    <div class="col-md-4 offset-md-3">
      <table class="table table-sm">
        <tr><td>Subtotal</td><td class="num" id="t_sub">0.00</td></tr>
        <tr><td>Line Discounts</td><td class="num" id="t_ldisc">0.00</td></tr>
        <tr><td>Discount % <span class="text-muted small">(whole bill)</span></td>
          <td class="num"><div class="input-group input-group-sm ms-auto" style="max-width:130px"><input class="form-control num" id="discPct" placeholder="e.g. 2" inputmode="decimal" oninput="calc()"><span class="input-group-text">%</span></div></td></tr>
        <tr><td>Extra Discount ₹</td>
          <td class="num"><input class="form-control form-control-sm num" name="extra_discount" value="<?= $edit ? money($editExtra) : 0 ?>" oninput="document.getElementById('discPct').value='';calc()"></td></tr>
        <tr><td>Taxable Value</td><td class="num" id="t_taxable">0.00</td></tr>
        <tr class="gstrow"><td>CGST</td><td class="num" id="t_cgst">0.00</td></tr>
        <tr class="gstrow"><td>SGST</td><td class="num" id="t_sgst">0.00</td></tr>
        <tr class="gstrow"><td>IGST</td><td class="num" id="t_igst">0.00</td></tr>
        <tr><td>Round Off</td><td class="num" id="t_round">0.00</td></tr>
        <tr class="fw-bold fs-6"><td>Total</td><td class="num" id="t_total">0.00</td></tr>
        <?php if ($edit && $editLater > 0): ?><tr><td>Collected later</td><td class="num"><?= money($editLater) ?></td></tr><?php endif; ?>
        <tr><td><?= $edit ? 'Paid at billing ₹' : 'Paid Now ₹' ?></td><td class="num"><input class="form-control form-control-sm num" name="paid_amount" id="paidNow" value="<?= $edit ? money($edit['paid_amount']) : 0 ?>"></td></tr>
        <tr><td>Mode</td><td><select class="form-select form-select-sm" name="payment_mode" id="payMode" data-qr-mode>
          <?php foreach (['Cash', 'UPI', 'Card', 'Bank Transfer', 'Credit'] as $pm): ?><option<?= $edit && $edit['payment_mode'] === $pm ? ' selected' : '' ?>><?= $pm ?></option><?php endforeach; ?></select></td></tr>
      </table>
      <?= bill_account_html($edit ? (int) ($edit['account_id'] ?? 0) : 0) ?>
      <div class="alert alert-info py-1 px-2 small mb-2 d-none" id="advNote"></div>
      <button type="button" class="btn btn-sm btn-outline-success w-100 mb-2" onclick="document.getElementById('paidNow').value=Math.max(0, parseFloat(document.getElementById('t_total').textContent.replace(/,/g,'')) - <?= json_encode(round($editLater, 2)) ?>).toFixed(2)">Mark Fully Paid</button>
    </div>
  </div>
  <hr>
  <button class="btn btn-primary btn-lg"><i class="bi bi-check-lg"></i> <?= $edit ? 'Save Changes' : 'Save Bill' ?></button>
  <a href="<?= url($edit ? 'admin/invoices/view.php?id=' . $id : 'admin/invoices/index.php') ?>" class="btn btn-light">Cancel</a>
</div></form>

<template id="rowTpl">
  <tr>
    <td><input class="form-control form-control-sm pn" name="pn[]" autocomplete="off"><input type="hidden" class="iid" name="item_id[]" value=""></td>
    <td><input class="form-control form-control-sm desc" name="desc[]" required>
      <input type="hidden" class="hsn" name="hsn[]"><small class="hsn-note text-muted"></small><!-- HSN: small text under the goods, never its own column -->
      <input type="hidden" class="sn" name="serials[]"><div class="sn-host"></div><!-- serial numbers: products with "Has serial numbers" (assets/js/serials.js) --></td>
    <td><input class="form-control form-control-sm qty num" name="qty[]" value="1" oninput="calc()"></td>
    <!-- two rates, kept in step: rate[] (hidden) is the one posted, in the bill's mode (incl. or excl. GST) -->
    <td><input class="form-control form-control-sm rex num" inputmode="decimal" value="0" oninput="rateTyped(this, false)" title="Rate before GST">
      <input type="hidden" class="rate" name="rate[]" value="0">
      <input type="hidden" class="sp" name="set_price[]" value="">
      <button type="button" class="bill-sp d-none" title="Save this rate as the product's new price"><i class="bi bi-tag"></i> <span>Save price</span></button></td>
    <td class="gstcol"><input class="form-control form-control-sm rin num" inputmode="decimal" value="0" oninput="rateTyped(this, true)" title="Net rate per unit including GST"></td>
    <td><input class="form-control form-control-sm dtxt num" value="" placeholder="0" inputmode="decimal" oninput="delete this.dataset.keep; calc()" title="Discount on this product in percent: 10 = 10 % off (no % sign needed)">
      <input type="hidden" class="disc" name="disc[]" value="0"><small class="dnote text-muted d-block text-end"></small></td>
    <td class="gstcol"><input class="form-control form-control-sm gst num" name="gst[]" value="<?= qty_fmt(biz_default_gst()) ?>" oninput="calc()"></td>
    <td><input class="form-control form-control-sm amt num fw-semibold" inputmode="decimal" value="0.00" oninput="amountTyped(this)" title="Line amount including GST — type it and the rates are worked out"></td>
    <td><button type="button" class="btn btn-sm btn-outline-danger" onclick="this.closest('tr').remove();calc()"><i class="bi bi-x"></i></button></td>
  </tr>
</template>

<script>
const companyState = <?= json_encode($companyStateCode) ?>;
const EDIT = <?= json_encode((bool) $edit) ?>;   // editing a saved bill: customer, type and date are fixed
// serial numbers under the line: only for products with "Has serial numbers"
function serialBox(tr, itemId, on, value, must) {
  const host = tr.querySelector('.sn-host'), sn = tr.querySelector('.sn');
  if (!on || !window.SerialBox) { host.innerHTML = ''; sn.value = ''; tr._sn = null; return; }
  sn.value = value || '';
  tr._sn = SerialBox(host, { mode: 'sale', itemId, must, name: () => tr.querySelector('.desc').value, value: sn.value, qty: () => tr.querySelector('.qty').value, onChange: t => { sn.value = t; } });
}
function addRow(data) {
  document.querySelector('#lines tbody').appendChild(document.getElementById('rowTpl').content.cloneNode(true));
  const tr = document.querySelector('#lines tbody tr:last-child');
  const pn = tr.querySelector('.pn');
  attachItemSearch(pn, r => {
    serialBox(tr, r.id, +r.has_serial === 1 || window.SN_ALL, r.scan_serial || '', +r.has_serial === 1);   // scanned serial number: already on the line
    pn.value = r.part_number;
    tr.querySelector('.iid').value = r.id;
    tr.querySelector('.desc').value = r.name;
    tr.querySelector('.hsn').value = r.hsn_code || '';
    tr.classList.toggle('p-incl', +r.price_includes_gst === 1);   // product priced including GST: its net rate is the one to read
    setAutoRate(tr, r, priceType(), inclOn());
    tr.querySelector('.gst').value = parseFloat(r.gst_rate);
    calc();
    if (tr._sn && +r.has_serial === 1 && !r.scan_serial) setTimeout(() => tr._sn && tr._sn.ask());   // which unit is sold?
  }, { pickOnLeave: () => !tr.querySelector('.iid').value });
  pn.addEventListener('input', () => { tr.querySelector('.iid').value = ''; tr._item = null; tr.dataset.sp = ''; serialBox(tr, 0, false); calc(); });
  tr.querySelector('.bill-sp').addEventListener('click', () => { tr.dataset.sp = tr.dataset.sp === '1' ? '' : '1'; calc(); });
  if (data) Object.entries(data).forEach(([k, v]) => { const el = tr.querySelector('.' + k); if (el) el.value = v; });
  if (data && +data.disc) {   // a saved line's ₹ discount: shown as its percent; the exact ₹ stays until quantity, rate or discount change
    const dt = tr.querySelector('.dtxt'), base = (parseFloat(data.qty) || 0) * (parseFloat(data.rate) || 0);
    if (base > 0) { dt.value = +(data.disc / base * 100).toFixed(2); dt.dataset.keep = +data.disc; dt.dataset.base = base; }
  }
  if (data && data.has_sn) { const go = () => serialBox(tr, data.iid, true, data.sn || ''); window.SerialBox ? go() : document.addEventListener('DOMContentLoaded', go); }
  calc();
  return tr;   // "Add Row" puts the cursor in its first box (part no.)
}
// "Rates include GST": typed rate / discount are final prices and GST is taken out of them.
// Same maths as the server (invoices/edit.php POST), which stores the before-GST values.
const inclEl = document.getElementById('inclGst');
const inclOn = () => inclEl.checked && document.getElementById('invType').value === 'gst';
// Rate excl. GST / Net rate incl. GST: typing in either one sets the posted rate (in the bill's mode) and the other box.
function rateTyped(el, typedIncl) {
  const tr = el.closest('tr'), v = parseFloat(el.value) || 0;
  const gstOn = document.getElementById('invType').value === 'gst';
  const f = gstOn ? 1 + (parseFloat(tr.querySelector('.gst').value) || 0) / 100 : 1;
  const incl = inclOn();
  const exclVal = typedIncl ? v / f : v;
  tr.querySelector('.rate').value = incl ? (typedIncl ? v : round2(v * f)) : (typedIncl ? Math.round(exclVal * 10000) / 10000 : v);
  calc(el);
}
// Amount typed (line total incl. GST, after the line discount): work the rate out backwards, then both rate boxes and the totals follow.
function amountTyped(el) {
  const tr = el.closest('tr'), A = parseFloat(el.value) || 0;
  const q = parseFloat(tr.querySelector('.qty').value) || 0, d = parseFloat(tr.querySelector('.disc').value) || 0;
  if (q <= 0) { calc(el); return; }
  const gstOn = document.getElementById('invType').value === 'gst';
  const f = gstOn ? 1 + (parseFloat(tr.querySelector('.gst').value) || 0) / 100 : 1;
  const r = inclOn() ? (A + d) / q : (A / f + d) / q;   // incl. mode: amount = q×rate − disc · excl. mode: amount = (q×rate − disc) × (1 + GST)
  tr.querySelector('.rate').value = Math.round(r * 10000) / 10000;
  calc(el);
}
// show both rates from the posted one (the box being typed in is left as typed)
function showRates(tr, typing) {
  const gstOn = document.getElementById('invType').value === 'gst';
  const f = gstOn ? 1 + (parseFloat(tr.querySelector('.gst').value) || 0) / 100 : 1;
  const r = parseFloat(tr.querySelector('.rate').value) || 0, incl = inclOn();
  const ex = incl ? r / f : r, inn = incl ? r : r * f;
  const rex = tr.querySelector('.rex'), rin = tr.querySelector('.rin');
  if (rex !== typing) rex.value = round2(ex);
  if (rin !== typing) rin.value = round2(inn);
}
function calc(typing) {
  const gstOn = document.getElementById('invType').value === 'gst';
  const inter = document.getElementById('inter').checked;
  const incl = inclOn();
  document.querySelectorAll('.gstcol,.gstrow,.gstopt').forEach(el => el.style.display = gstOn ? '' : 'none');
  document.querySelectorAll('.rexhead').forEach(el => el.innerHTML = gstOn ? 'Rate <span class="fw-normal">(excl. GST)</span>' : 'Rate');
  document.getElementById('inclHint').textContent = incl ? '— typed rate is the final price' : '— GST is added on top of the rate';
  let sub = 0, ldisc = 0, taxable = 0, tax = 0;
  document.querySelectorAll('#lines tbody tr').forEach(tr => {
    if (tr._sn) tr._sn.refresh();   // serial counter "2 / 4" follows the quantity
    showRates(tr, typing instanceof Element ? typing : null);
    hsnNote(tr);
    const q = parseFloat(tr.querySelector('.qty').value) || 0;
    const r = parseFloat(tr.querySelector('.rate').value) || 0;
    // Discount on the product is always a percent of quantity × rate: 10 = 10 % ("10%" works too), never rupees
    const dt = tr.querySelector('.dtxt');
    if (dt) {
      const v = Math.min(100, Math.max(0, parseFloat(dt.value) || 0));
      const keep = dt.dataset.keep !== undefined && Math.abs(q * r - parseFloat(dt.dataset.base)) < 0.005;   // saved bill, untouched
      const rs = keep ? parseFloat(dt.dataset.keep) : round2(q * r * v / 100);
      tr.querySelector('.disc').value = rs;
      const dn = tr.querySelector('.dnote'); if (dn) dn.textContent = rs > 0 ? '= ₹' + money(rs) : '';
    }
    // "Save price": rate typed differs from the product's saved price for this customer's price list
    const spBtn = tr.querySelector('.bill-sp'), spIn = tr.querySelector('.sp');
    if (spBtn) {
      const pt = priceType();
      const diff = !!(CAN['bills.price_save'] && tr._item && tr.querySelector('.iid').value && r > 0 && Math.abs(r - priceFor(tr._item, pt, incl)) >= 0.005);
      if (!diff) tr.dataset.sp = '';
      const on = diff && tr.dataset.sp === '1';
      spBtn.classList.toggle('d-none', !diff);
      spBtn.classList.toggle('on', on);
      spBtn.querySelector('i').className = on ? 'bi bi-tag-fill' : 'bi bi-tag';
      spBtn.querySelector('span').textContent = on ? 'New ' + (pt === 'dealer' ? 'dealer' : 'retail') + ' price ✓' : 'Save price';
      spBtn.title = on ? 'Will be saved as the product’s new ' + pt + ' price when the bill is saved — click to undo' : 'Save this rate as the product’s new ' + pt + ' price';
      spIn.value = on ? pt : '';
    }
    const d = parseFloat(tr.querySelector('.disc').value) || 0;
    const g = gstOn ? (parseFloat(tr.querySelector('.gst').value) || 0) : 0;
    let ta, t, dEx;
    if (incl) {
      const amt = round2(Math.max(0, q * r - d));
      ta = round2(amt / (1 + g / 100)); t = amt - ta; dEx = round2(d / (1 + g / 100));
    } else {
      ta = Math.max(0, q * r - d); t = ta * g / 100; dEx = d;
    }
    const amtIn = tr.querySelector('.amt');
    if (amtIn !== typing) amtIn.value = round2(ta + t).toFixed(2);
    sub += ta + dEx; ldisc += dEx; taxable += ta; tax += t;
  });
  // "Disc %" fills the extra discount: % of the bill before GST (or of the incl.-GST total when rates include GST)
  const pctIn = document.getElementById('discPct'), pct = parseFloat(pctIn && pctIn.value) || 0;
  if (pct > 0) document.querySelector('[name=extra_discount]').value = round2((incl ? taxable + tax : taxable) * pct / 100).toFixed(2);
  let extra = parseFloat(document.querySelector('[name=extra_discount]').value) || 0;
  if (incl && taxable > 0) {              // extra discount typed including GST: off taxable value and GST in proportion
    const share = Math.min(1, extra / (taxable + tax));
    tax *= 1 - share; extra = round2(taxable * share);
  } else if (taxable > 0 && extra > 0) {  // GST is charged on the amount after the bill discount
    tax *= 1 - Math.min(1, extra / taxable);
  }
  taxable -= extra;
  const cgst = inter ? 0 : tax / 2, sgst = inter ? 0 : tax / 2, igst = inter ? tax : 0;
  const raw = taxable + tax;
  const total = Math.round(raw);
  document.getElementById('t_sub').textContent = money(sub);
  document.getElementById('t_ldisc').textContent = money(ldisc);
  document.getElementById('t_taxable').textContent = money(taxable);
  document.getElementById('t_cgst').textContent = money(cgst);
  document.getElementById('t_sgst').textContent = money(sgst);
  document.getElementById('t_igst').textContent = money(igst);
  document.getElementById('t_round').textContent = money(total - raw);
  document.getElementById('t_total').textContent = money(total);
}
// Switching the mode converts the lines: auto-priced lines are re-priced from the item, typed rates are converted.
let lastIncl = inclOn();
function onInclChange() {
  const incl = inclOn();
  if (incl !== lastIncl) {
    document.querySelectorAll('#lines tbody tr').forEach(tr => {
      const rate = tr.querySelector('.rate'), disc = tr.querySelector('.disc');
      const f = 1 + (parseFloat(tr.querySelector('.gst').value) || 0) / 100;
      if (tr._item && tr.querySelector('.iid').value && parseFloat(rate.value) === parseFloat(tr.dataset.autoRate)) {
        setAutoRate(tr, tr._item, priceType(), incl);
      } else if (parseFloat(rate.value)) {
        rate.value = round2(incl ? rate.value * f : rate.value / f);
      }
      if (parseFloat(disc.value)) disc.value = round2(incl ? disc.value * f : disc.value / f);
      const dt = tr.querySelector('.dtxt'); if (dt && dt.dataset.keep !== undefined) { dt.dataset.keep = disc.value; dt.dataset.base = (parseFloat(tr.querySelector('.qty').value) || 0) * (parseFloat(rate.value) || 0); }   // the % stays; a saved ₹ follows the new rates
    });
    lastIncl = incl;
  }
  if (!EDIT) try { localStorage.setItem('vendhan.billInclGst', inclEl.checked ? '1' : '0'); } catch (e) {}
  calc();
}
if (!EDIT) try { inclEl.checked = localStorage.getItem('vendhan.billInclGst') === '1'; } catch (e) {}   // remember the last choice
lastIncl = inclOn();
inclEl.addEventListener('change', onInclChange);
document.getElementById('invType').addEventListener('change', onInclChange);
document.getElementById('inter').addEventListener('change', calc);

const custSelect = document.getElementById('custSelect');
function priceType() {
  const opt = custSelect.selectedOptions[0];
  return custSelect.value ? (opt && opt.dataset.type === 'dealer' ? 'dealer' : 'retail')
                          : (document.getElementById('newDealer').checked ? 'dealer' : 'retail');
}
let lastPriceType = null;
function applyPriceType() {
  const t = priceType();
  document.getElementById('priceTypeBadge').innerHTML = t === 'dealer'
    ? '<span class="badge badge-soft-dealer">' + BIZ.dealer + '</span>' : '<span class="badge badge-soft-secondary">Retail</span>';
  if (lastPriceType !== null && t !== lastPriceType) {
    const n = repriceLines(document.querySelector("#lines tbody"), t, inclOn());
    document.getElementById('repriceNote').textContent = n ? '· ' + n + ' line rate(s) updated to ' + t + ' price' : '';
    calc();
  }
  lastPriceType = t;
}
document.getElementById('newDealer').addEventListener('change', applyPriceType);
// a new dealer saved from the bill needs its legal name too
function syncNewLegal() {
  const on = document.getElementById('newDealer').checked && document.getElementById('saveCust').checked && !custSelect.value;
  document.getElementById('newLegalWrap').classList.toggle('d-none', !on);
  document.getElementById('newLegal').required = on;
}
['newDealer', 'saveCust'].forEach(id => document.getElementById(id).addEventListener('change', syncNewLegal));
custSelect.addEventListener('change', syncNewLegal);
// a customer with an advance: this bill is taken from it (Credit, nothing paid now)
function showAdvance() {
  const opt = custSelect.selectedOptions[0], adv = opt ? parseFloat(opt.dataset.adv || 0) : 0, note = document.getElementById('advNote');
  note.classList.toggle('d-none', !(adv > 0.5));
  if (!(adv > 0.5)) return;
  note.textContent = 'Advance ₹' + adv.toLocaleString('en-IN', {minimumFractionDigits: 2, maximumFractionDigits: 2}) + ' with us — this bill is taken from it.';
  if (EDIT) return;
  document.getElementById('payMode').value = 'Credit';
  document.getElementById('paidNow').value = 0;
}
custSelect.addEventListener('change', showAdvance);
showAdvance();
// money received while the customer has old dues: for this bill or the old dues? (asked once per save)
if (!EDIT) document.getElementById('billForm').addEventListener('submit', ev => {
  const f = ev.target, opt = custSelect.selectedOptions[0], due = custSelect.value && opt && custSelect.value !== String(directId) ? parseFloat(opt.dataset.due || 0) : 0;
  if (f.dataset.asked || !(due > 0.5) || !window.uaPaidFor) { delete f.dataset.asked; return; }
  const n = v => parseFloat(String(v).replace(/,/g, '')) || 0;
  ev.preventDefault(); ev.stopPropagation();
  uaPaidFor(n(document.getElementById('paidNow').value), n(document.getElementById('t_total').textContent), due, k => {
    document.getElementById('paidFor').value = k; f.dataset.asked = '1'; f.requestSubmit();
  });
});
function toggleNewCust() {
  const isNew = !custSelect.value && !EDIT;
  document.querySelectorAll('.newcust').forEach(el => el.style.display = isNew ? '' : 'none');
  const opt = custSelect.selectedOptions[0];
  if (!isNew && opt && !EDIT) {
    const vehNo = document.getElementById('vehNo');   // none for a mobile phone shop (IMEI numbers)
    if (vehNo) vehNo.value = opt.dataset.vehicle || '';
    // all the customer's vehicles (a school's buses …) as suggestions
    if (vehNo) document.getElementById('vehList').innerHTML = (opt.dataset.vehicles || '').split('|').filter(Boolean).map(v => `<option value="${v.replace(/"/g, '&quot;')}">`).join('');
    if (opt.dataset.state && companyState) document.getElementById('inter').checked = (opt.dataset.state !== companyState), calc();
  }
}
const directId = <?= json_encode($directId ?: null) ?>;
function showDirect() {
  const opt = custSelect.selectedOptions[0];
  const on = document.getElementById('invType').value === 'gst'
    && ((directId && custSelect.value === String(directId)) || (opt && opt.dataset.daybill === '1'));
  document.getElementById('directNote').classList.toggle('d-none', !on || EDIT || isLate());
  // customer note: for any bill to DIRECT CUSTOMERS (GST receipt or non-GST)
  const isDirect = directId && custSelect.value === String(directId);
  document.getElementById('custNoteWrap').classList.toggle('d-none', !isDirect);
  if (!isDirect && !EDIT) document.getElementById('custNote').value = '';
}
// late bill: GST bill for an earlier month — forced when that month's GST return is marked filed
const LATE = <?= json_encode(['monthStart' => date('Y-m-01'), 'filed' => gst_filed_upto(), 'period' => date('F Y', strtotime(gst_late_period() . '-01'))]) ?>;
function isLate() { const b = document.getElementById('lateBill'); return !!b && b.checked && !document.getElementById('lateWrap').classList.contains('d-none'); }
function showLate() {
  const d = document.getElementById('invDate'); if (!d) return;
  const wrap = document.getElementById('lateWrap'), box = document.getElementById('lateBill'), hint = document.getElementById('lateHint');
  const past = document.getElementById('invType').value === 'gst' && d.value && d.value < LATE.monthStart;
  const filed = past && LATE.filed && d.value.slice(0, 7) <= LATE.filed;
  wrap.classList.toggle('d-none', !past);
  if (filed) box.checked = true;
  box.disabled = filed;   // the server forces it anyway
  hint.innerHTML = !past ? '' : filed ? `GST for that month is filed — own number (e.g. …/12<b>LT001</b>), reported in <b>${LATE.period}</b> GST.`
    : box.checked ? `Own number (e.g. …/12<b>LT001</b>), reported in <b>${LATE.period}</b> GST.` : 'Tick if that month\'s GST is already filed.';
  showDirect();
}
document.getElementById('invDate')?.addEventListener('change', showLate);
document.getElementById('lateBill')?.addEventListener('change', showLate);
document.getElementById('invType').addEventListener('change', showLate);
document.getElementById('invType').addEventListener('change', showDirect);
custSelect.addEventListener('change', showDirect);
custSelect.addEventListener('change', () => { toggleNewCust(); applyPriceType(); });
toggleNewCust();
applyPriceType();
showDirect();
showLate();
<?php if ($edit): ?>
<?= json_encode($editRows) ?>.forEach(r => addRow(r));
<?php else: ?>
addRow();
<?php endif; ?>
</script>
<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
