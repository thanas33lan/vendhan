<?php
/**
 * Sales documents kept in the quotations table (quotations.doc_kind, migration V036):
 *   quote      Quotation         QT/…  price offer; no stock movement
 *   proforma   Proforma invoice  PI/…  advance bill before the real GST invoice; no stock movement
 *   challan    Delivery challan  DC/…  goods sent without a bill: stock goes OUT when it is saved, comes back when it
 *                                      is cancelled; converting it to a bill does not move the stock again
 * All three share the form (quotations/edit.php), list (index.php), print and "Convert to Bill" (view.php).
 * Before V036 only quotations exist, and everything here behaves as before.
 */
require_once __DIR__ . '/functions.php';

/** kind => [title on screen, printed heading, number prefix setting / default, icon, NAV key] */
const SALES_DOC_KINDS = [
    'quote'    => ['Quotation',        'QUOTATION',        ['quote_prefix', 'QT'],    'bi-file-earmark-text', 'quotations'],
    'proforma' => ['Proforma Invoice', 'PROFORMA INVOICE', ['proforma_prefix', 'PI'], 'bi-file-earmark-ruled', 'proformas'],
    'challan'  => ['Delivery Challan', 'DELIVERY CHALLAN', ['challan_prefix', 'DC'],  'bi-truck-flatbed',     'challans'],
];

/** Has the database got quotations.doc_kind (migration V036)? */
function sales_docs_ready(): bool
{
    static $ok = null;
    if ($ok === null) { try { $ok = (bool) all("SHOW COLUMNS FROM quotations LIKE 'doc_kind'"); } catch (Throwable $e) { $ok = false; } }
    return $ok;
}

/** A valid kind from user input ('quote' when unknown or before V036). */
function sales_doc_kind($k): string
{
    return sales_docs_ready() && isset(SALES_DOC_KINDS[$k]) ? (string) $k : 'quote';
}

function sales_doc_label(string $kind): string { return SALES_DOC_KINDS[$kind][0] ?? 'Quotation'; }
function sales_doc_heading(string $kind): string { return SALES_DOC_KINDS[$kind][1] ?? 'QUOTATION'; }

function next_sales_doc_no(string $kind): string
{
    [$set, $def] = SALES_DOC_KINDS[$kind][2] ?? SALES_DOC_KINDS['quote'][2];
    return next_doc_no('quotations', 'quote_no', (string) setting($set, $def));
}

/** Status words per kind (the stored enum stays pending / accepted / rejected / converted). */
function sales_doc_status(string $kind, string $status): string
{
    if ($kind === 'challan') return ['pending' => 'delivered', 'accepted' => 'delivered', 'rejected' => 'cancelled', 'converted' => 'billed'][$status] ?? $status;
    if ($kind === 'proforma') return ['pending' => 'open', 'accepted' => 'accepted', 'rejected' => 'cancelled', 'converted' => 'billed'][$status] ?? $status;
    return $status;
}

/** Delivery challan: its goods go out of stock (+1) or come back (-1). */
function challan_stock(int $docId, int $dir, string $why): void
{
    $doc = one("SELECT quote_no FROM quotations WHERE id = ?", [$docId]);
    foreach (all("SELECT item_id, qty FROM quotation_items WHERE quotation_id = ? AND item_id IS NOT NULL", [$docId]) as $l) {
        move_stock((int) $l['item_id'], -$dir * (float) $l['qty'], $dir > 0 ? 'sale' : 'adjustment', 'challan', $docId, $why . ' ' . ($doc['quote_no'] ?? ''));
    }
}
