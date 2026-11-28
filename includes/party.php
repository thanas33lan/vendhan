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
        $cid = insert('customers', ['name' => $s['name'], 'legal_name' => $gst !== '' ? $s['name'] : null, 'customer_type' => $gst !== '' ? 'dealer' : 'retail',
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
    $rank = ['bill' => 0, 'paid_at_bill' => 1, 'payment' => 2, 'goods' => 3];
    foreach ($C['rows'] as $r) $rows[] = ['side' => 'customer', 'k' => $rank[$r['type']] ?? 5] + $r;
    foreach ($S['rows'] as $r) {
        // supplier statement: credit = we owe more (purchase), debit = we owe less → same columns here
        if ($r['type'] === 'goods') $r['particulars'] = preg_replace('/^Goods taken by supplier/', 'Goods given to them', $r['particulars']);
        if ($r['type'] === 'payment' && ($r['mode'] ?? '') !== 'Set off') $r['particulars'] = preg_replace(['/^Received from supplier/', '/^Payment made/'], ['Received from them', 'Paid to them'], $r['particulars']);
        $rows[] = ['side' => 'supplier', 'k' => 10 + ($r['k'] ?? 0), 'invoice_id' => null] + $r;
    }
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
