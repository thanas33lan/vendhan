<?php
/**
 * Import data from the old APSTECH billing software (SQL Server backup) into Vendhan.
 *
 *   1) python3 tools/legacy_import/bak2json.py /path/VENDHAN_06-11-26.bak /tmp/legacy.json
 *   2) php tools/legacy_import/import.php /tmp/legacy.json --dry-run   # check the report, nothing saved
 *      (or --db=<copy of the database> to rehearse on a copy)
 *   3) php tools/legacy_import/import.php /tmp/legacy.json             # import for real
 *
 * What goes where
 *   tblstockitem (+groups/brands/units)  -> items  (+ one 'opening' stock movement per item holding stock)
 *   tblledger debtors / sales parties    -> customers
 *   tblledger creditors / purchase parties -> suppliers
 *   tblsales + tblsales1                 -> invoices + invoice_items   (old bill numbers kept, e.g. VEN2026-27/24)
 *   tblpurchase + tblpurchase1           -> purchases + purchase_items
 *   tblvoucher Receipt / Credit Note     -> customer_payments  (matched to bills by bill no, the rest oldest-bill-first)
 *   tblvoucher Payment / Debit Note      -> supplier_payments  (same matching against purchases)
 *   opening balances                     -> customers/suppliers.opening_balance, set so that every party's balance
 *                                           equals its balance in the old software's ledger
 *   every non-empty old table            -> raw copy in old_<table> (nothing is lost; credentials excluded)
 *   old id -> new id                     -> legacy_map
 *
 * Old invoices/purchases do NOT move stock again: current stock is taken from the old item master.
 * Runs once: refuses if legacy_map already has rows.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$args = array_slice($argv, 1);
$dry = in_array('--dry-run', $args, true);
$file = current(array_filter($args, fn($a) => $a[0] !== '-'));
if (!$file || !is_file($file)) { fwrite(STDERR, "usage: php import.php legacy.json [--dry-run]\n"); exit(2); }

foreach ($args as $a) if (str_starts_with($a, '--db=')) define('DB_NAME', substr($a, 5));   // rehearse on a copy
$_SERVER['DOCUMENT_ROOT'] = $_SERVER['DOCUMENT_ROOT'] ?? '/var/www';
require_once __DIR__ . '/../../config/config.php';
require_once APP_ROOT . '/includes/auth.php';
require_once APP_ROOT . '/includes/functions.php';

$J = json_decode(file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
$T = fn(string $t) => $J['tables'][$t]['rows'] ?? [];
$F = fn($v) => (float) ($v ?? 0);
$S = fn($v) => trim((string) ($v ?? ''));
$byId = function (array $rows, string $k) { $o = []; foreach ($rows as $r) $o[$r[$k]] = $r; return $o; };
$report = []; $warn = [];
$note = function (string $k, int $n = 1) use (&$report) { $report[$k] = ($report[$k] ?? 0) + $n; };

$pdo = db();
$pdo->exec("CREATE TABLE IF NOT EXISTS legacy_map (
  entity VARCHAR(20) NOT NULL, old_id BIGINT NOT NULL, new_id BIGINT NOT NULL,
  PRIMARY KEY (entity, old_id), INDEX (entity, new_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
if ((int) scalar("SELECT COUNT(*) FROM legacy_map") > 0) {
    fwrite(STDERR, "Old data was already imported (legacy_map has rows). Not importing twice.\n"); exit(1);
}

/* ------------------------------------------------------------ raw copies (DDL: outside the transaction) */
function legacy_sql_type(array $c): string
{
    return match ((int) $c['xtype']) {
        127 => 'BIGINT', 56 => 'INT', 52 => 'SMALLINT', 48 => 'TINYINT UNSIGNED', 104 => 'TINYINT(1)',
        59, 62 => 'DOUBLE', 61 => 'DATETIME', 40 => 'DATE',
        106, 108 => sprintf('DECIMAL(%d,%d)', min(65, max(1, (int) $c['prec'])), min(30, (int) $c['scale'])),
        167, 175 => ((int) $c['length'] > 0 && (int) $c['length'] <= 1000) ? 'VARCHAR(' . (int) $c['length'] . ')' : 'TEXT',
        231, 239 => ((int) $c['length'] > 0 && (int) $c['length'] <= 2000) ? 'VARCHAR(' . intdiv((int) $c['length'], 2) . ')' : 'TEXT',
        default => 'TEXT',
    };
}
if (!$dry) {
    foreach ($J['tables'] as $name => $t) {
        $tbl = 'old_' . strtolower(preg_replace('/\W/', '', $name));
        $defs = array_map(fn($c) => '`' . $c['name'] . '` ' . legacy_sql_type($c) . ' NULL', $t['columns']);
        $pdo->exec("DROP TABLE IF EXISTS `$tbl`");
        $pdo->exec("CREATE TABLE `$tbl` (" . implode(', ', $defs) . ") ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $names = array_column($t['columns'], 'name');
        foreach (array_chunk($t['rows'], 200) as $chunk) {
            $ph = '(' . implode(',', array_fill(0, count($names), '?')) . ')';
            $vals = [];
            foreach ($chunk as $r) foreach ($names as $n) $vals[] = $r[$n] ?? null;
            $pdo->prepare("INSERT INTO `$tbl` (`" . implode('`,`', $names) . "`) VALUES " . implode(',', array_fill(0, count($chunk), $ph)))->execute($vals);
        }
        $note("raw table $tbl", count($t['rows']));
    }
}

/* ------------------------------------------------------------ reference data */
$units  = $byId($T('tblunit'), 'unitid');
$brands = $byId($T('tblbrand'), 'brandid');
$sgroups = $byId($T('tblstockgroup'), 'stockgroupid');
$states = $byId($T('tblstate'), 'stateid');
$ledgers = $byId($T('tblledger'), 'ledgerid');
$groups = $byId($T('tblgroup'), 'groupid');
$itemsOld = $byId($T('tblstockitem'), 'stockitemid');
$sales = $T('tblsales'); usort($sales, fn($a, $b) => [$a['date'], $a['sid']] <=> [$b['date'], $b['sid']]);
$salesLines = []; foreach ($T('tblsales1') as $l) $salesLines[$l['sid']][] = $l;
$purch = $T('tblpurchase'); usort($purch, fn($a, $b) => [$a['date'], $a['pid']] <=> [$b['date'], $b['pid']]);
$purchLines = []; foreach ($T('tblpurchase1') as $l) $purchLines[$l['pid']][] = $l;
$vouchers = $T('tblvoucher'); usort($vouchers, fn($a, $b) => [$a['Date'], $a['TransactionID']] <=> [$b['Date'], $b['TransactionID']]);

$under = function (int $gid, int $root) use ($groups) {
    for ($i = 0; $i < 20 && $gid; $i++) { if ($gid === $root) return true; $gid = (int) ($groups[$gid]['under'] ?? 0); }
    return false;
};
$saleParties = array_flip(array_column($sales, 'partyLedgerID'));
$purchParties = array_flip(array_column($purch, 'partyLedgerID'));
$isCust = $isSupp = [];
foreach ($ledgers as $id => $l) {
    $g = (int) $l['groupid'];
    if ($under($g, 19) || isset($saleParties[$id])) $isCust[$id] = true;    // 19 = Sundry Debtors
    if ($under($g, 10) || isset($purchParties[$id])) $isSupp[$id] = true;   // 10 = Sundry Creditors
}

$map = function (string $entity, $old, $new) { insert('legacy_map', ['entity' => $entity, 'old_id' => $old, 'new_id' => $new]); };
$phone = function ($l) use ($S) {
    foreach ([$l['mobile'] ?? '', $l['phone'] ?? ''] as $p) {
        $d = preg_replace('/\D/', '', (string) $p);
        if (strlen($d) >= 10) return substr($d, -10);
    }
    return null;
};
$gstin = fn($g) => preg_match('/^\d{2}[A-Z0-9]{13}$/', strtoupper(trim((string) $g))) ? strtoupper(trim($g)) : null;
$addr = function ($l) use ($S) {
    $parts = array_filter([$S($l['address1']), $S($l['address2']), $S($l['address3'])], 'strlen');
    $a = implode(', ', array_map(fn($p) => rtrim($p, ', '), $parts));
    if ($S($l['pincode'])) $a .= ($a ? ' - ' : '') . $S($l['pincode']);
    return $a ?: null;
};
$mode = fn($ledgerId) => (int) $ledgerId === 1 ? 'Cash' : (($groups[(int) ($ledgers[$ledgerId]['groupid'] ?? 0)]['groupname'] ?? '') === 'Bank Accounts' ? 'Bank Transfer' : 'Other');
$dt = fn($v) => $v ? substr((string) $v, 0, 19) : date('Y-m-d H:i:s');
$d10 = fn($v) => substr((string) $v, 0, 10);

$pdo->beginTransaction();
try {
    /* -------------------------------------------------------- items */
    $itemId = []; $usedPn = [];
    $mkItem = function (array $si, bool $placeholder = false) use (&$itemId, &$usedPn, $units, $brands, $sgroups, $S, $F, $map, $note, &$warn) {
        $pn = $S($si['stockcode'] ?? '') ?: 'OLD-' . $si['stockitemid'];
        if (isset($usedPn[strtoupper($pn)])) $pn = 'OLD-' . $si['stockitemid'];
        $usedPn[strtoupper($pn)] = true;
        $sg = $sgroups[$si['stockgroupid'] ?? 0] ?? null;
        $gst = $F($si['st_tax'] ?? 18);
        if (!in_array($gst, [0.0, 3.0, 5.0, 12.0, 18.0, 28.0], true)) {
            $warn[] = "Item {$pn} '" . $S($si['stockitem']) . "': GST % was $gst in old software, set to 18";
            $gst = 18.0;
        }
        $hsn = preg_replace('/\D/', '', $S($si['cmcode'] ?? ''));
        $id = insert('items', [
            'part_number' => $pn,
            'name' => $S($si['stockitem']) ?: 'Item ' . $si['stockitemid'],
            'brand' => $sg ? ($S($brands[$sg['brandid']]['brand'] ?? '') ?: null) : null,
            'category' => $sg ? ($S($sg['stockgroup']) ?: null) : null,
            'hsn_code' => $hsn !== '' ? $hsn : null,
            'unit' => $S($units[$si['unitid'] ?? 0]['unit'] ?? '') ?: 'PCS',
            'gst_rate' => $gst,
            'purchase_price' => round($F($si['purchase_rate'] ?? 0), 2),
            'sale_price' => round($F($si['selling_price'] ?? 0), 2),
            'dealer_price' => round($F($si['dlrrate'] ?? 0), 2),
            'mrp' => round($F($si['mrp'] ?? 0), 2),
            'stock_qty' => 0,
            'reorder_level' => max(0, round($F($si['reorder_qty'] ?? 0), 2)),
            'active' => $placeholder ? 0 : ((int) ($si['st_status'] ?? 1) === 1 ? 1 : 0),
        ]);
        $map('item', $si['stockitemid'], $id);
        $itemId[$si['stockitemid']] = $id;
        $note($placeholder ? 'items (placeholder for deleted old item)' : 'items');
        return $id;
    };
    foreach ($itemsOld as $si) {
        $id = $mkItem($si);
        $qty = round($F($si['balancestock']), 2);
        if ($qty != 0) {
            q("UPDATE items SET stock_qty = ? WHERE id = ?", [$qty, $id]);
            insert('stock_movements', ['item_id' => $id, 'type' => 'opening', 'qty_change' => $qty, 'balance' => $qty,
                'ref_type' => 'legacy', 'note' => 'Stock brought over from old software']);
            $note('stock movements (opening stock)');
            if ($qty < 0) $note('items with negative stock in old software');
        }
    }
    $item = function ($oldId) use (&$itemId, $mkItem) {
        return $itemId[$oldId] ?? $mkItem(['stockitemid' => $oldId, 'stockitem' => "Deleted old item #$oldId", 'stockcode' => '']);
    };
    $itemRow = fn($newId) => one("SELECT part_number, name, hsn_code FROM items WHERE id = ?", [$newId]);

    /* -------------------------------------------------------- parties */
    $custId = $suppId = [];
    foreach ($ledgers as $lid => $l) {
        $name = $S($l['ledgername']);
        $state = $states[$l['stateid'] ?? 0]['statecode'] ?? null;
        if (!empty($isCust[$lid])) {
            $custId[$lid] = insert('customers', [
                'name' => $name, 'phone' => $phone($l), 'whatsapp' => $phone($l), 'gstin' => $gstin($l['gst']),
                'state_code' => $state ? substr($state, 0, 2) : null, 'address' => $addr($l), 'opening_balance' => 0,
                'created_at' => $dt($l['doj']),
            ]);
            $map('customer', $lid, $custId[$lid]); $note('customers');
        }
        if (!empty($isSupp[$lid])) {
            $existing = scalar("SELECT id FROM suppliers WHERE UPPER(TRIM(name)) = ? LIMIT 1", [strtoupper($name)]);
            if ($existing) {
                $suppId[$lid] = (int) $existing; $note('suppliers matched to an existing supplier');
                $warn[] = "Supplier '$name' already existed in Vendhan — reused it; its opening balance is reset to match the old software";
            } else {
                $suppId[$lid] = insert('suppliers', [
                    'name' => $name, 'phone' => $phone($l), 'gstin' => $gstin($l['gst']),
                    'state_code' => $state ? substr($state, 0, 2) : null, 'address' => $addr($l), 'opening_balance' => 0,
                    'created_at' => $dt($l['doj']),
                ]);
                $note('suppliers');
            }
            $map('supplier', $lid, $suppId[$lid]);
        }
    }

    /* -------------------------------------------------------- sales -> invoices */
    $invByNo = [];   // salesno -> invoice id
    $invParty = [];  // invoice id -> [old ledger id, customer id]
    $invOrder = [];  // customer id -> [invoice ids oldest first]
    foreach ($sales as $s) {
        $lines = $salesLines[$s['sid']] ?? [];
        if (!$lines) { $note('sales skipped (no item lines, e.g. opening-balance entries)'); continue; }
        $lid = $s['partyLedgerID'];
        $cid = $custId[$lid] ?? null;
        $isGst = !($S($s['refstr']) === 'ES' || (int) $s['sales_type'] === 2);
        $inter = $isGst && $lid && !in_array((int) ($ledgers[$lid]['stateid'] ?? 1), [0, 1], true);
        $rows = []; $gross = $lineDisc = $taxable = $cg = $sg = $ig = $linesTotal = 0;
        foreach ($lines as $l) {
            $iid = $item($l['stockitemid']); $ir = $itemRow($iid);
            $qty = $F($l['qty']); $rate = $F($l['rate']); $disc = $F($l['discount']);
            $ta = round($F($l['item_amt']) - $disc, 2);
            $tax = round($F($l['tax_amt']), 2);
            if ($isGst) {
                $c = $inter ? 0 : round($tax / 2, 2); $sgv = $inter ? 0 : round($tax - $c, 2); $i = $inter ? $tax : 0;
                $row = ['qty' => $qty, 'rate' => round($rate, 2), 'discount' => round($disc, 2), 'gst_rate' => $F($l['tax']),
                        'taxable_amount' => $ta, 'cgst' => $c, 'sgst' => $sgv, 'igst' => $i, 'amount' => round($ta + $tax, 2)];
            } else {   // estimate: no GST shown, amounts inclusive
                $amt = round($ta + $tax, 2);
                $row = ['qty' => $qty, 'rate' => $qty > 0 ? round($amt / $qty, 2) : $amt, 'discount' => 0, 'gst_rate' => 0,
                        'taxable_amount' => $amt, 'cgst' => 0, 'sgst' => 0, 'igst' => 0, 'amount' => $amt];
            }
            $rows[] = $row + ['item_id' => $iid, 'part_number' => $ir['part_number'], 'description' => $ir['name'], 'hsn_code' => $ir['hsn_code']];
            $gross += $qty * $row['rate']; $lineDisc += $row['discount']; $taxable += $row['taxable_amount'];
            $cg += $row['cgst']; $sg += $row['sgst']; $ig += $row['igst']; $linesTotal += $row['amount'];
        }
        $net = round($F($s['net_total']), 2);
        $ro = round($F($s['round_off']), 2);
        $extra = round($linesTotal + $ro - $net, 2);         // bill-level discount the old software did not itemise
        if ($extra < 1) { $ro = round($net - $linesTotal, 2); $extra = 0; }   // paisa rounding / other charges -> round off
        if ($extra > 0.009) $note('bills with an extra bill-level discount (bill total kept as in old software)');
        $taxable = round($taxable - $extra, 2);
        $notes = array_filter([$S($s['narration']), $S($s['refNo']) ? 'Ref: ' . $S($s['refNo']) : '', $S($s['vechicle_no']) ? 'Vehicle: ' . $S($s['vechicle_no']) : '']);
        $invId = insert('invoices', [
            'invoice_no' => $S($s['salesno']), 'invoice_type' => $isGst ? 'gst' : 'non_gst',
            'customer_id' => $cid, 'customer_name' => $S($s['party_name']) ?: ($S($ledgers[$lid]['ledgername'] ?? '') ?: 'Walk-in'),
            'customer_phone' => $lid && isset($ledgers[$lid]) ? $phone($ledgers[$lid]) : null,
            'invoice_date' => $d10($s['date']), 'is_interstate' => $inter ? 1 : 0,
            'subtotal' => round($gross, 2), 'discount' => round($lineDisc + $extra, 2), 'taxable_value' => $taxable,
            'cgst' => round(($cg + $sg) / 2, 2), 'sgst' => round($cg + $sg - round(($cg + $sg) / 2, 2), 2), 'igst' => round($ig, 2),
            'round_off' => $ro, 'total' => $net,
            'paid_amount' => 0, 'payment_mode' => 'Cash', 'status' => 'unpaid',
            'notes' => $notes ? mb_substr(implode(' · ', $notes), 0, 400) : null,
            'created_at' => $dt($s['bill_time']),
        ]);
        foreach ($rows as $r) insert('invoice_items', $r + ['invoice_id' => $invId]);
        $map('invoice', $s['sid'], $invId);
        $invByNo[strtoupper($S($s['salesno']))] = $invId;
        $invParty[$invId] = [$lid, $cid];
        if ($cid) $invOrder[$cid][] = $invId;
        $note($isGst ? 'invoices (GST)' : 'invoices (estimates, imported as non-GST bills)');
        $note('invoice lines', count($rows));
    }

    /* -------------------------------------------------------- purchases */
    $purByNo = []; $purOrder = []; $purParty = [];
    foreach ($purch as $p) {
        $lid = $p['partyLedgerID'];
        $sid = $suppId[$lid] ?? null;
        if (!$sid) { $warn[] = "Purchase {$p['purchaseno']}: supplier ledger $lid not found — skipped"; continue; }
        $sub = 0; $rows = [];
        foreach ($purchLines[$p['pid']] ?? [] as $l) {
            $iid = $item($l['stockitemid']); $ir = $itemRow($iid);
            $qty = $F($l['qty']); $rate = round($F($l['rate']), 2);
            $before = $F($l['before_gst']) ?: $F($l['item_amnt']) ?: $qty * $rate;
            $sub += $before;
            $rows[] = ['item_id' => $iid, 'part_number' => $ir['part_number'], 'description' => $ir['name'],
                       'qty' => $qty, 'rate' => $rate, 'gst_rate' => $F($l['tax']), 'amount' => round($qty * $rate, 2)];
        }
        $total = round($F($p['net_total']), 2); $gst = round($F($p['tax_total']), 2);
        $notes = array_filter(['Old entry ' . $S($p['purchaseno']), $S($p['narration']),
            $S($p['WAY_BILL_NO']) ? 'Way bill: ' . $S($p['WAY_BILL_NO']) : '', $S($p['VECHICLE_NO']) ? 'Vehicle: ' . $S($p['VECHICLE_NO']) : '']);
        $pid = insert('purchases', [
            'supplier_id' => $sid, 'bill_no' => $S($p['refNo']) ?: $S($p['purchaseno']), 'bill_date' => $d10($p['date']),
            'subtotal' => round($sub, 2), 'gst_amount' => $gst, 'other_charges' => round($total - round($sub, 2) - $gst, 2),
            'total' => $total, 'paid_amount' => 0, 'notes' => mb_substr(implode(' · ', $notes), 0, 400),
            'created_at' => $dt($p['bill_time']),
        ]);
        foreach ($rows as $r) insert('purchase_items', $r + ['purchase_id' => $pid]);
        $map('purchase', $p['pid'], $pid);
        $purByNo[strtoupper($S($p['purchaseno']))] = $pid;
        $purParty[$pid] = [$lid, $sid];
        $purOrder[$sid][] = $pid;
        $note('purchases'); $note('purchase lines', count($rows));
    }

    /* -------------------------------------------------------- vouchers -> payments, and old ledger balances */
    $custSide = ['Sales' => 1, 'Receipt' => 1, 'Credit Note' => 1, 'OpenDR' => 1];
    $legacyBal = [];   // "c:<lid>" / "s:<lid>" => balance in old ledger (debit positive)
    $custPay = [];     // customer id => [ [amount, date, mode, note, invoice_id|null, created] ]
    $suppPay = [];
    $role = function ($lid, $type) use (&$isCust, &$isSupp, $custSide) {
        if (!empty($isCust[$lid]) && !empty($isSupp[$lid])) return isset($custSide[$type]) ? 'c' : 's';
        return !empty($isCust[$lid]) ? 'c' : (!empty($isSupp[$lid]) ? 's' : null);
    };
    foreach ($vouchers as $v) {
        $amt = round(max($F($v['DrAmount']), $F($v['CrAmount'])), 2);
        $type = $S($v['Type']); $D = $v['DebitID']; $C = $v['CreditID'];
        foreach ([[$D, $amt], [$C, -$amt]] as [$lid, $a]) {
            if ($r = $role($lid, $type)) $legacyBal["$r:$lid"] = ($legacyBal["$r:$lid"] ?? 0) + $a;
        }
        $ref = $S($v['Voucher_Prefix']) . $S($v['VoucherNo']);
        $narr = $S($v['Narration']);
        $memo = fn($what) => mb_substr(trim("$what $ref" . ($narr ? " — $narr" : '')), 0, 255);
        $billNo = strtoupper($S($v['RefNo']));
        if (!$billNo && preg_match('/Bill No:\s*(\S+)/i', $narr, $m)) $billNo = strtoupper($m[1]);
        $created = $dt($v['voucher_time']);
        switch ($type) {
            case 'Sales':      // cash / bank sale: old software debited Cash instead of the customer = paid at billing
                $iid = $invByNo[$billNo] ?? null;
                if ($iid && ($cid = $invParty[$iid][1]) && (int) $D !== (int) $invParty[$iid][0]) {
                    $custPay[$cid][] = [$amt, $d10($v['Date']), $mode($D), $memo('Paid at billing'), $iid, $created];
                    $note('bills paid at billing (cash/bank sale)');
                }
                break;
            case 'Purchase':   // cash purchase: Cash credited instead of the supplier = paid at purchase
                $pid = $purByNo[$billNo] ?? null;
                if ($pid && (int) $C !== (int) $purParty[$pid][0]) {
                    $suppPay[$purParty[$pid][1]][] = [$amt, $d10($v['Date']), $mode($C), $memo('Paid at purchase'), $pid, $created];
                    $note('purchases paid at purchase (cash purchase)');
                }
                break;
            case 'Receipt':
                if ($role($C, $type) === 'c') $custPay[$custId[$C]][] = [$amt, $d10($v['Date']), $mode($D), $memo('Old receipt'), $invByNo[$billNo] ?? null, $created];
                elseif ($role($C, $type) === 's') $suppPay[$suppId[$C]][] = [-$amt, $d10($v['Date']), $mode($D), $memo('Received from supplier'), null, $created];
                break;
            case 'Credit Note':
                if ($role($C, $type) === 'c') $custPay[$custId[$C]][] = [$amt, $d10($v['Date']), 'Sales Return', $memo('Sales return'), $invByNo[$billNo] ?? null, $created];
                break;
            case 'Payment':
                if ($role($D, $type) === 's') $suppPay[$suppId[$D]][] = [$amt, $d10($v['Date']), $mode($C), $memo('Old payment'), $purByNo[$billNo] ?? null, $created];
                elseif ($role($D, $type) === 'c') $custPay[$custId[$D]][] = [-$amt, $d10($v['Date']), $mode($C), $memo('Paid to customer'), null, $created];
                break;
            case 'Debit Note':
                if ($role($D, $type) === 's') $suppPay[$suppId[$D]][] = [$amt, $d10($v['Date']), 'Purchase Return', $memo('Purchase return'), null, $created];
                break;
        }
    }

    // Allocate unmatched payments to the oldest unpaid bill (so each bill shows paid / due correctly), then save.
    $save = function (array $pays, array $docs, array $docTotals, string $table, string $partyCol, string $docCol, $partyId) use ($note) {
        $due = [];
        foreach ($docs as $d) $due[$d] = $docTotals[$d];
        foreach ($pays as $p) if ($p[4] && $p[0] > 0 && isset($due[$p[4]])) $due[$p[4]] = round($due[$p[4]] - $p[0], 2);
        foreach ($pays as $p) {
            [$amt, $date, $mode, $memo, $doc, $created] = $p;
            $parts = [];
            if ($doc || $amt <= 0) { $parts[] = [$amt, $doc]; }
            else {
                $left = $amt;
                foreach ($docs as $d) {
                    if ($left <= 0.004) break;
                    if ($due[$d] <= 0.004) continue;
                    $take = round(min($left, $due[$d]), 2);
                    $parts[] = [$take, $d]; $due[$d] = round($due[$d] - $take, 2); $left = round($left - $take, 2);
                }
                if ($left > 0.004) $parts[] = [$left, null];   // advance / excess
            }
            foreach ($parts as [$a, $d]) {
                insert($table, [$partyCol => $partyId, $docCol => $d, 'amount' => $a, 'mode' => $mode, 'paid_on' => $date,
                    'note' => $memo, 'created_at' => $created]);
                $note($table);
            }
        }
    };
    $invTotals = []; foreach (all("SELECT id, total FROM invoices") as $r) $invTotals[$r['id']] = (float) $r['total'];
    foreach ($custPay as $cid => $pays) $save($pays, $invOrder[$cid] ?? [], $invTotals, 'customer_payments', 'customer_id', 'invoice_id', $cid);
    $purTotals = []; foreach (all("SELECT id, total FROM purchases") as $r) $purTotals[$r['id']] = (float) $r['total'];
    foreach ($suppPay as $sid => $pays) $save($pays, $purOrder[$sid] ?? [], $purTotals, 'supplier_payments', 'supplier_id', 'purchase_id', $sid);

    foreach ($invTotals as $iid => $_) refresh_invoice_status($iid);
    q("UPDATE purchases p SET paid_amount = (SELECT COALESCE(SUM(amount),0) FROM supplier_payments sp WHERE sp.purchase_id = p.id)");

    /* -------------------------------------------------------- opening balances so balances equal the old ledger */
    $openingVoucher = [];
    foreach ($T('tblopening') as $o) $openingVoucher[$o['ledgerid']] = $F($o['opendr']) - $F($o['opencr']);
    $unexplained = [];
    foreach ($custId as $lid => $cid) {
        $target = round($legacyBal["c:$lid"] ?? 0, 2);
        $open = round($target - customer_balance($cid), 2);
        q("UPDATE customers SET opening_balance = ? WHERE id = ?", [$open, $cid]);
        if (abs($open - round($openingVoucher[$lid] ?? 0, 2)) > 0.5) $unexplained[] = sprintf('customer %-38s opening %10.2f (old opening entry %.2f)', $S($ledgers[$lid]['ledgername']), $open, $openingVoucher[$lid] ?? 0);
        if (abs(customer_balance($cid) - $target) > 0.01) throw new RuntimeException("balance check failed for customer ledger $lid");
    }
    foreach ($suppId as $lid => $sid) {
        $target = round(-($legacyBal["s:$lid"] ?? 0), 2);     // + = we owe them
        $open = round($target - (supplier_balance($sid) - (float) scalar("SELECT opening_balance FROM suppliers WHERE id = ?", [$sid])), 2);
        q("UPDATE suppliers SET opening_balance = ? WHERE id = ?", [$open, $sid]);
        if (abs($open + round($openingVoucher[$lid] ?? 0, 2)) > 0.5) $unexplained[] = sprintf('supplier %-38s opening %10.2f (old opening entry %.2f)', $S($ledgers[$lid]['ledgername']), $open, -($openingVoucher[$lid] ?? 0));
        if (abs(supplier_balance($sid) - $target) > 0.01) throw new RuntimeException("balance check failed for supplier ledger $lid");
    }

    $report['customers: total still to collect'] = money(array_sum(array_map('customer_balance', array_values($custId))));
    $report['suppliers: total still to pay'] = money(array_sum(array_map('supplier_balance', array_values(array_unique($suppId)))));

    // shop part numbers: VEN + brand + category letters + the old item code as permanent number (also rewrites bill lines)
    require_once APP_ROOT . '/tools/renumber_items.php';
    $rn = renumber_all_items();
    $report['items: part numbers set (VEN codes)'] = $rn['items'];

    if ($dry) { $pdo->rollBack(); } else { $pdo->commit(); }
} catch (Throwable $e) {
    $pdo->rollBack();
    fwrite(STDERR, 'IMPORT FAILED, nothing saved: ' . $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine() . "\n");
    exit(1);
}

echo ($dry ? "DRY RUN — nothing saved\n" : "Imported from " . basename($J['source']) . "\n");
foreach ($report as $k => $v) printf("  %-70s %s\n", $k, $v);
if ($warn) { echo "\nNotes:\n"; foreach ($warn as $w) echo "  - $w\n"; }
if ($unexplained) {
    echo "\nOpening balances that differ from the old software's opening entries (old ledger had other adjustments):\n";
    foreach ($unexplained as $u) echo "  - $u\n";
}
