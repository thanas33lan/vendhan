<?php
/**
 * Look of the Reminders pages (admin/reminders/index.php): party pictures, number tiles and the small charts.
 * The charts are plain HTML (no library): they follow the accent colour, dark mode and the page's language.
 * Styles: "Reminders" block of assets/css/app.css (.rm-*).
 */
require_once __DIR__ . '/party_files.php';

/** Up to two letters of a name: "Sri Murugan Stores" → SM, "M/s. Ravi" → R. Tamil letters keep their vowel signs. */
function name_letters(string $name): string
{
    $name = trim(preg_replace('#^\s*(m/s|mr|mrs|ms|dr)\b\.?\s*#iu', '', $name));
    preg_match_all('/[\p{L}\p{N}][\p{L}\p{M}\p{N}]*/u', $name, $m);
    $out = '';
    foreach (array_slice($m[0], 0, 2) as $w) if (preg_match('/^\X/u', $w, $g)) $out .= $g[0];
    return $out === '' ? '?' : mb_strtoupper($out);
}

/** Newest shop photo of each party: [party id => file id]. Empty when the login may not open the photos. */
function party_shop_photo_ids(string $type, array $ids): array
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
    if (!$ids || !party_files_ready() || !can($type === 'customer' ? 'customers.view' : 'suppliers.view')) return [];
    $in = implode(',', $ids);
    return array_map('intval', array_column(all("SELECT party_id, MAX(id) fid FROM party_files WHERE party_type = ? AND kind = 'shop' AND party_id IN ($in) GROUP BY party_id", [$type]), 'fid', 'party_id'));
}

/** Round picture of a party: its shop photo, else its letters on a colour that is always the same for that name. */
function party_avatar(string $name, ?int $fileId = null, string $class = ''): string
{
    $img = $fileId ? '<img src="' . e(url('admin/party/file.php?id=' . $fileId . '&thumb=1')) . '" alt="" loading="lazy" onerror="this.remove()">' : '';
    return '<span class="rm-av ' . e($class) . '" style="--h:' . (crc32(mb_strtolower(trim($name))) % 360) . '" translate="no" aria-hidden="true">' . e(name_letters($name)) . $img . '</span>';
}

/** Number tiles. Each: [icon, tone (brand|bad|warn|good|info), label, value, note, filter]; filter ("when:late", optional) makes it a button. */
function rm_tiles(array $tiles): string
{
    $h = '<div class="rm-tiles">';
    foreach ($tiles as $t) {
        [$icon, $tone, $label, $value, $note] = $t;
        $el = isset($t[5]) ? 'button' : 'div';
        $h .= '<' . $el . (isset($t[5]) ? ' type="button" data-rm-pick="' . e($t[5]) . '"' : '') . ' class="card rm-tile rm-' . $tone . '"><span class="rm-ic"><i class="bi ' . $icon . '"></i></span><div class="rm-tile-t"><div class="rm-lb">' . e($label) . '</div>'
            . '<div class="rm-val">' . e((string) $value) . '</div>' . ($note !== '' ? '<div class="rm-note">' . e((string) $note) . '</div>' : '') . '</div></' . $el . '>';
    }
    return $h . '</div>';
}

/** A card with a title, a short hint and any content (a chart). */
function rm_card(string $title, string $hint, string $body, string $link = ''): string
{
    return '<div class="card rm-card h-100 mb-0"><div class="card-body"><div class="rm-hd"><h6>' . e($title) . '</h6>' . $link . '</div>'
        . ($hint !== '' ? '<div class="rm-note mb-3">' . e($hint) . '</div>' : '') . $body . '</div></div>';
}

/**
 * Column chart of small counts. Each column: ['label', 'sub' (under it), 'parts' => [class => n], 'tip' => [lines], 'on' => today?].
 * The number stands on the column; the rest is in the tip (mouse or keyboard).
 */
function rm_columns(array $cols): string
{
    $max = max(1, ...array_map(fn($c) => array_sum($c['parts']), $cols));
    $h = '<div class="rm-cols">';
    foreach ($cols as $c) {
        $n = array_sum($c['parts']);
        $h .= '<div class="rm-col' . (!empty($c['on']) ? ' on' : '') . '" tabindex="0"><div class="rm-plot">' . ($n ? '<span class="rm-n">' . $n . '</span>' : '')
            . '<div class="rm-stack" style="height:' . round($n / $max * 100, 1) . '%">';
        foreach ($c['parts'] as $cls => $v) if ($v) $h .= '<i class="' . e($cls) . '" style="flex:' . (int) $v . '"></i>';
        $h .= '</div></div><div class="rm-x"><b>' . e($c['label']) . '</b>' . (($c['sub'] ?? '') !== '' ? '<span>' . e($c['sub']) . '</span>' : '') . '</div>'
            . '<div class="rm-tip">' . implode('', array_map(fn($t) => '<div>' . e($t) . '</div>', $c['tip'])) . '</div></div>';
    }
    return $h . '</div>';
}

/** Ranked bars. Each row: ['label', 'value' (number), 'text' (shown), 'sub' (a text or several), 'href', 'avatar' (html), 'party' => is the label a name?]. */
function rm_bars(array $rows): string
{
    $max = max(0.01, ...array_map(fn($r) => (float) $r['value'], $rows ?: [['value' => 0]]));
    $h = '<div class="rm-bars">';
    foreach ($rows as $r) {
        $no = !empty($r['party']) ? ' translate="no"' : '';
        $label = !empty($r['href']) ? '<a href="' . e($r['href']) . '"' . $no . '>' . e($r['label']) . '</a>' : '<span' . $no . '>' . e($r['label']) . '</span>';
        $h .= '<div class="rm-bar">' . ($r['avatar'] ?? '') . '<div class="rm-bar-t"><div class="rm-bar-l">' . $label . '<b>' . e($r['text']) . '</b></div>'
            . '<div class="rm-track"><i style="width:' . round(max(0, $r['value']) / $max * 100, 1) . '%"></i></div>'
            . (($sub = array_filter((array) ($r['sub'] ?? []))) ? '<div class="rm-note">' . implode(' · ', array_map(fn($x) => '<span>' . e($x) . '</span>', $sub)) . '</div>' : '') . '</div></div>';
    }
    return $h . '</div>';
}

/** Nothing to show: icon + one line. */
function rm_empty(string $icon, string $text): string
{
    return '<div class="rm-empty"><i class="bi ' . $icon . '"></i><div>' . e($text) . '</div></div>';
}

/** "1 reminder" / "3 reminders". */
function rm_count(int $n, string $one, string $many): string { return $n . ' ' . ($n === 1 ? $one : $many); }

/** "today", "yesterday", "12 days ago". */
function rm_ago(?string $date): string { return days_ago($date); }
