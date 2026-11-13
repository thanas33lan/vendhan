<?php
$PAGE_TITLE = 'Customer Ledger';
$NAV = 'customers';
require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/customer_ledger.php';

$id = (int) get('id');
$c  = one("SELECT * FROM customers WHERE id = ?", [$id]);
if (!$c) { flash('Customer not found', 'danger'); redirect('customers/index.php'); }

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (post('action') === 'collect') {
        $amt = num(post('amount'));
        if ($amt > 0) {
            insert('customer_payments', [
                'customer_id' => $id,
                'invoice_id'  => (int) post('invoice_id') ?: null,
                'amount'      => $amt,
                'mode'        => post('mode') ?: 'Cash',
                'paid_on'     => post('paid_on') ?: today(),
                'note'        => trim(post('note')) ?: null,
                'created_by'  => $U['id'],
            ]);
            if ((int) post('invoice_id')) refresh_invoice_status((int) post('invoice_id'));
            flash('Payment of ' . inr($amt) . ' recorded.');
        }
    } elseif (post('action') === 'reminder') {
        insert('service_reminders', [
            'customer_id'  => $id,
            'service_type' => post('service_type') ?: 'general',
            'vehicle_no'   => post('vehicle_no') ?: $c['vehicle_no'],
            'last_service_date' => post('last_service_date') ?: null,
            'due_date'     => post('due_date') ?: today(),
            'note'         => trim(post('note')) ?: null,
            'created_by'   => $U['id'],
        ]);
        flash('Service reminder added.');
    }
    redirect('customers/view.php?id=' . $id . (isset($_GET['from']) || isset($_GET['to']) ? '&from=' . urlencode((string) get('from')) . '&to=' . urlencode((string) get('to')) : ''));
}

$R = date_range('all');
$L = customer_ledger($id, $R['from'], $R['to']);
$rq = 'id=' . $id . '&from=' . urlencode($R['from']) . '&to=' . urlencode($R['to']);
$bal = customer_balance($id);
$invoices = all("SELECT * FROM invoices WHERE customer_id = ? AND invoice_date BETWEEN ? AND ? ORDER BY invoice_date DESC, id DESC", [$id, $R['sql_from'], $R['sql_to']]);
$payments = all("SELECT p.*, i.invoice_no FROM customer_payments p LEFT JOIN invoices i ON i.id = p.invoice_id
                 WHERE p.customer_id = ? AND p.paid_on BETWEEN ? AND ? ORDER BY p.paid_on DESC, p.id DESC", [$id, $R['sql_from'], $R['sql_to']]);
$reminders = all("SELECT * FROM service_reminders WHERE customer_id = ? ORDER BY due_date DESC", [$id]);
$openInvoices = all("SELECT * FROM invoices WHERE customer_id = ? AND status <> 'paid' ORDER BY invoice_date DESC, id DESC", [$id]);

$wa = $c['whatsapp'] ?: $c['phone'];
// WhatsApp due reminder image: day-wise timeline ending on ?rdate (default today), covering ?rdays days (1 / 3 / 7)
$rDate = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) get('rdate')) && strtotime(get('rdate')) ? get('rdate') : today();
$rDays = in_array((int) get('rdays'), [1, 3, 7], true) ? (int) get('rdays') : 1;
$rFrom = date('Y-m-d', strtotime($rDate . ' -' . ($rDays - 1) . ' days'));
$timeline = customer_timeline($id, $rFrom, $rDate);
$dueMsg = strtr(setting('due_msg', ''), ['{name}' => $c['name'], '{company}' => company_name(), '{amount}' => money(max(0, $bal)), '{phone}' => setting('company_phone', '')]);
?>
<div class="d-flex justify-content-between align-items-center mb-3">
  <div><h4 class="mb-0"><?= e($c['name']) ?> <?= customer_type_badge($c['customer_type']) ?><?php if (!empty($c['day_bill'])): ?> <span class="badge badge-soft-warning fs-6" title="GST bills go as receipts of the DIRECT CUSTOMERS day bill">Day bill</span><?php endif; ?> <span class="text-muted fs-6"><?= e($c['phone']) ?> <?= e($c['vehicle_no']) ?></span></h4>
    <?php if (trim((string) $c['legal_name']) !== ''): ?><div class="small text-muted">Legal name: <strong><?= e($c['legal_name']) ?></strong></div>
    <?php elseif ($c['customer_type'] === 'dealer'): ?><div class="small text-danger"><i class="bi bi-exclamation-circle"></i> Legal name missing — <a href="<?= url('customers/edit.php?id=' . $c['id']) ?>">add it</a> for GST bills.</div><?php endif; ?></div>
  <div>
    <a class="btn btn-outline-primary" href="<?= url('customers/edit.php?id=' . $id) ?>"><i class="bi bi-pencil"></i> Edit</a>
    <a class="btn btn-primary" href="<?= url('invoices/edit.php?customer_id=' . $id) ?>"><i class="bi bi-receipt"></i> New Bill</a>
  </div>
</div>

<div class="card mb-3"><div class="card-body py-2"><form class="row g-2 align-items-end">
  <input type="hidden" name="id" value="<?= $id ?>">
  <?= date_range_field($R) ?>
  <div class="col-auto"><button class="btn btn-primary">Go</button></div>
  <div class="col-auto ms-auto">
    <a class="btn btn-outline-danger" target="_blank" href="<?= url('customers/statement_pdf.php?' . $rq) ?>"><i class="bi bi-file-earmark-pdf"></i> Statement PDF</a>
    <a class="btn btn-outline-secondary" href="<?= url('customers/statement_pdf.php?' . $rq . '&dl=1') ?>" title="Download PDF"><i class="bi bi-download"></i></a>
  </div>
</form></div></div>

<div class="row g-3 mb-3">
  <div class="col-md-3"><div class="card stat-card"><div class="card-body">
    <div class="stat-label">Outstanding</div>
    <div class="stat-value <?= $bal > 0.5 ? 'text-danger' : 'text-success' ?>"><?= inr($bal) ?></div>
    <?php if ($wa): ?><button type="button" class="btn btn-sm btn-success mt-1" onclick="openReminder()"><i class="bi bi-whatsapp"></i> Send Due Reminder</button><?php endif; ?>
  </div></div></div>
  <div class="col-md-3"><div class="card stat-card"><div class="card-body">
    <div class="stat-label">Opening Balance<?= $R['from'] ? ' · ' . date('d-m-Y', strtotime($R['from'])) : '' ?></div><div class="stat-value"><?= inr($L['opening']) ?></div></div></div></div>
  <div class="col-md-3"><div class="card stat-card"><div class="card-body">
    <div class="stat-label">Billed · <?= e($R['label']) ?></div><div class="stat-value"><?= inr($L['debit']) ?></div></div></div></div>
  <div class="col-md-3"><div class="card stat-card"><div class="card-body">
    <div class="stat-label">Received · <?= e($R['label']) ?></div><div class="stat-value"><?= inr($L['credit']) ?></div>
    <div class="small text-muted">Closing balance <?= inr($L['closing']) ?></div></div></div></div>
</div>

<div class="row g-3">
  <div class="col-lg-7">
    <div class="card mb-3">
      <div class="card-header">Bills <span class="text-muted small">· <?= e($R['label']) ?></span></div>
      <div class="table-responsive"><table class="table table-sm mb-0">
        <thead><tr><th>No.</th><th>Date</th><th class="num">Total</th><th class="num">Paid</th><th>Status</th></tr></thead>
        <tbody>
        <?php foreach ($invoices as $i): ?>
          <tr>
            <td><a href="<?= url('invoices/view.php?id=' . $i['id']) ?>"><?= e($i['invoice_no']) ?></a></td>
            <td><?= date('d-m-Y', strtotime($i['invoice_date'])) ?></td>
            <td class="num"><?= money($i['total']) ?></td>
            <td class="num"><?= money(invoice_paid_total((int) $i['id'])) ?></td>
            <td><span class="badge badge-soft-<?= $i['status'] === 'paid' ? 'success' : ($i['status'] === 'partial' ? 'warning' : 'danger') ?>"><?= $i['status'] ?></span></td>
          </tr>
        <?php endforeach; ?>
        <?php if (!$invoices): ?><tr><td colspan="5" class="text-muted text-center py-3">No bills</td></tr><?php endif; ?>
        </tbody>
      </table></div>
    </div>

    <div class="card">
      <div class="card-header">Payments Received <span class="text-muted small">· <?= e($R['label']) ?></span></div>
      <div class="table-responsive"><table class="table table-sm mb-0">
        <thead><tr><th>Date</th><th class="num">Amount</th><th>Mode</th><th>Against</th><th>Note</th></tr></thead>
        <tbody>
        <?php foreach ($payments as $p): ?>
          <tr><td><?= date('d-m-Y', strtotime($p['paid_on'])) ?></td><td class="num"><?= money($p['amount']) ?></td>
          <td><?= e($p['mode']) ?></td>
          <td><?= $p['invoice_id'] ? '<a href="' . url('invoices/view.php?id=' . $p['invoice_id']) . '">' . e($p['invoice_no'] ?: 'Bill #' . $p['invoice_id']) . '</a>' : '—' ?></td><td><?= e($p['note']) ?></td></tr>
        <?php endforeach; ?>
        <?php if (!$payments): ?><tr><td colspan="5" class="text-muted text-center py-3">No payments</td></tr><?php endif; ?>
        </tbody>
      </table></div>
    </div>
  </div>

  <div class="col-lg-5">
    <div class="card mb-3">
      <div class="card-header">Collect Payment</div>
      <div class="card-body">
        <form method="post" class="row g-2">
          <?= csrf_field() ?><input type="hidden" name="action" value="collect">
          <div class="col-6"><label class="form-label">Amount ₹</label><input class="form-control num" name="amount" required></div>
          <div class="col-6"><label class="form-label">Date</label><input type="date" class="form-control" name="paid_on" value="<?= today() ?>"></div>
          <div class="col-6"><label class="form-label">Mode</label><select class="form-select" name="mode">
            <option>Cash</option><option>UPI</option><option>Card</option><option>Bank Transfer</option><option>Cheque</option></select></div>
          <div class="col-6"><label class="form-label">Against Bill</label><select class="form-select js-search" name="invoice_id">
            <option value="">General / On account</option>
            <?php foreach ($openInvoices as $i): ?><option value="<?= $i['id'] ?>"><?= e($i['invoice_no']) ?> (<?= money($i['total'] - invoice_paid_total((int) $i['id'])) ?> due)</option><?php endforeach; ?>
          </select></div>
          <div class="col-12"><label class="form-label">Note</label><input class="form-control" name="note"></div>
          <div class="col-12"><button class="btn btn-success w-100"><i class="bi bi-cash"></i> Record Payment</button></div>
        </form>
      </div>
    </div>

    <div class="card">
      <div class="card-header d-flex justify-content-between"><span>Service Reminders</span></div>
      <div class="table-responsive"><table class="table table-sm mb-0">
        <tbody>
        <?php foreach ($reminders as $r):
          $msg = strtr(setting('service_msg_' . $r['service_type'], setting('service_msg_general', '')), [
            '{name}' => $c['name'], '{vehicle}' => $r['vehicle_no'] ?: $c['vehicle_no'], '{due}' => date('d-m-Y', strtotime($r['due_date'])),
            '{company}' => company_name(), '{phone}' => setting('company_phone', ''),
          ]);
        ?>
          <tr>
            <td><span class="badge bg-secondary"><?= ucfirst($r['service_type']) ?></span> <?= e($r['vehicle_no']) ?>
              <br><small class="<?= $r['due_date'] < today() && $r['status'] === 'pending' ? 'text-danger' : 'text-muted' ?>">Due <?= date('d-m-Y', strtotime($r['due_date'])) ?> · <?= $r['status'] ?></small></td>
            <td class="text-end">
              <?php if ($wa): ?><a class="btn btn-sm btn-outline-success" target="_blank" href="<?= e(wa_link($wa, $msg)) ?>"
                 onclick="fetch(BASE_URL+'reminders/mark_sent.php?id=<?= $r['id'] ?>')"><i class="bi bi-whatsapp"></i></a><?php endif; ?>
            </td>
          </tr>
        <?php endforeach; ?>
        <?php if (!$reminders): ?><tr><td class="text-muted text-center py-3">None</td></tr><?php endif; ?>
        </tbody>
      </table></div>
      <div class="card-body">
        <form method="post" class="row g-2">
          <?= csrf_field() ?><input type="hidden" name="action" value="reminder">
          <div class="col-6"><label class="form-label">Type</label><select class="form-select" name="service_type">
            <option value="oil">Engine Oil</option><option value="battery">Battery</option><option value="tyre">Tyre</option><option value="general">General Service</option></select></div>
          <div class="col-6"><label class="form-label">Due Date</label><input type="date" class="form-control" name="due_date" value="<?= date('Y-m-d', strtotime('+3 months')) ?>" required></div>
          <div class="col-6"><label class="form-label">Vehicle</label><input class="form-control" name="vehicle_no" value="<?= e($c['vehicle_no']) ?>"></div>
          <div class="col-6"><label class="form-label">Last Service</label><input type="date" class="form-control" name="last_service_date"></div>
          <div class="col-12"><button class="btn btn-outline-primary w-100"><i class="bi bi-plus"></i> Add Reminder</button></div>
        </form>
      </div>
    </div>
  </div>
</div>

<?php if ($wa): ?>
<!-- WhatsApp due reminder: summary image + message -->
<div class="modal fade" id="reminderModal" tabindex="-1">
  <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable"><div class="modal-content">
    <div class="modal-header py-2"><h6 class="modal-title"><i class="bi bi-whatsapp text-success"></i> Due reminder — <?= e($c['name']) ?></h6>
      <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
    <div class="modal-body">
      <form class="d-flex align-items-center gap-2 mb-2" method="get" action="#reminder">
        <input type="hidden" name="id" value="<?= $id ?>">
        <?php foreach (['from', 'to'] as $k): if (get($k) !== null && get($k) !== ''): ?><input type="hidden" name="<?= $k ?>" value="<?= e(get($k)) ?>"><?php endif; endforeach; ?>
        <label class="form-label mb-0 small text-nowrap" for="rdate">Show</label>
        <select class="form-select form-select-sm" style="max-width:130px" name="rdays" onchange="this.form.action = location.pathname + '#reminder'; this.form.submit()">
          <?php foreach ([1 => 'That day', 3 => 'Last 3 days', 7 => 'Last 7 days'] as $k => $lbl): ?><option value="<?= $k ?>" <?= $rDays === $k ? 'selected' : '' ?>><?= $lbl ?></option><?php endforeach; ?>
        </select>
        <input type="date" class="form-control form-control-sm" style="max-width:160px" id="rdate" name="rdate" value="<?= e($rDate) ?>" max="<?= today() ?>" onchange="this.form.action = location.pathname + '#reminder'; this.form.submit()">
      </form>
      <img id="reminderImg" alt="Due reminder image" class="img-fluid border rounded w-100" style="min-height:120px">
      <label class="form-label small mt-2 mb-1" for="reminderText">Message (sent with the image)</label>
      <textarea class="form-control form-control-sm" id="reminderText" rows="7"></textarea>
      <div class="small text-muted mt-2" id="reminderHint"></div>
    </div>
    <div class="modal-footer py-2">
      <button type="button" class="btn btn-sm btn-outline-secondary" onclick="downloadReminder()"><i class="bi bi-download"></i> Image</button>
      <button type="button" class="btn btn-sm btn-success" onclick="sendReminder()"><i class="bi bi-whatsapp"></i> Send on WhatsApp</button>
    </div>
  </div></div>
</div>
<script>
const REM = <?= json_encode([
    'tl' => $timeline, 'customer' => $c['name'], 'phone' => $c['whatsapp'] ?: $c['phone'],
    'company' => company_name(), 'companyPhone' => setting('company_phone', ''), 'address' => trim(preg_replace('/\s+/', ' ', (string) setting('company_address', ''))),
    'upi' => trim((string) setting('upi_id', '')), 'logo' => company_logo_url(), 'today' => today(),
    'wa' => wa_link($wa, ''), 'file' => (strtolower(trim(preg_replace('/[^A-Za-z0-9]+/', '_', $c['name']), '_')) ?: 'customer') . '_due_' . $rDate . '.png',
], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?>;
const remMoney = n => '₹' + Number(n).toLocaleString('en-IN', { minimumFractionDigits: 0, maximumFractionDigits: 2 });
const remDate = d => d.split('-').reverse().join('-');
const remDayLabel = d => {
  if (d === REM.today) return 'Today';
  const y = new Date(REM.today + 'T00:00:00Z'); y.setUTCDate(y.getUTCDate() - 1);
  if (d === y.toISOString().slice(0, 10)) return 'Yesterday';
  return new Date(d + 'T00:00:00').toLocaleDateString('en-IN', { weekday: 'short', day: '2-digit', month: 'short', year: 'numeric' });
};
let remBlob = null;

function remMessage() {
  const t = REM.tl, one = t.from === t.to, when = one ? (t.to === REM.today ? 'Today' : remDate(t.to)) : `${remDate(t.from)} to ${remDate(t.to)}`;
  const L = [`Dear ${REM.customer},`, `Account update from ${REM.company} (${when}):`, '',
    `Pending amount: ${remMoney(t.opening)}`];
  if (t.sales) L.push(`${one && t.to === REM.today ? "Today's" : 'New'} sales: ${remMoney(t.sales)}`);
  if (t.received) L.push(`Received: ${remMoney(t.received)}`);
  L.push(t.balance > 0.5 ? `*Balance due: ${remMoney(t.balance)}*` : t.balance < -0.5 ? `Advance with us: ${remMoney(-t.balance)}` : 'No balance due. Thank you!');
  if (t.balance > 0.5) { L.push('', 'Kindly pay the balance at the earliest.'); if (REM.upi) L.push(`UPI: ${REM.upi}`); }
  L.push('', `— ${REM.company}${REM.companyPhone ? ', ' + REM.companyPhone : ''}`);
  return L.join('\n');
}

function remLoadImage(src) {
  return new Promise(res => { if (!src) return res(null); const i = new Image(); i.onload = () => res(i); i.onerror = () => res(null); i.src = src; });
}

// Day-wise timeline image: pending -> each day's received (left, green) and sales (right, orange) with the running due
// -> totals -> balance due. Drawn on a tall scratch canvas, then cropped to the content height.
async function remDraw() {
  const t = REM.tl, W = 720, P = 28, SC = 2, FONT = 'system-ui, -apple-system, "Segoe UI", Roboto, "Noto Sans", Arial, sans-serif';
  const C = { ink: '#1f2937', mute: '#6b7280', line: '#e5e7eb', brand: '#3a57e8', red: '#dc2626', redBg: '#fdecec',
              green: '#15803d', greenBg: '#e9f7ef', greenBd: '#bfe5cc', orange: '#c2410c', orangeBg: '#fff3ea', orangeBd: '#fbd5b5', bg: '#f4f6fb' };
  const logo = await remLoadImage(REM.logo);
  const maxH = 1400 + t.events.length * 170;
  const cv = document.createElement('canvas'); cv.width = W * SC; cv.height = maxH * SC;
  const g = cv.getContext('2d'); g.scale(SC, SC);
  const font = (w, px) => g.font = `${w} ${px}px ${FONT}`;
  const text = (s, x, y, align = 'left', color = C.ink) => { g.fillStyle = color; g.textAlign = align; g.fillText(s, x, y); };
  const fit = (s, max) => { if (g.measureText(s).width <= max) return s; while (s.length > 1 && g.measureText(s + '…').width > max) s = s.slice(0, -1); return s + '…'; };
  const wrap = (s, max, lines = 2) => {
    const out = []; let cur = '';
    for (const w of String(s).split(/\s+/).filter(Boolean)) {
      const tryS = cur ? cur + ' ' + w : w;
      if (g.measureText(tryS).width <= max) cur = tryS; else { if (cur) out.push(cur); cur = w; }
      if (out.length === lines) break;
    }
    if (out.length < lines && cur) out.push(cur);
    if (out.length === lines && out.join(' ').length < String(s).trim().length) out[lines - 1] = fit(out[lines - 1] + '…', max);
    return out.map(l => fit(l, max));
  };
  const rrect = (x, y, w, h, r, fill, stroke) => {
    g.beginPath(); g.moveTo(x + r, y); g.arcTo(x + w, y, x + w, y + h, r); g.arcTo(x + w, y + h, x, y + h, r);
    g.arcTo(x, y + h, x, y, r); g.arcTo(x, y, x + w, y, r); g.closePath();
    if (fill) { g.fillStyle = fill; g.fill(); } if (stroke) { g.strokeStyle = stroke; g.lineWidth = 1.5; g.stroke(); }
  };

  g.fillStyle = C.bg; g.fillRect(0, 0, W, maxH);
  // header
  g.fillStyle = C.brand; g.fillRect(0, 0, W, 104);
  let hx = P;
  if (logo) { const h = 64, w = Math.min(130, logo.width * h / logo.height); rrect(P - 4, 16, w + 8, h + 8, 8, '#fff'); g.drawImage(logo, P, 20, w, h); hx = P + w + 18; }
  font('700', 26); text(fit(REM.company, W - hx - P), hx, 50, 'left', '#fff');
  font('400', 14); text(fit([REM.address, REM.companyPhone && 'Ph: ' + REM.companyPhone].filter(Boolean).join(' · '), W - hx - P), hx, 78, 'left', '#dbe3ff');
  // customer
  let y = 104;
  g.fillStyle = '#fff'; g.fillRect(0, y, W, 70);
  font('700', 21); text(fit(REM.customer, W - 2 * P - 200), P, y + 32);
  font('400', 14); text(REM.phone ? 'Ph: ' + REM.phone : '', P, y + 54, 'left', C.mute);
  font('600', 15); text(t.from === t.to ? remDate(t.to) : remDate(t.from) + ' – ' + remDate(t.to), W - P, y + 32, 'right', C.mute);
  font('400', 13); text('Account update', W - P, y + 54, 'right', C.mute);
  y += 70; g.fillStyle = C.line; g.fillRect(0, y, W, 1);
  // pending (brought forward)
  y += 18; rrect(P, y, W - 2 * P, 58, 10, '#fff', C.line);
  font('600', 18); text('Pending amount', P + 18, y + 36, 'left', C.ink);
  font('800', 22); text(remMoney(t.opening), W - P - 18, y + 37, 'right', t.opening > 0.5 ? C.red : C.green);
  y += 58;

  // timeline
  const bw = 400, inner = bw - 36;
  let day = null;
  if (!t.events.length) { y += 44; font('italic 400', 16); text('No sales or payments in this period', W / 2, y, 'center', C.mute); y += 10; }
  for (const e of t.events) {
    if (e.date !== day) {
      day = e.date; y += 26;
      font('600', 14); const lbl = remDayLabel(day), lw = g.measureText(lbl).width + 30;
      rrect(W / 2 - lw / 2, y, lw, 28, 14, '#dfe3ee'); text(lbl, W / 2, y + 19, 'center', '#374151'); y += 28;
    }
    const sale = e.kind === 'sale';
    font('400', 16); const lines = e.note ? wrap(e.note, inner, 2) : [];
    const bh = 58 + lines.length * 22;
    const bx = sale ? W - P - bw : P;
    y += 16;
    rrect(bx, y, bw, bh, 12, sale ? C.orangeBg : C.greenBg, sale ? C.orangeBd : C.greenBd);
    font('800', 26); text((sale ? '↑ ' : '↓ ') + remMoney(e.amount), bx + 18, y + 38, 'left', sale ? C.orange : C.green);
    font('600', 12); text(sale ? 'SALE' : 'RECEIVED', bx + bw - 16, y + 22, 'right', sale ? C.orange : C.green);
    if (e.time) { font('400', 13); text(e.time, bx + bw - 16, y + 40, 'right', C.mute); }
    font('400', 16); lines.forEach((l, i) => text(l, bx + 18, y + 66 + i * 22, 'left', '#374151'));
    y += bh;
    font('600', 15); text(remMoney(e.due) + (e.due < -0.5 ? ' Advance' : ' Due'), sale ? W - P - 6 : P + 6, y + 22, sale ? 'right' : 'left', e.due > 0.5 ? C.mute : C.green);
    y += 28;
  }

  // totals
  y += 24; rrect(P, y, W - 2 * P, 110, 12, '#fff', C.line);
  const one = t.from === t.to, salesLbl = one && t.to === REM.today ? "Today's sales" : one ? 'Sales' : 'Sales (' + (Math.round((new Date(t.to) - new Date(t.from)) / 864e5) + 1) + ' days)';
  font('500', 18); text(salesLbl, P + 18, y + 40, 'left', C.ink); font('700', 19); text('+ ' + remMoney(t.sales), W - P - 18, y + 40, 'right', C.orange);
  g.fillStyle = C.line; g.fillRect(P + 18, y + 56, W - 2 * P - 36, 1);
  font('500', 18); text('Received', P + 18, y + 88, 'left', C.ink); font('700', 19); text('− ' + remMoney(t.received), W - P - 18, y + 88, 'right', C.green);
  y += 110;
  // balance
  y += 16;
  const due = t.balance > 0.5, adv = t.balance < -0.5;
  rrect(P, y, W - 2 * P, 84, 12, due ? C.red : C.green);
  font('600', 20); text(due ? 'Balance Due' : adv ? 'Advance with us' : 'No balance due', P + 22, y + 52, 'left', '#fff');
  font('800', 34); text(remMoney(Math.abs(t.balance)), W - P - 22, y + 55, 'right', '#fff');
  y += 84;
  // footer
  y += 34; font('500', 16);
  text(due ? (REM.upi ? 'Pay by UPI: ' + REM.upi : 'Kindly pay the balance at the earliest.') : 'Thank you for your business!', W / 2, y, 'center', '#374151');
  y += 24; font('400', 12); text('Generated on ' + new Date().toLocaleString('en-IN', { dateStyle: 'medium', timeStyle: 'short' }), W / 2, y, 'center', '#9ca3af');
  y += 22;

  const out = document.createElement('canvas'); out.width = W * SC; out.height = Math.ceil(y * SC);
  out.getContext('2d').drawImage(cv, 0, 0);
  return new Promise(res => out.toBlob(res, 'image/png'));
}

async function openReminder() {
  document.getElementById('reminderText').value = remMessage();
  bootstrap.Modal.getOrCreateInstance(document.getElementById('reminderModal')).show();
  remBlob = await remDraw();
  const img = document.getElementById('reminderImg');
  if (img.src.startsWith('blob:')) URL.revokeObjectURL(img.src);
  img.src = URL.createObjectURL(remBlob);
}

function downloadReminder() {
  if (!remBlob) return;
  const a = document.createElement('a');
  a.href = URL.createObjectURL(remBlob); a.download = REM.file;
  document.body.appendChild(a); a.click(); a.remove();
  setTimeout(() => URL.revokeObjectURL(a.href), 5000);
}

// Phones (secure page): share the image + text straight to WhatsApp. Otherwise: copy the image to the clipboard
// when allowed, download it, and open the customer's WhatsApp chat with the text — paste (Ctrl+V) or attach the image.
async function sendReminder() {
  if (!remBlob) remBlob = await remDraw();
  const msg = document.getElementById('reminderText').value, hint = document.getElementById('reminderHint');
  const file = new File([remBlob], REM.file, { type: 'image/png' });
  try {
    if (navigator.canShare && navigator.canShare({ files: [file] })) { await navigator.share({ files: [file], text: msg }); return; }
  } catch (e) { if (e.name === 'AbortError') return; }
  let copied = false;
  try { if (navigator.clipboard && window.ClipboardItem) { await navigator.clipboard.write([new ClipboardItem({ 'image/png': remBlob })]); copied = true; } } catch (e) {}
  downloadReminder();
  window.open(REM.wa + encodeURIComponent(msg), '_blank');
  hint.innerHTML = copied
    ? '<i class="bi bi-clipboard-check"></i> Image copied — in the WhatsApp chat press <b>Ctrl+V</b> to paste it, then send.'
    : '<i class="bi bi-paperclip"></i> Image saved to Downloads — attach it in the WhatsApp chat (📎 → Photos).';
}
// reopen after changing the date (wait for the footer scripts: Bootstrap)
if (location.hash === '#reminder') document.addEventListener('DOMContentLoaded', openReminder);
</script>
<?php endif; ?>
<?php require_once __DIR__ . '/../includes/footer.php'; ?>
