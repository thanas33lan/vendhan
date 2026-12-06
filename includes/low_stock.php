<?php
/**
 * App 1.30: low-stock alert — a phone notification (and a message in the bell) to the shop's admins when products go
 * down to their alert level (items.reorder_level > 0, the same "Low" / "Out" as the Stock screen). Each product alerts
 * once; when it is back above its level it leaves the list and alerts again the next time it runs low.
 * Checked at most every LOW_STOCK_CHECK_SECONDS: after a bill in the app, when the app polls messages, and on website pages.
 * The first check on a shop only remembers what is low now (no flood of old alerts).
 */
require_once __DIR__ . '/app_messages.php';

const LOW_STOCK_CHECK_SECONDS = 180;

function low_stock_check(bool $force = false): int
{
    try {
        if (!appmsg_ready()) return 0;
        if (!$force && time() - (int) setting('low_stock_checked', 0) < LOW_STOCK_CHECK_SECONDS) return 0;
        save_setting('low_stock_checked', (string) time());
        $low = all("SELECT id, name, part_number, unit, stock_qty, reorder_level FROM items
                    WHERE active = 1 AND reorder_level > 0 AND stock_qty <= reorder_level ORDER BY stock_qty - reorder_level, name LIMIT 500");
        $first = setting('low_stock_alerted') === null;
        $was = json_decode((string) setting('low_stock_alerted', '[]'), true) ?: [];
        $now = array_map(fn($r) => (int) $r['id'], $low);
        save_setting('low_stock_alerted', json_encode($now));
        if ($first) return 0;
        $new = array_values(array_filter($low, fn($r) => !in_array((int) $r['id'], $was, true)));
        if (!$new) return 0;
        $to = array_map('intval', array_column(all("SELECT id FROM users WHERE active = 1 AND role = 'admin'"), 'id'));
        if (!$to) return 0;
        $q = fn($v) => rtrim(rtrim(number_format((float) $v, 3, '.', ''), '0'), '.');
        $lines = array_map(fn($r) => '• ' . $r['name'] . ($r['part_number'] ? ' (' . $r['part_number'] . ')' : '') . ' — '
            . ((float) $r['stock_qty'] <= 0 ? 'out of stock' : $q($r['stock_qty']) . ' ' . $r['unit'] . ' left') . ' · alert at ' . $q($r['reorder_level']), array_slice($new, 0, 20));
        if (count($new) > 20) $lines[] = '… and ' . (count($new) - 20) . ' more';
        $title = count($new) === 1 ? 'Low stock: ' . $new[0]['name'] : 'Low stock: ' . count($new) . ' products';
        appmsg_create($title, implode("\n", $lines) . "\n\nOpen Stock → Low for the list to order.", null, $to, ['name' => 'Stock alert', 'kind' => 'stock']);
        return count($new);
    } catch (Throwable $e) {
        return 0;
    }
}
