<?php
/**
 * Give every stock item its auto part number  VEN + 3 brand letters + 3 category letters + permanent number.
 *
 *   php tools/renumber_items.php            (live DB)
 *   php tools/renumber_items.php --db=NAME  (rehearse on a copy)
 *
 * - Adds items.item_no (permanent number) and items.mfr_part_no (supplier / manufacturer part no.) if missing.
 * - An item whose old part number is a plain number (the old software's item code) keeps that as its permanent number;
 *   other old part numbers (e.g. D2477) are kept in mfr_part_no and the item gets the next free number.
 * - Rewrites the part number on all past bill, quotation and purchase lines, and marks saved bill PDFs for rebuild.
 * Safe to run again: items that already have a number keep it.
 */

if (PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    foreach ($argv as $a) if (str_starts_with($a, '--db=')) define('DB_NAME', substr($a, 5));
    require_once __DIR__ . '/../includes/db.php';
    require_once __DIR__ . '/../includes/functions.php';
    $r = renumber_all_items();
    echo "Items renumbered: {$r['items']} (kept old number: {$r['kept']}, new number: {$r['new']}, old code moved to Mfr Part No: {$r['mfr']})\n";
    echo "Bill/quotation/purchase lines now carrying new part numbers: {$r['lines']}\n";
    exit(0);
}

function ensure_item_code_columns(): void
{
    $cols = array_column(all("SHOW COLUMNS FROM items"), 'Field');
    if (!in_array('item_no', $cols, true)) {
        db()->exec("ALTER TABLE items ADD COLUMN item_no INT NULL AFTER id, ADD UNIQUE KEY uq_item_no (item_no)");
    }
    if (!in_array('mfr_part_no', $cols, true)) {
        db()->exec("ALTER TABLE items ADD COLUMN mfr_part_no VARCHAR(80) NULL AFTER part_number, ADD INDEX idx_mfr_part_no (mfr_part_no)");
    }
}

function renumber_all_items(): array
{
    $pdo = db();
    $own = !$pdo->inTransaction();          // when called inside the old-data import, use its transaction
    if ($own) ensure_item_code_columns();   // DDL commits implicitly, so only outside a transaction (schema.sql has the columns)
    if ($own) $pdo->beginTransaction();
    try {
        $r = ['items' => 0, 'kept' => 0, 'new' => 0, 'mfr' => 0, 'lines' => 0];
        $todo = all("SELECT id, part_number, mfr_part_no FROM items WHERE item_no IS NULL ORDER BY id");
        // numeric old codes first, so they get their own number before others take the next free ones
        usort($todo, fn($a, $b) => [!ctype_digit($a['part_number']), $a['id']] <=> [!ctype_digit($b['part_number']), $b['id']]);
        foreach ($todo as $it) {
            $old = (string) $it['part_number'];
            $want = ctype_digit($old) && (int) $old > 0 ? (int) $old : null;
            if ($want === null && $old !== '' && !str_starts_with($old, 'OLD-') && !str_starts_with($old, 'TMP-')
                && !str_starts_with($old, ITEM_CODE_PREFIX) && ($it['mfr_part_no'] ?? '') === '') {
                q("UPDATE items SET mfr_part_no = ? WHERE id = ?", [$old, $it['id']]);
                $r['mfr']++;
            }
            sync_item_code((int) $it['id'], $want);
            $got = (int) scalar("SELECT item_no FROM items WHERE id = ?", [$it['id']]);
            $want !== null && $got === $want ? $r['kept']++ : $r['new']++;
            $r['items']++;
        }
        // items numbered earlier: make sure codes match current brand/category
        foreach (all("SELECT id FROM items WHERE item_no IS NOT NULL") as $it) sync_item_code((int) $it['id']);

        foreach (['invoice_items', 'quotation_items', 'purchase_items'] as $t) {
            $r['lines'] += (int) scalar("SELECT COUNT(*) FROM $t l JOIN items i ON i.id = l.item_id WHERE l.part_number = i.part_number");
        }
        save_setting('pdf_settings_ts', (string) time());   // saved bill PDFs are rebuilt (with new part numbers) when next opened
        if ($own) $pdo->commit();
        return $r;
    } catch (Throwable $e) {
        if ($own) $pdo->rollBack();
        throw $e;
    }
}
