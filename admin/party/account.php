<?php
/**
 * One account for a party that is both our supplier and our customer (includes/party.php).
 *   GET  ?supplier_id= or ?customer_id=   combined statement, net balance, set off
 *   POST action=make     side, id         make the other record (customer from supplier / supplier from customer) and link
 *        action=link     side, id, other_id
 *        action=unlink   supplier_id
 *        action=setoff   supplier_id, amount, date, note
 */
$back = ($_GET['from_side'] ?? '') === 'customer' || ($_POST['side'] ?? '') === 'customer' ? 'customers' : 'suppliers';   // menu entry to light up
$PAGE_TITLE = 'One Account';
$NAV = $back;
require_once __DIR__ . '/../../includes/header.php';
require_once __DIR__ . '/../../includes/party.php';
need('customers.view');
need('suppliers.view');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $act = post('action');
    $side = post('side') === 'customer' ? 'customer' : 'supplier';
    $id = (int) post('id');
    $go = 'admin/' . $side . 's/view.php?id=' . $id;
    try {
        if ($act === 'make') {
            if ($side === 'supplier') { need('customers.create'); $cid = party_make_customer($id); $sid = $id; }
            else { need('suppliers.create'); $sid = party_make_supplier($id); $cid = $id; }
            flash('Linked as one account — ' . e(one("SELECT name FROM customers WHERE id = ?", [$cid])['name']) . ' is now both a customer and a supplier.');
            redirect('admin/party/account.php?supplier_id=' . $sid . '&from_side=' . $side);
        } elseif ($act === 'link') {
            need('suppliers.edit');
            $other = (int) post('other_id');
            [$sid, $cid] = $side === 'supplier' ? [$id, $other] : [$other, $id];
            party_link($sid, $cid);
            flash('Linked — one account with one balance.');
            redirect('admin/party/account.php?supplier_id=' . $sid . '&from_side=' . $side);
        } elseif ($act === 'unlink') {
            need('suppliers.edit');
            $sid = (int) post('supplier_id');
            party_unlink($sid);
            flash('Unlinked — the customer and the supplier have separate accounts again. Nothing was deleted.', 'warning');
            redirect('admin/suppliers/view.php?id=' . $sid);
        } elseif ($act === 'setoff') {
            need('payments.receive');
            need('suppliers.pay');
            $sid = (int) post('supplier_id');
            $cid = supplier_customer_id($sid);
            if (!$cid) throw new RuntimeException('This supplier is not linked to a customer.');
            $date = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) post('date')) ? post('date') : today();
            party_setoff($cid, $sid, num(post('amount')), $date, post('note'), (int) $U['id']);
            flash('Set off ' . inr(num(post('amount'))) . ' — taken off both what they owe us and what we owe them.');
            redirect('admin/party/account.php?supplier_id=' . $sid . '&from_side=' . (post('from_side') === 'customer' ? 'customer' : 'supplier'));
        }
    } catch (Throwable $e) {
        flash(e($e->getMessage()), 'danger');
    }
    redirect(isset($sid) && $sid ? 'admin/party/account.php?supplier_id=' . $sid : $go);
}

$sid = (int) get('supplier_id') ?: (int) customer_supplier_id((int) get('customer_id'));
$cid = $sid ? supplier_customer_id($sid) : null;
if (!$sid || !$cid) {
    echo '<div class="alert alert-warning">This supplier and customer are not linked as one account.' . (party_link_ready() ? '' : ' (Database update needed: run <code>php tools/migrate.php</code>.)') . '</div>';
    require __DIR__ . '/../../includes/footer.php';
    exit;
}
$R = date_range('all');
$L = party_ledger($cid, $sid, $R['from'], $R['to']);
$b = party_balances($cid, $sid);
$max = party_setoff_max($cid, $sid);
$fromSide = get('from_side') === 'customer' ? 'customer' : 'supplier';
$drcr = fn($n) => money(abs($n)) . (abs($n) < 0.005 ? '' : ($n > 0 ? ' Dr' : ' Cr'));
$canSet = can('payments.receive') && can('suppliers.pay');
?>
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
  <div><h4 class="mb-0"><i class="bi bi-arrow-left-right text-primary"></i> <?= e($L['supplier']['name']) ?> <span class="text-muted fs-6">— one account</span></h4>
    <div class="small text-muted">Customer <a href="<?= url('admin/customers/view.php?id=' . $cid) ?>"><?= e($L['customer']['name']) ?></a>
      · Supplier <a href="<?= url('admin/suppliers/view.php?id=' . $sid) ?>"><?= e($L['supplier']['name']) ?></a></div></div>
  <div class="d-flex flex-wrap gap-2 d-print-none">
    <?php if (can('bills.create')): ?><a class="btn btn-outline-primary" href="<?= url('admin/invoices/edit.php?customer_id=' . $cid) ?>"><i class="bi bi-receipt"></i> Bill to them</a><?php endif; ?>
    <?php if (can('suppliers.goods')): ?><a class="btn btn-outline-success" href="<?= url('admin/suppliers/goods.php?supplier_id=' . $sid) ?>"><i class="bi bi-box-arrow-right"></i> Give goods</a><?php endif; ?>
    <?php if (can('purchases.create')): ?><a class="btn btn-outline-primary" href="<?= url('admin/purchases/edit.php?supplier_id=' . $sid) ?>"><i class="bi bi-truck"></i> Purchase</a><?php endif; ?>
    <?php $pdfQs = 'supplier_id=' . $sid . '&from=' . urlencode($R['from']) . '&to=' . urlencode($R['to']); ?>
    <?php if (can('reminders.send')): ?><button type="button" class="btn btn-success" data-bs-toggle="modal" data-bs-target="#waModal"><i class="bi bi-whatsapp"></i> WhatsApp</button><?php endif; ?>
    <a class="btn btn-outline-danger" target="_blank" href="<?= url('admin/party/statement_pdf.php?' . $pdfQs) ?>"><i class="bi bi-file-earmark-pdf"></i> Statement PDF</a>
    <a class="btn btn-outline-secondary" href="<?= url('admin/party/statement_pdf.php?' . $pdfQs . '&dl=1') ?>" title="Download PDF"><i class="bi bi-download"></i></a>
    <button class="btn btn-outline-secondary" onclick="window.print()"><i class="bi bi-printer"></i> Print</button>
  </div>
</div>
<div class="d-none d-print-block mb-2"><strong><?= e(company_name()) ?></strong> — Account of <?= e($L['supplier']['name']) ?> · <?= e($R['label']) ?></div>

<div class="row g-3 mb-3">
  <div class="col-md-4"><div class="card stat-card mb-0"><div class="card-body"><div class="stat-label">Net balance</div>
    <div class="stat-value <?= $b['net'] > 0.5 ? 'text-danger' : ($b['net'] < -0.5 ? 'text-primary' : 'text-success') ?>"><?= e(party_net_text($b['net'])) ?></div></div></div></div>
  <div class="col-6 col-md-4"><div class="card stat-card mb-0"><div class="card-body"><div class="stat-label">As customer — they owe us</div>
    <div class="stat-value"><?= inr($b['cust']) ?></div><div class="small text-muted">bills − their payments − goods from them</div></div></div></div>
  <div class="col-6 col-md-4"><div class="card stat-card mb-0"><div class="card-body"><div class="stat-label">As supplier — we owe them</div>
    <div class="stat-value"><?= inr($b['supp']) ?></div><div class="small text-muted">purchases − our payments − returns − goods given</div></div></div></div>
</div>

<div class="row g-3">
  <div class="col-xl-8">
    <div class="card">
      <div class="card-body py-2 border-bottom d-print-none"><form class="row g-2 align-items-end">
        <input type="hidden" name="supplier_id" value="<?= $sid ?>"><input type="hidden" name="from_side" value="<?= $fromSide ?>">
        <?= date_range_field($R, 'Period') ?>
        <div class="col-auto"><button class="btn btn-primary">Go</button></div>
      </form></div>
      <div class="table-responsive"><table class="table table-sm mb-0" data-pager>
        <thead><tr><th>Date</th><th>Particulars</th><th>Ref.</th><th class="num">Debit</th><th class="num">Credit</th><th class="num">Balance</th><th class="no-sort no-export text-nowrap d-print-none">Action</th></tr></thead>
        <tbody>
          <?php foreach (array_reverse($L['rows']) as $r):   /* newest first; the balance column is the balance after each entry */
            $link = match (true) {
                $r['side'] === 'customer' && $r['type'] === 'credit_note' => url('admin/invoices/credit_note.php?id=' . $r['id']),
                $r['side'] === 'customer' && !empty($r['invoice_id']) => url('admin/invoices/view.php?id=' . $r['invoice_id']),
                $r['side'] === 'customer' && $r['type'] === 'goods' => url('admin/customers/view.php?id=' . $cid . '#g' . $r['id']),
                $r['side'] === 'supplier' && $r['type'] === 'purchase' => url('admin/purchases/view.php?id=' . $r['id']),
                $r['side'] === 'supplier' && $r['type'] === 'return' => url('admin/purchases/return.php?id=' . $r['id']),
                $r['side'] === 'supplier' && $r['type'] === 'goods' => url('admin/suppliers/goods_pdf.php?id=' . $r['id']),
                default => '',
            }; ?>
          <tr>
            <td class="text-nowrap" data-sort="<?= e($r['date']) ?>"><?= date('d-M-Y', strtotime($r['date'])) ?></td>
            <td class="small"><span class="badge party-side party-<?= $r['side'] ?>"><?= $r['side'] === 'customer' ? 'Sales' : 'Purchase' ?></span> <?= e($r['particulars']) ?></td>
            <td class="small text-nowrap"><?= $link ? '<a href="' . e($link) . '">' . e($r['ref']) . '</a>' : e($r['ref']) ?></td>
            <td class="num text-danger"><?= $r['debit'] ? money($r['debit']) : '' ?></td>
            <td class="num text-success"><?= $r['credit'] ? money($r['credit']) : '' ?></td>
            <td class="num text-nowrap fw-semibold"><?= $drcr($r['balance']) ?></td>
            <td class="text-end text-nowrap d-print-none"><?= $r['side'] === 'supplier' ? supplier_row_actions($r['type'], (int) $r['id'])
                : ($link ? '<a class="btn btn-sm btn-icon btn-outline-secondary" href="' . e($link) . '" title="Open"><i class="bi bi-eye"></i></a>' : '') ?></td>
          </tr>
          <?php endforeach; ?>
          <?php if (!$L['rows']): ?><tr><td colspan="7" class="text-center text-muted py-3">No entries in this period</td></tr><?php endif; ?>
        </tbody>
        <tfoot>
          <tr class="ledger-open"><td colspan="3"><i class="bi bi-flag"></i> Opening balance<?= $L['from'] ? ' · ' . date('d-M-Y', strtotime($L['from'])) : '' ?></td><td></td><td></td><td class="num fw-semibold"><?= $drcr($L['opening']) ?></td><td class="d-print-none"></td></tr>
          <tr class="fw-bold"><td colspan="3">Total / closing balance</td><td class="num"><?= money($L['debit']) ?></td><td class="num"><?= money($L['credit']) ?></td><td class="num"><?= $drcr($L['closing']) ?></td><td class="d-print-none"></td></tr>
        </tfoot>
      </table></div>
      <div class="card-body py-2 small text-muted">Debit = they owe us more (our bills, goods given to them, money we paid them). Credit = they owe us less (their payments,
        goods we got from them, our purchases from them). <strong>Dr</strong> balance = they owe us, <strong>Cr</strong> = we owe them.</div>
    </div>
  </div>
  <div class="col-xl-4 d-print-none">
    <?php if ($canSet): ?>
    <div class="card mb-3"><div class="card-header"><i class="bi bi-arrow-left-right"></i> Set off</div><div class="card-body">
      <?php if ($max > 0.5): ?>
        <p class="small text-muted">They owe us <?= inr($b['cust']) ?> and we owe them <?= inr($b['supp']) ?>. Setting off takes the same amount off both — no cash changes hands.</p>
        <form method="post" class="row g-2"><?= csrf_field() ?>
          <input type="hidden" name="action" value="setoff"><input type="hidden" name="supplier_id" value="<?= $sid ?>"><input type="hidden" name="from_side" value="<?= $fromSide ?>">
          <div class="col-6"><label class="form-label">Amount ₹</label><input class="form-control num" name="amount" value="<?= e(number_format($max, 2, '.', '')) ?>" required></div>
          <div class="col-6"><label class="form-label">Date</label><input type="date" class="form-control" name="date" value="<?= today() ?>" max="<?= today() ?>"></div>
          <div class="col-12"><label class="form-label">Note</label><input class="form-control" name="note" maxlength="150" placeholder="optional"></div>
          <div class="col-12"><button class="btn btn-primary w-100"><i class="bi bi-check2-circle"></i> Set off</button></div>
        </form>
        <div class="small text-muted mt-2">Up to <?= inr($max) ?>. After this the net stays <?= e(party_net_text($b['net'])) ?>.</div>
      <?php else: ?>
        <div class="small text-muted">Nothing to set off — <?= $b['cust'] <= 0.5 ? 'they do not owe us anything as a customer' : 'we do not owe them anything as a supplier' ?>. The net balance is the account.</div>
      <?php endif; ?>
    </div></div>
    <?php endif; ?>
    <div class="card mb-3"><div class="card-body small">
      <div class="fw-semibold mb-2">Money</div>
      <div class="d-grid gap-2">
        <?php if (can('payments.receive')): ?><a class="btn btn-sm btn-outline-success" href="<?= url('admin/customers/view.php?id=' . $cid) ?>"><i class="bi bi-arrow-down-left"></i> They paid us — on the customer page</a><?php endif; ?>
        <?php if (can('suppliers.pay')): ?><a class="btn btn-sm btn-outline-primary" href="<?= url('admin/suppliers/view.php?id=' . $sid) ?>"><i class="bi bi-arrow-up-right"></i> We paid them — on the supplier page</a><?php endif; ?>
      </div>
      <div class="text-muted mt-2">Either page is fine: everything lands in this one account.</div>
    </div></div>
    <?php if (can('suppliers.edit')): ?>
    <form method="post" onsubmit="return confirm('Unlink? The customer and the supplier keep all their entries but get separate balances again.')"><?= csrf_field() ?>
      <input type="hidden" name="action" value="unlink"><input type="hidden" name="supplier_id" value="<?= $sid ?>">
      <button class="btn btn-sm btn-link text-danger p-0"><i class="bi bi-link-45deg"></i> Unlink customer and supplier</button></form>
    <?php endif; ?>
  </div>
</div>
<?php if (can('reminders.send')):
  $waPhone = party_whatsapp_phone($L);
  $waBase = $waPhone !== '' && wa_link($waPhone, '') !== '#' ? wa_link($waPhone, '') : 'https://wa.me/?text=';
  $pdfName = party_statement_pdf_name($L); ?>
<!-- WhatsApp: the account statement PDF + a summary message -->
<div class="modal fade" id="waModal" tabindex="-1">
  <div class="modal-dialog modal-dialog-centered"><div class="modal-content">
    <div class="modal-header py-2"><h6 class="modal-title"><i class="bi bi-whatsapp text-success"></i> Send account statement — <?= e($L['customer']['name']) ?></h6>
      <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
    <div class="modal-body">
      <div class="d-flex align-items-center gap-2 p-2 mb-2 rounded border bg-light-subtle">
        <i class="bi bi-file-earmark-pdf-fill text-danger fs-3"></i>
        <div class="flex-grow-1 small"><div class="fw-semibold text-break"><?= e($pdfName) ?></div><div class="text-muted"><?= e($R['label']) ?> · net <?= e(party_net_text($L['closing'])) ?></div></div>
        <a class="btn btn-sm btn-outline-secondary" target="_blank" href="<?= url('admin/party/statement_pdf.php?' . $pdfQs) ?>" title="Open the PDF"><i class="bi bi-eye"></i></a>
      </div>
      <div class="small mb-2"><?= $waPhone !== '' ? 'To <strong>' . e($waPhone) . '</strong>' : '<span class="text-warning"><i class="bi bi-exclamation-triangle"></i> No phone number saved — you choose the chat in WhatsApp.</span>' ?></div>
      <label class="form-label small mb-1" for="waText">Message (sent with the PDF)</label>
      <textarea class="form-control form-control-sm" id="waText" rows="11"><?= e(party_whatsapp_text($L)) ?></textarea>
      <div class="small text-muted mt-2" id="waHint"></div>
    </div>
    <div class="modal-footer py-2">
      <a class="btn btn-sm btn-outline-secondary me-auto" href="<?= url('admin/party/statement_pdf.php?' . $pdfQs . '&dl=1') ?>"><i class="bi bi-download"></i> PDF</a>
      <button type="button" class="btn btn-sm btn-success" id="waSend"><i class="bi bi-whatsapp"></i> Send on WhatsApp</button>
    </div>
  </div></div>
</div>
<script>
// Phones: share the PDF + message straight to WhatsApp. Computers: the PDF is downloaded and the chat opens with the
// message — attach the PDF there (📎 → Document).
(() => {
  const PDF = <?= json_encode(url('admin/party/statement_pdf.php?' . $pdfQs)) ?>, NAME = <?= json_encode($pdfName) ?>, WA = <?= json_encode($waBase) ?>;
  const btn = document.getElementById('waSend'), hint = document.getElementById('waHint');
  let blob = null;
  const getPdf = async () => {
    if (blob) return blob;
    const r = await fetch(PDF, { credentials: 'same-origin' });
    if (!r.ok || !(r.headers.get('content-type') || '').includes('pdf')) throw new Error('The statement PDF could not be made.');
    return blob = await r.blob();
  };
  btn.addEventListener('click', async () => {
    const msg = document.getElementById('waText').value, label = btn.innerHTML;
    btn.disabled = true; btn.innerHTML = '<span class="spinner-border spinner-border-sm"></span> Preparing…';
    try {
      const file = new File([await getPdf()], NAME, { type: 'application/pdf' });
      if (navigator.canShare && navigator.canShare({ files: [file] })) {
        try { await navigator.share({ files: [file], text: msg }); return; } catch (e) { if (e.name === 'AbortError') return; }
      }
      const a = document.createElement('a'); a.href = URL.createObjectURL(file); a.download = NAME;
      document.body.appendChild(a); a.click(); a.remove(); setTimeout(() => URL.revokeObjectURL(a.href), 5000);
      window.open(WA + encodeURIComponent(msg), '_blank');
      hint.innerHTML = '<i class="bi bi-paperclip"></i> PDF saved to Downloads — in the WhatsApp chat attach it (📎 → Document), then send.';
    } catch (e) {
      hint.innerHTML = '<span class="text-danger"><i class="bi bi-exclamation-triangle"></i> ' + e.message + '</span>';
    } finally { btn.disabled = false; btn.innerHTML = label; }
  });
})();
</script>
<?php endif; ?>
<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
