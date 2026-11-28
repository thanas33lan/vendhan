<?php
/**
 * Group quotations: one wholesale price list sent to one or more customers at once, each with their own quantities —
 * like the "Sep 26 Order – TS and Anbu" sheet. Tables group_quotes / _parties / _lines / _qty (V027).
 *
 *   rows     products: name, nett quantity (pack size), the unit counted (Box …) and packs in one unit, price per pack
 *   columns  customers: how many units each takes; per customer the units and the amount are totalled
 *   amount   = units × packs per unit × price per pack       (price before GST, or with GST — chosen when printing)
 * Printed in our own format: company name, the order month, the table — no address, no GST details.
 */
require_once __DIR__ . '/functions.php';

/** Background colours of the customer columns (light, print-friendly), in order. */
const GQ_COLOURS = ['#c9daf8', '#ead1dc', '#fce5cd', '#d0e0e3', '#d9d2e9', '#fff2cc', '#d9ead3', '#f4cccc'];
/** The same customers' colours for dark mode on screen: deep tones of the same hues (the PDF always uses the light ones). */
const GQ_COLOURS_DARK = ['#1f3a68', '#5a2445', '#5c3a12', '#164a52', '#3b2d6b', '#5a4a0e', '#1f4d23', '#5e1f24'];
const GQ_UNITS = ['Box', 'Case', 'Carton', 'Bag', 'Pack', 'Dozen', 'Nos', 'Litre', 'Kg'];

function gq_ready(): bool
{
    static $ok = null;
    if ($ok === null) {
        try { q("SELECT line_id FROM group_quote_qty LIMIT 0"); $ok = true; } catch (PDOException $e) { $ok = false; }
    }
    return $ok;
}

/** Number from the order month: financial year + month + count in that month — GQ/26-27/NOV001, GQ/26-27/NOV002, GQ/26-27/DEC001 … */
function gq_next_no(string $month): string
{
    $pre = 'GQ/' . fin_year($month) . '/' . strtoupper(date('M', strtotime($month)));
    $seq = 0;
    foreach (all("SELECT quote_no FROM group_quotes WHERE quote_no LIKE ?", [$pre . '%']) as $r) {
        if (preg_match('#^' . preg_quote($pre, '#') . '(\d+)$#', $r['quote_no'], $m)) $seq = max($seq, (int) $m[1]);
    }
    return $pre . str_pad((string) ($seq + 1), 3, '0', STR_PAD_LEFT);
}

/** "Box" / "Boxes" for a quantity. */
function gq_unit_label(string $unit, float $qty): string
{
    if (abs($qty - 1) < 0.0005 || $qty == 0) return $unit;
    return match (strtolower($unit)) { 'box' => 'Boxes', 'nos', 'kg', 'litre' => $unit, default => $unit . 's' };
}

/**
 * A group quotation with everything worked out:
 *   gq, parties[{id,name,customer_id,colour}], lines[{…, qty: [party id => units], units, amount_ex, amount_in, by_party}],
 *   totals: units[party id], amount_ex[party id], amount_in[party id], all_units, all_ex, all_in
 */
function gq_load(int $id): ?array
{
    $gq = one("SELECT g.*, u.name AS made_by FROM group_quotes g LEFT JOIN users u ON u.id = g.created_by WHERE g.id = ?", [$id]);
    if (!$gq) return null;
    $parties = all("SELECT * FROM group_quote_parties WHERE gq_id = ? ORDER BY sort, id", [$id]);
    foreach ($parties as $i => &$p) { $p['colour'] = GQ_COLOURS[$i % count(GQ_COLOURS)]; $p['colour_dark'] = GQ_COLOURS_DARK[$i % count(GQ_COLOURS_DARK)]; }
    unset($p);
    $lines = all("SELECT * FROM group_quote_lines WHERE gq_id = ? ORDER BY sort, id", [$id]);
    $qty = [];
    if ($lines) foreach (all("SELECT * FROM group_quote_qty WHERE line_id IN (" . implode(',', array_map(fn($l) => (int) $l['id'], $lines)) . ")") as $r) {
        $qty[(int) $r['line_id']][(int) $r['party_id']] = (float) $r['qty'];
    }
    $T = ['units' => [], 'amount_ex' => [], 'amount_in' => [], 'all_units' => 0.0, 'all_ex' => 0.0, 'all_in' => 0.0];
    foreach ($parties as $p) { $T['units'][$p['id']] = 0.0; $T['amount_ex'][$p['id']] = 0.0; $T['amount_in'][$p['id']] = 0.0; }
    foreach ($lines as &$l) {
        $l['qty'] = []; $l['units'] = 0.0; $l['by_party'] = [];
        $ex = (float) $l['rate']; $in = $ex * (1 + (float) $l['gst_rate'] / 100);
        $l['rate_in'] = $in;
        foreach ($parties as $p) {
            $u = $qty[(int) $l['id']][(int) $p['id']] ?? 0.0;
            $l['qty'][$p['id']] = $u;
            $packs = $u * (float) $l['per_unit'];
            $l['by_party'][$p['id']] = ['ex' => $packs * $ex, 'in' => $packs * $in];
            $l['units'] += $u;
            $T['units'][$p['id']] += $u; $T['amount_ex'][$p['id']] += $packs * $ex; $T['amount_in'][$p['id']] += $packs * $in;
        }
        $T['all_units'] += $l['units'];
    }
    unset($l);
    $T['all_ex'] = array_sum($T['amount_ex']); $T['all_in'] = array_sum($T['amount_in']);
    return ['gq' => $gq, 'parties' => $parties, 'lines' => $lines, 'totals' => $T];
}

/**
 * Save a group quotation from the form. $d: title, order_month (Y-m), notes,
 *   parties: [[name, customer_id], …]   lines: [[item_id, product, pack_size, unit, per_unit, rate (before GST), gst_rate, qty: [party index => units]], …]
 * Returns the id. Lines without a product name and party columns without a name are dropped.
 */
function gq_save(?int $id, array $d, int $userId): int
{
    $parties = [];
    foreach ($d['parties'] ?? [] as $i => $p) {
        $name = mb_substr(trim((string) ($p['name'] ?? '')), 0, 60);
        if ($name !== '') $parties[$i] = ['name' => $name, 'customer_id' => (int) ($p['customer_id'] ?? 0) ?: null];
    }
    if (!$parties) throw new RuntimeException('Add at least one customer column.');
    $lines = [];
    foreach ($d['lines'] ?? [] as $l) {
        $prod = mb_substr(trim((string) ($l['product'] ?? '')), 0, 150);
        if ($prod === '') continue;
        $lines[] = ['item_id' => (int) ($l['item_id'] ?? 0) ?: null, 'product' => $prod, 'pack_size' => mb_substr(trim((string) ($l['pack_size'] ?? '')), 0, 30) ?: null,
                    'unit' => mb_substr(trim((string) ($l['unit'] ?? '')), 0, 20) ?: 'Box', 'per_unit' => max(0.001, round((float) ($l['per_unit'] ?? 1), 3)),
                    'rate' => max(0, round((float) ($l['rate'] ?? 0), 4)), 'gst_rate' => max(0, min(28, (float) ($l['gst_rate'] ?? 18))),
                    'qty' => array_map(fn($x) => max(0, round((float) $x, 3)), (array) ($l['qty'] ?? []))];
    }
    if (!$lines) throw new RuntimeException('Add at least one product.');
    $month = preg_match('/^\d{4}-\d{2}$/', (string) ($d['order_month'] ?? '')) ? $d['order_month'] . '-01' : date('Y-m-01');
    $title = mb_substr(trim((string) ($d['title'] ?? '')), 0, 120) ?: date('M y', strtotime($month)) . ' Order';
    $head = ['title' => $title, 'order_month' => $month, 'notes' => mb_substr(trim((string) ($d['notes'] ?? '')), 0, 400) ?: null];

    $pdo = db();
    $own = !$pdo->inTransaction();
    if ($own) $pdo->beginTransaction();
    try {
        if ($id) {
            update('group_quotes', $head + ['updated_at' => date('Y-m-d H:i:s')], 'id = :id', ['id' => $id]);
            q("DELETE q FROM group_quote_qty q JOIN group_quote_lines l ON l.id = q.line_id WHERE l.gq_id = ?", [$id]);
            q("DELETE FROM group_quote_lines WHERE gq_id = ?", [$id]);
            q("DELETE FROM group_quote_parties WHERE gq_id = ?", [$id]);
        } else {
            $id = insert('group_quotes', $head + ['quote_no' => gq_next_no($month), 'created_by' => $userId]);
        }
        $pid = []; $s = 0;
        foreach ($parties as $i => $p) $pid[$i] = insert('group_quote_parties', ['gq_id' => $id, 'customer_id' => $p['customer_id'], 'name' => $p['name'], 'sort' => $s++]);
        foreach ($lines as $n => $l) {
            $lid = insert('group_quote_lines', ['gq_id' => $id, 'sort' => $n] + array_diff_key($l, ['qty' => 1]));
            foreach ($l['qty'] as $i => $u) if ($u > 0 && isset($pid[$i])) insert('group_quote_qty', ['line_id' => $lid, 'party_id' => $pid[$i], 'qty' => $u]);
        }
        if ($own) $pdo->commit();
    } catch (Throwable $e) {
        if ($own && $pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    return $id;
}

function gq_delete(int $id): void
{
    q("DELETE q FROM group_quote_qty q JOIN group_quote_lines l ON l.id = q.line_id WHERE l.gq_id = ?", [$id]);
    q("DELETE FROM group_quote_lines WHERE gq_id = ?", [$id]);
    q("DELETE FROM group_quote_parties WHERE gq_id = ?", [$id]);
    q("DELETE FROM group_quotes WHERE id = ?", [$id]);
}

function gq_pdf_name(array $G, bool $withGst): string
{
    require_once APP_ROOT . '/includes/invoice_pdf.php';
    return pdf_slug($G['gq']['title'] . '_' . implode('_', array_column($G['parties'], 'name'))) . ($withGst ? '_with_gst' : '_without_gst') . '.pdf';
}

/** Rupees without paise, Indian grouping: 1,23,456 */
function gq_rs($n): string
{
    $n = (int) round((float) $n);
    $neg = $n < 0; $s = (string) abs($n);
    if (strlen($s) > 3) { $last = substr($s, -3); $rest = substr($s, 0, -3); $s = preg_replace('/\B(?=(\d{2})+(?!\d))/', ',', $rest) . ',' . $last; }
    return ($neg ? '-' : '') . $s;
}

function gq_num($n): string
{
    return rtrim(rtrim(number_format((float) $n, 3, '.', ''), '0'), '.');
}

/** The group quotation as a PDF in our format: company name, order month, the order table. $withGst: prices incl. GST. */
function gq_pdf_bytes(array $G, bool $withGst): string
{
    require_once APP_ROOT . '/includes/invoice_pdf.php';
    $g = $G['gq']; $P = $G['parties']; $T = $G['totals'];
    $logo = pdf_image_uri(APP_ROOT . '/' . ltrim((string) setting('company_logo', ''), '/'), 300);
    $amt = $withGst ? 'in' : 'ex';
    $wide = count($P) > 3;   // many customers: landscape page
    $rate = fn($l) => $withGst ? $l['rate_in'] : (float) $l['rate'];
    $rateTxt = fn($x) => number_format($x, abs($x - round($x)) < 0.005 ? 0 : 2, '.', ',');
    $fs = count($P) > 5 ? 6.8 : (count($P) > 3 ? 7.4 : 8.2);
    ob_start(); ?>
<!doctype html>
<html><head><meta charset="utf-8">
<style>
  @page { size: A4 <?= $wide ? 'landscape' : 'portrait' ?>; margin: 26pt 24pt 34pt 24pt; }
  body { font-family: "DejaVu Sans", sans-serif; font-size: <?= $fs ?>pt; color: #111827; margin: 0; }
  table { border-collapse: collapse; }
  .head td { vertical-align: middle; }
  .co { font-size: 17pt; font-weight: bold; color: #274e13; letter-spacing: .3pt; }
  .ttl { font-size: 11pt; font-weight: bold; color: #1f2937; }
  .sub { font-size: 7.6pt; color: #6b7280; }
  .gq { width: 100%; margin-top: 10pt; }
  .gq th, .gq td { border: 0.6pt solid #6b7280; padding: 4pt 4pt; text-align: center; }
  .gq thead th { background: #93c47d; font-weight: bold; }
  .gq tr.tot td { background: #93c47d; font-weight: bold; }
  .gq td.prod { text-align: left; } .gq td.rate { background: #6aa84f; } .gq td.qty { background: #93c47d; }
  .gq td.num, .gq th.num { text-align: right; }
  .foot { margin-top: 10pt; font-size: 7.2pt; color: #374151; }
</style></head>
<body>
  <table class="head" style="width:100%"><tr>
    <?php if ($logo): ?><td style="width:52pt"><img src="<?= $logo ?>" style="width:46pt"></td><?php endif; ?>
    <td><div class="co"><?= e(strtoupper(company_name())) ?></div>
      <div class="ttl"><?= e($g['title']) ?> · <?= e(date('F Y', strtotime($g['order_month']))) ?></div></td>
    <td style="text-align:right"><div class="sub"><?= e($g['quote_no']) ?> · <?= date('d-M-Y', strtotime($g['updated_at'] ?: $g['created_at'])) ?></div>
      <div class="sub" style="margin-top:2pt"><b><?= $withGst ? 'Prices include GST' : 'Prices before GST' ?></b></div></td>
  </tr></table>

  <table class="gq">
    <thead>
      <tr><th style="width:24pt">S. No.</th><th>Product</th><th>Nett<br>quantity</th><th>Amount<br>per pack</th>
        <?php foreach ($P as $p): ?><th style="background:<?= $p['colour'] ?>"><?= e($p['name']) ?></th><?php endforeach; ?>
        <th>Qty</th><th>Packs</th>
        <?php foreach ($P as $p): ?><th class="num" style="background:<?= $p['colour'] ?>"><?= e($p['name']) ?></th><?php endforeach; ?></tr>
      <tr class="tot"><td></td><td></td><td></td><td></td>
        <?php foreach ($P as $p): ?><td><?= gq_num($T['units'][$p['id']]) ?></td><?php endforeach; ?>
        <td><?= gq_num($T['all_units']) ?></td><td></td>
        <?php foreach ($P as $p): ?><td class="num"><?= gq_rs($T['amount_' . $amt][$p['id']]) ?></td><?php endforeach; ?></tr>
    </thead>
    <tbody>
    <?php foreach ($G['lines'] as $n => $l): ?>
      <tr><td><?= $n + 1 ?></td><td class="prod"><?= e($l['product']) ?></td><td><?= e($l['pack_size']) ?></td>
        <td class="rate num"><?= $rateTxt($rate($l)) ?></td>
        <?php foreach ($P as $p): $u = $l['qty'][$p['id']]; ?><td style="background:<?= $p['colour'] ?>"><?= $u > 0 ? gq_num($u) : '' ?></td><?php endforeach; ?>
        <td class="qty"><?= $l['units'] > 0 ? gq_num($l['units']) : '' ?></td>
        <td><?= e(gq_unit_label($l['unit'], $l['units'])) ?></td>
        <?php foreach ($P as $p): $a = $l['by_party'][$p['id']][$amt]; ?><td class="num" style="background:<?= $p['colour'] ?>"><?= $a > 0.005 ? gq_rs($a) : '' ?></td><?php endforeach; ?></tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <div class="foot">
    <?php if (count($P) > 1): ?>Total for all: <b><?= gq_num($T['all_units']) ?></b> units · <b>Rs. <?= gq_rs($T['all_' . $amt]) ?></b><?= $withGst ? ' (incl. GST)' : ' (before GST)' ?>.<?php endif; ?>
    <?php if ($g['notes']): ?><div style="margin-top:3pt"><?= nl2br(e($g['notes'])) ?></div><?php endif; ?>
  </div>
</body></html>
<?php
    $opt = new \Dompdf\Options();
    $opt->set('isRemoteEnabled', false);
    $opt->set('defaultFont', 'DejaVu Sans');
    $opt->setChroot(APP_ROOT);
    $pdf = new \Dompdf\Dompdf($opt);
    $pdf->loadHtml(ob_get_clean(), 'UTF-8');
    $pdf->setPaper('A4', $wide ? 'landscape' : 'portrait');   // many customers: landscape
    $pdf->render();
    $canvas = $pdf->getCanvas();
    $font = $pdf->getFontMetrics()->getFont('DejaVu Sans');
    $canvas->page_text($canvas->get_width() - 90, $canvas->get_height() - 22, 'Page {PAGE_NUM} of {PAGE_COUNT}', $font, 6.5, [0.42, 0.45, 0.5]);
    return $pdf->output();
}
