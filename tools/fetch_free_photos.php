<?php
/**
 * Give products without a photo free pictures with NO copyright (public domain mark / CC0, from Openverse),
 * one search per CATEGORY: the same pictures go to every product of that category that has no photo yet.
 * The shop shows them as "Representative picture" with their credit. Check the result in Admin → Online Shop → Photos
 * and remove any picture that does not show the right kind of part.
 *
 *   php tools/fetch_free_photos.php --dry-run            what it would search and find, saves nothing
 *   php tools/fetch_free_photos.php                      all categories, 2 pictures each
 *   php tools/fetch_free_photos.php --per=3 --limit=20   3 pictures, first 20 categories (most products first)
 *   php tools/fetch_free_photos.php --category="SPARK PLUG" [--query="spark plug"]
 *   (multi-company copy: add --company=<code>)
 *
 * Only pictures whose title / tags contain every search word are used. Categories with no good match are listed at the end:
 * give them better words with --category=… --query=…, or photos of your own.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$opt = ['dry-run' => false, 'per' => 2, 'limit' => 0, 'category' => '', 'query' => '', 'db' => ''];
foreach (array_slice($argv, 1) as $a) {
    if ($a === '--dry-run') $opt['dry-run'] = true;
    elseif (preg_match('/^--(per|limit|category|query|db|company)=(.*)$/s', $a, $m)) $opt[$m[1]] = $m[2];
    elseif ($a === '--help' || $a === '-h') { echo preg_replace('/^ \* ?/m', '', explode('*/', explode('/**', file_get_contents(__FILE__), 2)[1])[0]); exit(0); }
    else { fwrite(STDERR, "Unknown option $a (see --help)\n"); exit(2); }
}
if ($opt['db'] !== '') define('DB_NAME', $opt['db']);
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/shop.php';
if (!shop_ready()) { fwrite(STDERR, "The shop tables are missing: run  php tools/migrate.php  first.\n"); exit(1); }

$per = max(1, min(SHOP_MAX_PHOTOS, (int) $opt['per']));
$noPhoto = "i.active = 1 AND NOT EXISTS (SELECT 1 FROM item_images im WHERE im.item_id = i.id)";
if ($opt['category'] !== '') {
    $cats = all("SELECT i.category, COUNT(*) AS n FROM items i WHERE $noPhoto AND i.category = ? GROUP BY i.category", [$opt['category']]);
} else {
    $cats = all("SELECT i.category, COUNT(*) AS n FROM items i WHERE $noPhoto AND i.category IS NOT NULL AND i.category <> '' GROUP BY i.category ORDER BY n DESC, i.category");
}
if ((int) $opt['limit'] > 0) $cats = array_slice($cats, 0, (int) $opt['limit']);
if (!$cats) { echo "Nothing to do: no products without a photo" . ($opt['category'] !== '' ? " in category {$opt['category']}" : '') . ".\n"; exit(0); }

$done = 0; $products = 0; $missed = [];
foreach ($cats as $n => $c) {
    $query = $opt['query'] !== '' ? $opt['query'] : free_photo_query(['category' => $c['category'], 'name' => '']);
    printf("[%d/%d] %s (%d product%s) — search \"%s\": ", $n + 1, count($cats), $c['category'], $c['n'], $c['n'] == 1 ? '' : 's', $query);
    if ($query === '') { echo "no usable words\n"; $missed[] = $c['category']; continue; }
    try {
        $found = free_photo_search($query, $per);
    } catch (Throwable $e) {
        echo 'ERROR ' . $e->getMessage() . "\n";
        $missed[] = $c['category'];
        if (str_contains($e->getMessage(), 'busy')) { echo "Stopping: the library asks to slow down. Run again later — finished categories are skipped.\n"; break; }
        continue;
    }
    if (!$found) { echo "nothing that matches\n"; $missed[] = $c['category']; sleep(2); continue; }
    echo count($found) . " found\n";
    foreach ($found as $f) echo "      - {$f['title']} · " . strtoupper($f['licence']) . " · {$f['landing']}\n";
    if ($opt['dry-run']) { sleep(2); continue; }

    // download once (on the first product), then the same files go to the other products of the category
    $ids = array_map('intval', array_column(all("SELECT i.id FROM items i WHERE $noPhoto AND i.category = ? ORDER BY i.id", [$c['category']]), 'id'));
    if (!$ids) continue;
    $rows = [];
    foreach ($found as $f) {
        try { $rows[] = one("SELECT * FROM item_images WHERE id = ?", [free_photo_save($ids[0], $f)]); }
        catch (Throwable $e) { echo "      ! not saved: " . $e->getMessage() . "\n"; }
    }
    if (!$rows) { $missed[] = $c['category']; continue; }
    foreach (array_slice($ids, 1) as $iid) foreach ($rows as $r) shop_add_photo($iid, $r['file'], $r);
    $done++; $products += count($ids);
    echo "      → " . count($rows) . " picture(s) on " . count($ids) . " product(s)\n";
    sleep(2);   // be gentle with the free library
}
echo "\n" . ($opt['dry-run'] ? 'Dry run — nothing saved.' : "Done: $done categor" . ($done == 1 ? 'y' : 'ies') . ", $products product(s) got pictures.") . "\n";
if ($missed) echo "No good match (" . count($missed) . "): " . implode(', ', $missed) . "\n  → try  --category=\"…\" --query=\"simple english words\"  or add your own photos.\n";
$left = (int) scalar("SELECT COUNT(*) FROM items i WHERE $noPhoto");
echo "Products still without a photo: $left (products with no category are not searched — add their photos in Admin → Online Shop → Photos).\n";
