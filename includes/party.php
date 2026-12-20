<?php
/**
 * One party, one account: a supplier who is also a customer (we buy from them, and we sell / give goods to them,
 * they pay us …). The supplier row points at its customer record (suppliers.customer_id, V025).
 *
 * Each side keeps its own documents — bills on the customer, purchases on the supplier — so stock, GST and
 * sales / purchase reports stay exactly as they are. The party account (admin/party/account.php) puts both
 * ledgers together with ONE net balance:
 *     net = customer balance (they owe us) − supplier balance (we owe them)      > 0 they owe us · < 0 we owe them
 * In the combined statement Debit = they owe us more (our bills, money we paid them, goods they took, returns),
 * Credit = they owe us less (their payments, goods we got from them, our purchases from them).
 *
 * "Set off" settles one side against the other: a customer receipt and a supplier payment of the same amount
 * (mode "Set off", no money moves), so both balances go down and the net stays the same.
 */
require_once __DIR__ . '/customer_ledger.php';
require_once __DIR__ . '/stock_ops.php';

/** Is the database updated for linking (V025)? */
function party_link_ready(): bool
{
    static $ok = null;
    if ($ok === null) {
        try { q("SELECT customer_id FROM suppliers LIMIT 0"); $ok = true; } catch (PDOException $e) { $ok = false; }
    }
    return $ok;
}

/** The customer record of a supplier, or null. */
function supplier_customer_id(int $supplierId): ?int
{
    if (!party_link_ready()) return null;
    $c = scalar("SELECT s.customer_id FROM suppliers s JOIN customers c ON c.id = s.customer_id WHERE s.id = ?", [$supplierId]);
    return $c ? (int) $c : null;
}

/** The supplier record of a customer, or null. */
function customer_supplier_id(int $customerId): ?int
{
    if (!party_link_ready()) return null;
    $s = scalar("SELECT id FROM suppliers WHERE customer_id = ?", [$customerId]);
    return $s ? (int) $s : null;
}

/** Link a supplier and a customer as one party. Throws when either is already linked to someone else. */
function party_link(int $supplierId, int $customerId): void
{
    if (!party_link_ready()) throw new RuntimeException('Linking needs a database update first: run php tools/migrate.php on the server.');
    $s = one("SELECT id, name, customer_id FROM suppliers WHERE id = ?", [$supplierId]);
    $c = one("SELECT id, name FROM customers WHERE id = ?", [$customerId]);
    if (!$s || !$c) throw new RuntimeException('Supplier or customer not found.');
    if ($s['customer_id'] && (int) $s['customer_id'] !== $customerId) throw new RuntimeException($s['name'] . ' is already linked to another customer — unlink it first.');
    $other = scalar("SELECT name FROM suppliers WHERE customer_id = ? AND id <> ?", [$customerId, $supplierId]);
    if ($other) throw new RuntimeException($c['name'] . ' is already linked to the supplier ' . $other . '.');
    q("UPDATE suppliers SET customer_id = ? WHERE id = ?", [$customerId, $supplierId]);
}

function party_unlink(int $supplierId): void
{
    if (party_link_ready()) q("UPDATE suppliers SET customer_id = NULL WHERE id = ?", [$supplierId]);
}

/** Make a customer record from a supplier (same name, phone, GSTIN, address) and link them. Returns the customer id. */
function party_make_customer(int $supplierId): int
{
    $s = one("SELECT * FROM suppliers WHERE id = ?", [$supplierId]);
    if (!$s) throw new RuntimeException('Supplier not found.');
    if ($cid = supplier_customer_id($supplierId)) return $cid;
    return (int) in_tx(function () use ($s) {
        $gst = trim((string) $s['gstin']);
        $cid = insert('customers', ['name' => $s['name'], 'legal_name' => $gst !== '' ? ($s['legal_name'] ?? null ?: $s['name']) : null, 'customer_type' => $gst !== '' ? 'dealer' : 'retail',
                                    'phone' => $s['phone'], 'whatsapp' => $s['phone'], 'gstin' => $gst ?: null, 'state_code' => $s['state_code'],
                                    'address' => $s['address'], 'opening_balance' => 0, 'active' => 1]);
        party_link((int) $s['id'], $cid);
        return $cid;
    });
}

/** Make a supplier record from a customer and link them. Returns the supplier id. */
function party_make_supplier(int $customerId): int
{
    $c = one("SELECT * FROM customers WHERE id = ?", [$customerId]);
    if (!$c) throw new RuntimeException('Customer not found.');
    if ($sid = customer_supplier_id($customerId)) return $sid;
    return (int) in_tx(function () use ($c) {
        $sid = insert('suppliers', ['name' => $c['name'], 'phone' => $c['phone'] ?: $c['whatsapp'], 'gstin' => $c['gstin'], 'state_code' => $c['state_code'],
                                    'address' => $c['address'], 'opening_balance' => 0, 'active' => 1]);
        party_link($sid, (int) $c['id']);
        return $sid;
    });
}

/** Both balances and the net: ['cust' => they owe us, 'supp' => we owe them, 'net' => cust − supp]. */
function party_balances(int $customerId, int $supplierId): array
{
    $cb = customer_balance($customerId);
    $sb = supplier_balance($supplierId);
    return ['cust' => $cb, 'supp' => $sb, 'net' => round($cb - $sb, 2)];
}

/** "₹1,200 they owe us" / "₹800 we owe them" / "Settled" for a net amount. */
function party_net_text(float $net): string
{
    if (abs($net) < 0.5) return 'Settled';
    return inr(abs($net)) . ($net > 0 ? ' they owe us' : ' we owe them');
}

/** Combined statement of a party for a date range (rows of both ledgers, each marked with its side). */
function party_ledger(int $customerId, int $supplierId, string $from, string $to): array
{
    $C = customer_ledger($customerId, $from, $to);
    $S = supplier_ledger($supplierId, $from, $to);
    $rows = [];
    $rank = ['bill' => 0, 'paid_at_bill' => 1, 'payment' => 2, 'goods' => 3, 'credit_note' => 4];
    foreach ($C['rows'] as $r) $rows[] = ['side' => 'customer', 'k' => $rank[$r['type']] ?? 5] + $r;
    foreach ($S['rows'] as $r) {
        // supplier statement: credit = we owe more (purchase), debit = we owe less → same columns here
        if ($r['type'] === 'goods') $r['particulars'] = preg_replace('/^Goods taken by supplier/', 'Goods given to them', $r['particulars']);
        if ($r['type'] === 'payment' && ($r['mode'] ?? '') !== 'Set off') $r['particulars'] = preg_replace(['/^Received from supplier/', '/^Payment made/'], ['Received from them', 'Paid to them'], $r['particulars']);
        $rows[] = ['side' => 'supplier', 'k' => 10 + ($r['k'] ?? 0), 'invoice_id' => null] + $r;
    }
    foreach ($rows as &$r) {   // set-off pairs: say what they are, once per side
        if (($r['mode'] ?? '') !== 'Set off') continue;
        $extra = preg_replace('/^Set off against (supplier|customer) account( – )?/', '', (string) ($r['note'] ?? ''));
        if ($r['side'] === 'supplier') $extra = preg_replace('/^.*Set off against customer account( – )?/', '', (string) $r['particulars']);
        $r['particulars'] = ($r['side'] === 'customer' ? 'Set off – settled against what we owe them' : 'Set off – settled against what they owe us')
                          . ($extra !== '' && $r['side'] === 'customer' ? ' (' . $extra . ')' : '');
    }
    unset($r);
    usort($rows, fn($a, $b) => [$a['date'], $a['k'], $a['id']] <=> [$b['date'], $b['k'], $b['id']]);
    $opening = round($C['opening'] - $S['opening'], 2);
    $bal = $opening; $dr = $cr = 0.0;
    foreach ($rows as &$r) {
        $bal += $r['debit'] - $r['credit'];
        $r['balance'] = round($bal, 2);
        $dr += $r['debit']; $cr += $r['credit'];
    }
    unset($r);
    return ['customer' => $C['customer'], 'supplier' => $S['supplier'], 'from' => $from, 'to' => $to, 'opening' => $opening,
            'rows' => $rows, 'debit' => round($dr, 2), 'credit' => round($cr, 2), 'closing' => round($bal, 2)];
}

/** Most that can be set off now: the smaller of "they owe us" and "we owe them" (0 when one side owes nothing). */
function party_setoff_max(int $customerId, int $supplierId): float
{
    $b = party_balances($customerId, $supplierId);
    return max(0.0, round(min($b['cust'], $b['supp']), 2));
}

/**
 * Settle $amount of what they owe us against what we owe them: a customer receipt + a supplier payment, both
 * mode "Set off" (no cash; left out of the collections report). Returns [customer payment id, supplier payment id].
 */
function party_setoff(int $customerId, int $supplierId, float $amount, string $date, ?string $note, int $userId): array
{
    $amount = round($amount, 2);
    $max = party_setoff_max($customerId, $supplierId);
    if ($amount <= 0) throw new RuntimeException('Enter the amount to set off.');
    if ($amount > $max + 0.004) throw new RuntimeException('At most ' . inr($max) . ' can be set off now (the smaller of what they owe us and what we owe them).');
    $note = trim((string) $note);
    return in_tx(function () use ($customerId, $supplierId, $amount, $date, $note, $userId) {
        $cp = insert('customer_payments', ['customer_id' => $customerId, 'amount' => $amount, 'mode' => 'Set off', 'paid_on' => $date, 'account_only' => 1,
                                           'note' => mb_substr('Set off against supplier account' . ($note !== '' ? ' – ' . $note : ''), 0, 255), 'created_by' => $userId]);
        $sp = insert('supplier_payments', ['supplier_id' => $supplierId, 'amount' => $amount, 'mode' => 'Set off', 'paid_on' => $date,
                                           'note' => mb_substr('Set off against customer account' . ($note !== '' ? ' – ' . $note : ''), 0, 255), 'created_by' => $userId]);
        return [$cp, $sp];
    });
}

/**
 * Small card for the customer / supplier page: linked party + net balance + "One account" button, or the
 * buttons to make / link the other side. $side = 'customer' | 'supplier', $id = that record.
 */
function party_card_html(string $side, int $id): string
{
    $sid = $side === 'supplier' ? $id : customer_supplier_id($id);
    $cid = $side === 'customer' ? $id : ($sid ? supplier_customer_id($sid) : null);
    $other = $side === 'customer' ? 'supplier' : 'customer';
    ob_start(); ?>
    <div class="card party-card mb-3"><div class="card-body">
      <div class="d-flex align-items-center gap-2 mb-2"><span class="party-ico"><i class="bi bi-arrow-left-right"></i></span>
        <div class="fw-semibold">One account</div></div>
      <?php if (!party_link_ready()): ?>
        <div class="small text-muted">Also a <?= $other ?>? Linking them into one account needs a database update: run <code>php tools/migrate.php</code> on the server.</div>
      <?php elseif ($cid && $sid):
        $b = party_balances($cid, $sid);
        $otherRow = $side === 'customer' ? one("SELECT id, name FROM suppliers WHERE id = ?", [$sid]) : one("SELECT id, name FROM customers WHERE id = ?", [$cid]); ?>
        <div class="small text-muted mb-1">Also a <?= $other ?>:
          <a href="<?= url('admin/' . $other . 's/view.php?id=' . $otherRow['id']) ?>"><?= e($otherRow['name']) ?></a></div>
        <div class="party-net <?= $b['net'] > 0.5 ? 'owe-us' : ($b['net'] < -0.5 ? 'we-owe' : '') ?>"><?= e(party_net_text($b['net'])) ?></div>
        <div class="small text-muted mb-2">They owe us <?= inr(max(0, $b['cust'])) ?><?= $b['cust'] < -0.5 ? ' (advance ' . inr(-$b['cust']) . ')' : '' ?>
          · we owe them <?= inr(max(0, $b['supp'])) ?><?= $b['supp'] < -0.5 ? ' (they owe ' . inr(-$b['supp']) . ')' : '' ?></div>
        <a class="btn btn-primary btn-sm w-100" href="<?= url('admin/party/account.php?supplier_id=' . $sid . '&from_side=' . $side) ?>"><i class="bi bi-journal-text"></i> Open one account<?= party_setoff_max($cid, $sid) > 0.5 ? ' · set off' : '' ?></a>
      <?php else: ?>
        <div class="small text-muted mb-2">Do you also <?= $side === 'supplier' ? 'sell or give goods to this supplier' : 'buy from this customer' ?>?
          Make them a <?= $other ?> too and keep <strong>one account</strong> with one balance.</div>
        <?php $canMake = $side === 'supplier' ? can('customers.create') : can('suppliers.create'); $canLink = can('suppliers.edit'); ?>
        <?php if ($canMake): ?>
        <form method="post" action="<?= url('admin/party/account.php') ?>" class="mb-2"><?= csrf_field() ?>
          <input type="hidden" name="action" value="make"><input type="hidden" name="side" value="<?= $side ?>"><input type="hidden" name="id" value="<?= $id ?>">
          <button class="btn btn-outline-primary btn-sm w-100"><i class="bi bi-plus-lg"></i> Make a <?= $other ?> too</button></form>
        <?php endif; ?>
        <?php if ($canLink):
          $opts = $side === 'supplier'
            ? all("SELECT c.id, c.name, c.phone FROM customers c WHERE c.active = 1 AND NOT EXISTS (SELECT 1 FROM suppliers s WHERE s.customer_id = c.id) ORDER BY c.name")
            : all("SELECT id, name, phone FROM suppliers WHERE active = 1 AND customer_id IS NULL ORDER BY name"); ?>
          <?php if ($opts): ?>
          <form method="post" action="<?= url('admin/party/account.php') ?>" class="d-flex gap-1"><?= csrf_field() ?>
            <input type="hidden" name="action" value="link"><input type="hidden" name="side" value="<?= $side ?>"><input type="hidden" name="id" value="<?= $id ?>">
            <select class="form-select form-select-sm js-search" name="other_id" required><option value="">…or link an existing <?= $other ?></option>
              <?php foreach ($opts as $o): ?><option value="<?= $o['id'] ?>"><?= e($o['name']) ?><?= $o['phone'] ? ' · ' . e($o['phone']) : '' ?></option><?php endforeach; ?></select>
            <button class="btn btn-sm btn-outline-secondary" title="Link"><i class="bi bi-link-45deg"></i></button></form>
          <?php endif; ?>
        <?php endif; ?>
      <?php endif; ?>
    </div></div>
    <?php return (string) ob_get_clean();
}

/** Totals of a party statement for the PDF summary. Set-off pairs are left out of received / paid (they cancel out). */
function party_ledger_totals(array $L): array
{
    $t = ['sales' => 0.0, 'goods_given' => 0.0, 'purchases' => 0.0, 'goods_got' => 0.0, 'received' => 0.0, 'paid' => 0.0, 'setoff' => 0.0];
    foreach ($L['rows'] as $r) {
        $setoff = ($r['mode'] ?? '') === 'Set off';
        if ($setoff) { $t['setoff'] += $r['side'] === 'customer' ? $r['credit'] : 0; continue; }
        match (true) {
            $r['side'] === 'customer' && $r['type'] === 'bill'     => $t['sales'] += $r['debit'] - $r['credit'],
            $r['side'] === 'customer' && $r['type'] === 'credit_note' => $t['sales'] -= $r['credit'],   // sales return
            $r['side'] === 'customer' && $r['type'] === 'goods'    => $t['goods_got'] += $r['credit'],
            $r['side'] === 'supplier' && $r['type'] === 'goods'    => $t['goods_given'] += $r['debit'],
            $r['side'] === 'supplier' && $r['type'] === 'purchase' => $t['purchases'] += $r['credit'],
            $r['side'] === 'supplier' && $r['type'] === 'return'   => $t['purchases'] -= $r['debit'],
            default => [$t['received'] += $r['credit'], $t['paid'] += $r['debit']],
        };
    }
    return array_map(fn($v) => round($v, 2), $t);
}

function party_statement_pdf_name(array $L): string
{
    require_once APP_ROOT . '/includes/invoice_pdf.php';
    $d = fn($x) => strtolower(date('d_M_Y', strtotime($x)));
    $span = $L['from'] ? $d($L['from']) . '_to_' . $d($L['to'] ?: today()) : 'upto_' . $d($L['to'] ?: today());
    return pdf_slug($L['supplier']['name']) . '_account_statement_' . $span . '.pdf';
}

/** Account statement PDF of a party (both sides in one statement, one balance). Same look as the supplier statement. */
function party_statement_pdf_bytes(array $L): string
{
    require_once APP_ROOT . '/includes/invoice_pdf.php';
    $s = $L['supplier']; $c = $L['customer'];
    $logo = pdf_image_uri(APP_ROOT . '/' . ltrim((string) setting('company_logo', ''), '/'), 300);
    $addr = trim(preg_replace('/\s*\n\s*/', ', ', (string) setting('company_address', '')));
    $d = fn($x) => date('d-M-Y', strtotime($x));
    $drcr = fn($n) => money(abs($n)) . (abs($n) < 0.005 ? '' : ($n > 0 ? ' Dr' : ' Cr'));
    $period = !$L['from'] && !$L['to'] ? 'All transactions up to ' . $d(today()) : ($L['from'] ? $d($L['from']) : 'Start') . '  to  ' . $d($L['to'] ?: today());
    $T = party_ledger_totals($L);
    $phone = $c['phone'] ?: ($c['whatsapp'] ?: $s['phone']);
    $gstin = $c['gstin'] ?: $s['gstin'];
    $address = trim((string) ($c['address'] ?: $s['address']));
    ob_start(); ?>
<!doctype html>
<html><head><meta charset="utf-8">
<style>
  @page { size: A4; margin: 26pt 26pt 38pt 26pt; }
  body { font-family: "DejaVu Sans", sans-serif; font-size: 8pt; color: #1f2937; margin: 0; line-height: 1.35; }
  table { border-collapse: collapse; width: 100%; } td, th { padding: 0; vertical-align: top; }
  .r { text-align: right; } .b { font-weight: bold; } .muted { color: #6b7280; }
  .co { font-size: 16pt; font-weight: bold; color: #312e81; }
  .doc-title { background: #312e81; color: #fff; font-size: 11pt; font-weight: bold; letter-spacing: 1.2pt; text-align: center; padding: 6pt 0; }
  .accent { height: 3pt; background: #4f46e5; margin: 8pt 0; }
  .box { border: 0.75pt solid #cbd5e1; padding: 6pt 8pt; }
  .lbl { font-size: 6.8pt; letter-spacing: .6pt; text-transform: uppercase; color: #6b7280; font-weight: bold; }
  .sum td { border: 0.75pt solid #cbd5e1; padding: 5pt 6pt; width: 16.6%; } .sum .v { font-size: 9pt; font-weight: bold; margin-top: 2pt; }
  .led { margin-top: 10pt; } .led thead { display: table-header-group; }
  .led th { background: #312e81; color: #fff; font-size: 7pt; padding: 5pt 4pt; text-align: left; } .led th.r { text-align: right; }
  .led td { padding: 4pt 4pt; border-bottom: 0.5pt solid #e5e7eb; font-size: 7.8pt; }
  .led tr.alt td { background: #f7f7fd; }
  .led tr.ob td, .led tfoot td { background: #eef0fb; font-weight: bold; }
  .led tfoot td { border-top: 1pt solid #312e81; border-bottom: 1pt solid #312e81; padding: 5pt 4pt; }
  .side { font-size: 6pt; font-weight: bold; padding: 0.5pt 3pt; border-radius: 2pt; }
  .s-customer { background: #ffedd5; color: #c2410c; } .s-supplier { background: #e0e7ff; color: #3730a3; }
  .owe { color: #b91c1c; } .ok { color: #15803d; } .we { color: #3730a3; }
</style></head>
<body>
  <table><tr>
    <td style="width:62pt; vertical-align:middle"><?php if ($logo): ?><img src="<?= $logo ?>" style="width:56pt"><?php endif; ?></td>
    <td style="padding-left:6pt; vertical-align:middle">
      <div class="co"><?= e(strtoupper(company_name())) ?></div>
      <div style="font-size:7.6pt; color:#374151"><?= e($addr) ?><br><?= e(setting('company_phone', '')) ?>
        <?php if (setting('company_gstin')): ?><br><b>GSTIN: <?= e(setting('company_gstin')) ?></b><?php endif; ?></div>
    </td>
    <td style="width:170pt; vertical-align:middle">
      <div class="doc-title">ACCOUNT STATEMENT</div>
      <div style="text-align:center; font-size:7.4pt; padding-top:4pt"><?= e($period) ?></div>
    </td>
  </tr></table>
  <div class="accent"></div>
  <table><tr>
    <td style="width:55%; padding-right:6pt"><div class="box">
      <div class="lbl">Party · customer &amp; supplier</div>
      <div class="b" style="font-size:9.5pt; margin-top:2pt"><?= e(strtoupper($c['legal_name'] ?: $c['name'])) ?></div>
      <?php if ($address !== ''): ?><div><?= nl2br(e($address)) ?></div><?php endif; ?>
      <?php if ($phone): ?><div>Ph: <?= e($phone) ?></div><?php endif; ?>
      <?php if ($gstin): ?><div>GSTIN: <b><?= e($gstin) ?></b></div><?php endif; ?>
    </div></td>
    <td><div class="box">
      <div class="lbl">Statement Date</div><div class="b" style="margin-top:2pt"><?= $d(today()) ?></div>
      <div class="lbl" style="margin-top:5pt">Net balance as on <?= $d($L['to'] && $L['to'] < today() ? $L['to'] : today()) ?></div>
      <div class="b <?= $L['closing'] > 0.005 ? 'owe' : ($L['closing'] < -0.005 ? 'we' : 'ok') ?>" style="font-size:12pt; margin-top:2pt">Rs. <?= $drcr($L['closing']) ?></div>
      <div class="muted" style="font-size:6.8pt"><?= $L['closing'] > 0.005 ? 'receivable — payable by the party to us' : ($L['closing'] < -0.005 ? 'payable — we owe the party' : 'settled') ?></div>
    </div></td>
  </tr></table>
  <table class="sum" style="margin-top:8pt"><tr>
    <td><div class="lbl">Opening</div><div class="v"><?= $drcr($L['opening']) ?></div></td>
    <td><div class="lbl">Sales + goods given</div><div class="v"><?= money($T['sales'] + $T['goods_given']) ?></div></td>
    <td><div class="lbl">Purchases + goods got</div><div class="v"><?= money($T['purchases'] + $T['goods_got']) ?></div></td>
    <td><div class="lbl">Received</div><div class="v"><?= money($T['received']) ?></div></td>
    <td><div class="lbl">Paid</div><div class="v"><?= money($T['paid']) ?></div></td>
    <td><div class="lbl">Closing</div><div class="v"><?= $drcr($L['closing']) ?></div></td>
  </tr></table>
  <table class="led">
    <thead><tr><th style="width:56pt">Date</th><th>Particulars</th><th style="width:66pt">Ref.</th>
      <th class="r" style="width:58pt">Debit</th><th class="r" style="width:58pt">Credit</th><th class="r" style="width:72pt">Balance</th></tr></thead>
    <tbody>
      <tr class="ob"><td><?= $L['from'] ? $d($L['from']) : '' ?></td><td colspan="4">Opening Balance</td><td class="r"><?= $drcr($L['opening']) ?></td></tr>
      <?php foreach ($L['rows'] as $n => $r): ?>
      <tr class="<?= $n % 2 ? 'alt' : '' ?>"><td style="white-space:nowrap"><?= $d($r['date']) ?></td>
        <td><span class="side s-<?= $r['side'] ?>"><?= $r['side'] === 'customer' ? 'SALES' : 'PURCHASE' ?></span> <?= e($r['particulars']) ?></td><td><?= e($r['ref']) ?></td>
        <td class="r"><?= $r['debit'] ? money($r['debit']) : '' ?></td><td class="r"><?= $r['credit'] ? money($r['credit']) : '' ?></td><td class="r"><?= $drcr($r['balance']) ?></td></tr>
      <?php endforeach; ?>
      <?php if (!$L['rows']): ?><tr><td colspan="6" class="muted" style="text-align:center; padding:10pt">No transactions in this period</td></tr><?php endif; ?>
    </tbody>
    <tfoot><tr><td colspan="3">Total &nbsp;/&nbsp; Closing Balance</td><td class="r"><?= money($L['debit']) ?></td><td class="r"><?= money($L['credit']) ?></td><td class="r"><?= $drcr($L['closing']) ?></td></tr></tfoot>
  </table>
  <div style="margin-top:10pt; font-size:6.8pt; color:#6b7280">One account for <?= e($c['name']) ?> as our customer and our supplier.
    Dr = the party owes us · Cr = we owe the party. Debit = our bills, goods given to the party, money we paid · Credit = our purchases,
    goods we got from the party, money the party paid.<?= $T['setoff'] > 0.005 ? ' Set off ' . money($T['setoff']) . ' (both sides settled against each other, no cash) is shown on both sides and cancels out.' : '' ?>
    Computer generated statement.</div>
</body></html>
<?php
    $pdf = invoice_pdf_render(ob_get_clean());
    $canvas = $pdf->getCanvas();
    $font = $pdf->getFontMetrics()->getFont('DejaVu Sans');
    $canvas->page_text($canvas->get_width() - 98, $canvas->get_height() - 24, 'Page {PAGE_NUM} of {PAGE_COUNT}', $font, 6.5, [0.42, 0.45, 0.5]);
    return $pdf->output();
}

/** WhatsApp number of a party: the customer's WhatsApp / phone, else the supplier's phone ('' when none). */
function party_whatsapp_phone(array $L): string
{
    return (string) ($L['customer']['whatsapp'] ?: ($L['customer']['phone'] ?: ($L['supplier']['phone'] ?? '')));
}

/** Message sent with the account statement PDF on WhatsApp (editable before sending). */
function party_whatsapp_text(array $L): string
{
    require_once __DIR__ . '/wa_messages.php';   // what is in it: Settings → WhatsApp messages → Supplier account
    $T = party_ledger_totals($L);
    $d = fn($x) => date('d-M-Y', strtotime($x));
    $rs = fn($n) => 'Rs.' . money(abs($n));
    $period = $L['from'] ? $d($L['from']) . ' to ' . $d($L['to'] ?: today()) : 'up to ' . $d($L['to'] ?: today());
    $net = $L['closing'];
    $lines = [['greet', 'Dear ' . $L['customer']['name'] . ','], ['head', 'Account statement from ' . company_name() . ' (' . $period . "):\n"]];
    if (abs($L['opening']) > 0.005) $lines[] = ['open', 'Opening balance: ' . $rs($L['opening']) . ($L['opening'] > 0 ? ' (payable by you)' : ' (payable to you)')];
    if ($T['sales'] + $T['goods_given'] > 0.005) $lines[] = ['moves', 'Our sales & goods to you: ' . $rs($T['sales'] + $T['goods_given'])];
    if ($T['purchases'] + $T['goods_got'] > 0.005) $lines[] = ['moves', 'Our purchases & goods from you: ' . $rs($T['purchases'] + $T['goods_got'])];
    if ($T['received'] > 0.005) $lines[] = ['moves', 'Received from you: ' . $rs($T['received'])];
    if ($T['paid'] > 0.005) $lines[] = ['moves', 'Paid to you: ' . $rs($T['paid'])];
    if ($T['setoff'] > 0.005) $lines[] = ['moves', 'Set off (sales against purchases): ' . $rs($T['setoff'])];
    $lines[] = ['bal', abs($net) < 0.5 ? '*Account settled — no balance.*'
             : ($net > 0 ? '*Balance payable by you: ' . $rs($net) . '*' : '*Balance payable to you: ' . $rs($net) . '*')];
    if ($net > 0.5 && ($upi = trim((string) setting('upi_id', ''))) !== '') $lines[] = ['upi', 'UPI: ' . $upi];
    $lines[] = ['', "\n" . 'The full statement PDF is attached.'];
    $lines[] = ['sign', '— ' . company_name() . (($ph = trim((string) setting('company_phone', ''))) !== '' ? ', ' . $ph : '')];
    return wa_msg_text('account', $lines);
}
