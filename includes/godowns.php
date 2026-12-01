<?php
/**
 * Godowns (migration V039): stock kept in more than one place.
 *
 *   main godown   holds whatever is not in another godown: main qty = items.stock_qty − SUM(godown_stock of the
 *                 others). Nothing is stored for it, so every stock movement written before godowns existed — and
 *                 every one written without a godown — is simply in the main godown.
 *   other godowns godown_stock (item_id, godown_id, qty), kept in step by move_stock() (includes/functions.php).
 *   working godown each signed-in user works in one godown (top-bar switch, $_SESSION['godown']); their bills,
 *                 purchases, returns … move that godown's stock. Code can force one with stock_godown_use($id, fn).
 *   transfers     stock_transfers / _items: out of one godown, into another, total unchanged (movement type 'transfer').
 */
require_once __DIR__ . '/functions.php';

function godowns_ready(): bool
{
    static $ok = null;
    if ($ok === null) { try { $ok = (bool) all("SHOW TABLES LIKE 'godowns'"); } catch (Throwable $e) { $ok = false; } }
    return $ok;
}

/** Active godowns, main first: [id => row]. */
function godown_list(bool $withInactive = false): array
{
    if (!godowns_ready()) return [];
    static $cache = [];
    $k = (int) $withInactive;
    return $cache[$k] ??= array_column(all("SELECT * FROM godowns" . ($withInactive ? '' : ' WHERE active = 1') . " ORDER BY is_main DESC, name"), null, 'id');
}

function godown_main_id(): int
{
    foreach (godown_list(true) as $g) if ($g['is_main']) return (int) $g['id'];
    return 0;
}

/** More than one active godown? (otherwise every godown screen and switch stays hidden) */
function godowns_on(): bool { return count(godown_list()) > 1; }

/** The godown stock moves in right now: forced by stock_godown_use(), else the user's working godown, else main. */
function stock_godown_current(): int
{
    if (!godowns_ready()) return 0;
    if (!empty($GLOBALS['STOCK_GODOWN'])) return (int) $GLOBALS['STOCK_GODOWN'];
    $g = (int) ($_SESSION['godown'] ?? 0);
    return $g && isset(godown_list()[$g]) ? $g : godown_main_id();
}

/** Run $fn with stock moving in godown $id. */
function stock_godown_use(int $id, callable $fn)
{
    $old = $GLOBALS['STOCK_GODOWN'] ?? null;
    $GLOBALS['STOCK_GODOWN'] = $id;
    try { return $fn(); } finally { $GLOBALS['STOCK_GODOWN'] = $old; }
}

/** Called by move_stock(): keep godown_stock in step. Returns the godown id for the movement row (or null). */
function godown_stock_move(int $itemId, float $qtyChange): ?int
{
    if (!godowns_ready()) return null;
    $g = stock_godown_current();
    if ($g && $g !== godown_main_id()) {
        q("INSERT INTO godown_stock (item_id, godown_id, qty) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE qty = qty + VALUES(qty)", [$itemId, $g, $qtyChange]);
    }
    return $g ?: null;
}

/** Stock of products per godown: [item_id => [godown_id => qty]] (main = total − others). $itemIds empty = all. */
function godown_stock_map(array $itemIds = []): array
{
    if (!godowns_ready()) return [];
    $main = godown_main_id();
    $w = $itemIds ? ' WHERE i.id IN (' . implode(',', array_map('intval', $itemIds)) . ')' : '';
    $o = [];
    foreach (all("SELECT i.id, i.stock_qty FROM items i$w") as $i) $o[(int) $i['id']] = [$main => (float) $i['stock_qty']];
    foreach (all("SELECT gs.item_id, gs.godown_id, gs.qty FROM godown_stock gs" . ($itemIds ? ' WHERE gs.item_id IN (' . implode(',', array_map('intval', $itemIds)) . ')' : '')) as $r) {
        $iid = (int) $r['item_id'];
        if (!isset($o[$iid])) continue;
        $o[$iid][(int) $r['godown_id']] = (float) $r['qty'];
        $o[$iid][$main] = round($o[$iid][$main] - (float) $r['qty'], 3);
    }
    return $o;
}

/** Qty of one product in one godown. */
function godown_qty(int $itemId, int $godownId): float
{
    if ($godownId === godown_main_id()) {
        return round((float) scalar("SELECT stock_qty FROM items WHERE id = ?", [$itemId]) - (float) scalar("SELECT COALESCE(SUM(qty), 0) FROM godown_stock WHERE item_id = ?", [$itemId]), 3);
    }
    return (float) scalar("SELECT COALESCE(qty, 0) FROM godown_stock WHERE item_id = ? AND godown_id = ?", [$itemId, $godownId]);
}

function next_transfer_no(): string { return next_doc_no('stock_transfers', 'transfer_no', 'ST'); }

/** Move goods between godowns. $lines: [[item_id, qty], …]. Returns the transfer id. Refuses more than the godown has. */
function create_stock_transfer(int $from, int $to, string $date, array $lines, ?string $note, int $userId): int
{
    $G = godown_list();
    if (!isset($G[$from], $G[$to])) throw new RuntimeException('Choose both godowns.');
    if ($from === $to) throw new RuntimeException('Choose two different godowns.');
    $rows = [];
    foreach ($lines as $l) {
        $q = round((float) ($l['qty'] ?? 0), 3);
        $it = one("SELECT id, name FROM items WHERE id = ?", [(int) ($l['item_id'] ?? 0)]);
        if ($q > 0 && $it) $rows[] = ['item' => $it, 'qty' => $q];
    }
    if (!$rows) throw new RuntimeException('Add at least one product with a quantity.');
    require_once __DIR__ . '/stock_ops.php';
    return in_tx(function () use ($from, $to, $date, $rows, $note, $userId, $G) {
        foreach ($rows as $r) {
            $have = godown_qty((int) $r['item']['id'], $from);
            if ($r['qty'] > $have + 0.0005) throw new RuntimeException('"' . $r['item']['name'] . '": only ' . qty_fmt($have) . ' in ' . $G[$from]['name'] . '.');
        }
        $no = next_transfer_no();
        $id = insert('stock_transfers', ['transfer_no' => $no, 'from_godown' => $from, 'to_godown' => $to,
                                         'transfer_date' => preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) ? $date : today(),
                                         'note' => mb_substr(trim((string) $note), 0, 255) ?: null, 'created_by' => $userId]);
        foreach ($rows as $r) {
            $iid = (int) $r['item']['id'];
            insert('stock_transfer_items', ['transfer_id' => $id, 'item_id' => $iid, 'description' => $r['item']['name'], 'qty' => $r['qty']]);
            stock_godown_use($from, fn() => move_stock($iid, -$r['qty'], 'transfer', 'stock_transfer', $id, $no . ' to ' . $G[$to]['name']));
            stock_godown_use($to, fn() => move_stock($iid, $r['qty'], 'transfer', 'stock_transfer', $id, $no . ' from ' . $G[$from]['name']));
        }
        return $id;
    });
}

/** Undo a transfer: the goods go back. */
function delete_stock_transfer(int $id): void
{
    $t = one("SELECT * FROM stock_transfers WHERE id = ?", [$id]);
    if (!$t) throw new RuntimeException('Transfer not found.');
    require_once __DIR__ . '/stock_ops.php';
    in_tx(function () use ($t, $id) {
        foreach (all("SELECT * FROM stock_transfer_items WHERE transfer_id = ?", [$id]) as $l) {
            stock_godown_use((int) $t['to_godown'], fn() => move_stock((int) $l['item_id'], -(float) $l['qty'], 'transfer', 'stock_transfer', $id, $t['transfer_no'] . ' deleted'));
            stock_godown_use((int) $t['from_godown'], fn() => move_stock((int) $l['item_id'], (float) $l['qty'], 'transfer', 'stock_transfer', $id, $t['transfer_no'] . ' deleted'));
        }
        q("DELETE FROM stock_transfer_items WHERE transfer_id = ?", [$id]);
        q("DELETE FROM stock_transfers WHERE id = ?", [$id]);
    });
}
