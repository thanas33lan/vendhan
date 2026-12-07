<?php
/**
 * HSN search for product forms (website product add / edit, purchase lines of products without an HSN, the app's product form).
 * Type a product name → likely HSN codes with their description: first the codes the shop already uses on products with the
 * same words, then the GST portal's HSN master (config/hsn_codes.php). Typing digits looks the code up directly.
 * The person picks one or types their own — nothing is decided here.
 */

/** code => own description (4, 6, 8 digits), loaded once. */
function hsn_codes(): array
{
    static $c = null;
    return $c ??= (require APP_ROOT . '/config/hsn_codes.php');
}

/** "Heading › sub-heading › line" for a code (the 8-digit line alone often says just "Other"). */
function hsn_describe(string $code): string
{
    $c = hsn_codes();
    $parts = [];
    foreach ([4, 6, 8] as $n) {
        if (strlen($code) < $n || !isset($c[substr($code, 0, $n)])) continue;
        $t = $c[substr($code, 0, $n)];
        if ($n === 4 && mb_strlen($t) > 90) $t = mb_substr($t, 0, 87) . '…';
        if (!in_array($t, $parts, true)) $parts[] = $t;
    }
    return implode(' › ', $parts);
}

/** Shop words → the words the HSN list uses. */
const HSN_WORDS = [
    'BATTERY' => ['ACCUMULATORS'], 'BATTERIES' => ['ACCUMULATORS'], 'OIL' => ['LUBRICATING'], 'GREASE' => ['LUBRICATING', 'GREASE'],
    'TYRE' => ['TYRES'], 'TUBE' => ['INNER', 'TUBES'], 'BULB' => ['LAMPS'], 'PLUG' => ['SPARKING', 'PLUGS'], 'BEARING' => ['BEARINGS'],
    'HELMET' => ['HEADGEAR', 'SAFETY'], 'BOLT' => ['BOLTS'], 'NUT' => ['NUTS'], 'SCREW' => ['SCREWS'], 'WASHER' => ['WASHERS'],
    'CHAIN' => ['CHAIN'], 'SPROCKET' => ['SPROCKETS'], 'COOLANT' => ['ANTI-FREEZING'], 'HORN' => ['SOUND', 'SIGNALLING'],
    'MIRROR' => ['MIRRORS'], 'BELT' => ['BELTS', 'TRANSMISSION'], 'GASKET' => ['GASKETS'], 'SEAL' => ['SEALS'], 'HOSE' => ['TUBES', 'PIPES', 'HOSES'],
    'WIRE' => ['WIRE'], 'CABLE' => ['CABLES'], 'FUSE' => ['FUSES'], 'RELAY' => ['RELAYS'], 'SWITCH' => ['SWITCHES'], 'PISTON' => ['PISTONS'],
];
/** Two-wheeler words: the part is "of motorcycles" (8714) rather than "of motor vehicles" (8708). */
const HSN_BIKE = ['SPLENDOR', 'PULSAR', 'ACTIVA', 'BIKE', 'SCOOTER', 'SCOOTY', 'MOTORCYCLE', 'PASSION', 'APACHE', 'JUPITER', 'DISCOVER', 'PLATINA',
    'SHINE', 'UNICORN', 'DIO', 'FZ', 'R15', 'BULLET', 'CLASSIC', 'XL', 'TVS', 'GLAMOUR', 'HF', 'DELUXE', 'CBZ', 'KARIZMA', 'DUKE', 'NTORQ', 'ACCESS'];

function hsn_tokens(string $s): array
{
    $w = preg_split('/[^A-Z0-9]+/', strtoupper($s), -1, PREG_SPLIT_NO_EMPTY);
    return array_values(array_unique(array_filter($w, fn($x) => strlen($x) >= 3 && !ctype_digit($x)
        && !in_array($x, ['THE', 'AND', 'FOR', 'WITH', 'NOS', 'PCS', 'SET', 'OTHER', 'OTHERS', 'NEW', 'TYPE'], true))));
}

/** Singular form for matching ("CABLES" = "CABLE", "MOTORCYCLES" = "MOTORCYCLE"). */
function hsn_stem(string $w): string
{
    return strlen($w) > 3 && str_ends_with($w, 'S') && !str_ends_with($w, 'SS') ? substr($w, 0, -1) : $w;
}

/**
 * Codes most shops of this kind use for common goods: a name with one of these words gets them first.
 * [words, codes for a two-wheeler, codes otherwise]
 */
const HSN_PREFER = [
    [['BATTERY', 'BATTERIES', 'AMARON', 'EXIDE', 'LIVGUARD', 'SF'], ['85071000'], ['85071000']],
    [['OIL', 'ENGINE OIL', 'CASTROL', 'SERVO', 'VEEDOL', 'GULF', 'MOTUL', 'MOBIL', 'HP', 'LUBRICANT', '2T', '4T'], ['27101980'], ['27101980']],
    [['TYRE', 'TYRES', 'TIRE'], ['40114010'], ['40111010']],
    [['TUBE'], ['40139049'], ['40139049']],
    [['HEADLIGHT', 'INDICATOR', 'TAILLIGHT', 'BLINKER'], ['85122010'], ['85122010']],
];

/**
 * Likely HSN codes for $q (a product name, or digits of a code), best first:
 * [['code', 'desc', 'yours' => products of this shop using it (0 = from the list)], …]. $brand / $category help a little.
 */
function hsn_search(string $q, int $limit = 12, string $category = ''): array
{
    $q = trim($q);
    if ($q === '') return [];
    $out = [];
    if (preg_match('/^\d{2,8}$/', $q)) {   // a code (or its start) was typed
        foreach (hsn_codes() as $code => $t) {
            $code = (string) $code;
            if (str_starts_with($code, $q)) { $out[] = ['code' => $code, 'desc' => hsn_describe($code), 'yours' => 0]; if (count($out) >= $limit) break; }
        }
        return $out;
    }
    $words = hsn_tokens($q . ' ' . $category);
    if (!$words) return [];
    // 1) what this shop already uses for products with these words
    $sql = []; $p = [];
    foreach (array_slice($words, 0, 5) as $w) { $sql[] = 'name LIKE ?'; $p[] = '%' . $w . '%'; }
    $mine = all("SELECT hsn_code, COUNT(*) n, MAX(name) eg, (" . implode(' + ', array_map(fn($s) => "($s)", $sql)) . ") hits FROM items
                 WHERE active = 1 AND hsn_code IS NOT NULL AND hsn_code <> '' AND (" . implode(' OR ', $sql) . ")
                 GROUP BY hsn_code ORDER BY hits DESC, n DESC LIMIT 4", [...$p, ...$p]);
    foreach ($mine as $m) {
        if ((int) $m['hits'] < max(1, (int) ceil(count(array_slice($words, 0, 5)) / 2))) continue;
        $code = preg_replace('/\D/', '', (string) $m['hsn_code']);
        $out[$code] = ['code' => $code, 'desc' => hsn_describe($code) ?: 'Used on ' . $m['eg'], 'yours' => (int) $m['n']];
    }
    // common goods: the usual code first (oil grades like 20W40 count as oil)
    $raw = preg_split('/[^A-Z0-9]+/', strtoupper($q . ' ' . $category), -1, PREG_SPLIT_NO_EMPTY);
    $bike = (bool) array_intersect($words, HSN_BIKE) || (bool) preg_grep('/^(BIKE|SCOOTER|MOTORCYCLE|TWO ?WHEELER)/', $raw);
    if (preg_grep('/^\d+W\d+$/', $raw)) $raw[] = 'OIL';
    foreach (HSN_PREFER as [$keys, $two, $four]) {
        if (!array_intersect($keys, $raw)) continue;
        foreach ($bike ? $two : $four as $code) if (!isset($out[$code])) $out[$code] = ['code' => $code, 'desc' => hsn_describe($code), 'yours' => 0];
    }
    // 2) the HSN list: every word of the name (and its HSN wording) against the code's full description
    $want = [];
    foreach ($words as $w) { $want[hsn_stem($w)] = 1.0; foreach (HSN_WORDS[$w] ?? HSN_WORDS[hsn_stem($w)] ?? [] as $x) $want[hsn_stem($x)] = max($want[hsn_stem($x)] ?? 0, 0.8); }
    if ($bike) $want['MOTORCYCLE'] = 0.9;
    $c = hsn_codes();
    $tok = [];   // tokens per 4/6-digit heading, kept for their 8-digit lines
    $scored = [];
    foreach ($c as $code => $t) {
        $code = (string) $code;
        $own = array_map('hsn_stem', hsn_tokens($t));
        $tok[$code] = $own;
        if (strlen($code) !== 8) continue;
        $all = array_unique(array_merge($own, $tok[substr($code, 0, 6)] ?? [], $tok[substr($code, 0, 4)] ?? []));
        $s = 0.0; $hit = 0;
        foreach ($want as $w => $wt) if (in_array($w, $all, true)) { $s += $wt; $hit++; }
        if (!$hit) continue;
        $s += 0.3 * count(array_intersect(array_keys($want), $own));   // the line itself names it (not only its heading)
        if ($bike && str_starts_with($code, '8714')) $s += 0.6;
        if (!$bike && str_starts_with($code, '8714') && isset($want['MOTORCYCLE'])) $s += 0.3;
        $scored[$code] = $s - strlen($t) / 2000;   // shorter, plainer lines first on a tie
    }
    arsort($scored);
    foreach (array_slice($scored, 0, $limit * 2, true) as $code => $s) {
        $code = (string) $code;
        if (isset($out[$code])) continue;
        $out[$code] = ['code' => $code, 'desc' => hsn_describe($code), 'yours' => 0];
        if (count($out) >= $limit) break;
    }
    return array_values($out);
}
