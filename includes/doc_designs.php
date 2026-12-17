<?php
/**
 * The shop's designs: GST bill PDF, receipt (80 mm) and the receipt pictures for WhatsApp.
 * level 0 = every edition, 1 = Enterprise and Premium, 2 = Premium only. A free trial has level 0.
 * Settings keys: invoice_layout, receipt_design, wa_design. A design the edition does not have falls back to the standard one
 * (the choice is kept, so it comes back with the edition).
 */
const BILL_DESIGNS = [   // key => [name, about, level]
    'modern'  => ['Navy',          'Blue header, boxes for buyer and details, GST table', 0],
    'tally'   => ['Classic table', 'Ruled like Tally: HSN tax summary, declaration, bank', 0],
    'band'    => ['Colour band',   'A wide teal band with the shop name across the page', 1],
    'lines'   => ['Clean lines',   'White paper, thin lines, big title. Uses little ink', 1],
    'elegant' => ['Elegant',       'Shop name in the centre, maroon and gold, book letters', 1],
    'royal'   => ['Royal gold',    'Deep blue and gold with a frame around the page', 2],
    'wave'    => ['Colour wave',   'Blue to green wave behind the shop name', 2],
];
const RECEIPT_DESIGNS = [
    'thermal' => ['Ordinary thermal', 'The plain receipt for every thermal printer', 0],
    'center'  => ['Centred',          'Logo and shop name in the middle', 1],
    'boxed'   => ['Boxed',            'Frames and a solid total bar', 1],
    'big'     => ['Big letters',      'Easy to read, total very large', 1],
    'compact' => ['Paper saver',      'Small and short, no logo', 1],
    'colour'  => ['Colour',           'Teal header, for sending as PDF', 1],
    'royal'   => ['Royal gold',       'Deep blue and gold, for sending as PDF', 2],
];
const WA_DESIGNS = [     // drawn on the phone: mobile/www/designs.js has the same keys
    'classic' => ['Classic',     'White, your colour on top', 0],
    'band'    => ['Colour head', 'Shop name on a wide colour band', 1],
    'ticket'  => ['Ticket',      'Like a ticket with cut edges', 1],
    'simple'  => ['Simple',      'Black on white with thin lines', 1],
    'soft'    => ['Soft green',  'Light green, round boxes', 1],
    'night'   => ['Night blue',  'Dark blue with a bright total', 2],
    'royal'   => ['Royal gold',  'Deep blue and gold with a frame', 2],
    'aurora'  => ['Aurora',      'Blue and green glow behind the shop name', 2],
];
/** kind => [setting key, list, standard design] */
const DESIGN_KINDS = ['bill' => ['invoice_layout', BILL_DESIGNS, 'modern'], 'receipt' => ['receipt_design', RECEIPT_DESIGNS, 'thermal'], 'wa' => ['wa_design', WA_DESIGNS, 'classic']];

/** 0 = standard designs, 1 = + the five designs, menus and backgrounds (Enterprise), 2 = + Premium designs and posters. */
function design_level(): int
{
    if (multi_company() && licence_state()['status'] === 'demo') return 0;   // a company on its free trial: the app has every feature, but the standard look
    return edition_has('posters') ? 2 : (edition_has('templates') ? 1 : 0);
}

function design_default(string $kind): string
{
    return $kind === 'bill' && is_grocery() ? 'tally' : DESIGN_KINDS[$kind][2];
}

/** May this design be used here? */
function design_ok(string $kind, string $key): bool
{
    return isset(DESIGN_KINDS[$kind][1][$key]) && DESIGN_KINDS[$kind][1][$key][2] <= design_level();
}

/** The design in use. */
function design_of(string $kind): string
{
    $v = (string) setting(DESIGN_KINDS[$kind][0], '');
    return design_ok($kind, $v) ? $v : design_default($kind);
}

/** Save a choice; false = unknown or not in this edition. Stored PDFs are made again. */
function design_save(string $kind, string $key): bool
{
    if (!isset(DESIGN_KINDS[$kind]) || !design_ok($kind, $key)) return false;
    if ((string) setting(DESIGN_KINDS[$kind][0], '') === $key) return true;
    save_setting(DESIGN_KINDS[$kind][0], $key);
    if ($kind !== 'wa') save_setting('pdf_settings_ts', (string) time());
    return true;
}

/** For the settings screens: [[key, name, about, level, locked, on, picture]] */
function design_list(string $kind): array
{
    $cur = design_of($kind); $lvl = design_level(); $out = [];
    foreach (DESIGN_KINDS[$kind][1] as $k => [$name, $about, $level]) {
        $f = "assets/img/designs/$kind-$k.webp";
        $out[] = ['key' => $k, 'name' => $name, 'about' => $about, 'level' => $level, 'locked' => $level > $lvl, 'on' => $k === $cur,
                  'img' => is_file(APP_ROOT . '/' . $f) ? url($f) . '?v=' . filemtime(APP_ROOT . '/' . $f) : ''];
    }
    return $out;
}

/** Colours of a bill made from the modern layout: [dark, accent, soft] instead of navy, sky and light blue. */
const BILL_INK = ['band' => ['#0f766e', '#f59e0b', '#e8f5f3'], 'lines' => ['#111827', '#6b7280', '#ffffff'], 'elegant' => ['#7a1f2b', '#b8893b', '#faf5ec'],
                  'royal' => ['#0b1f4b', '#c9a24b', '#f8f3e6'], 'wave' => ['#1747a6', '#0fa3a3', '#eaf4fb']];

/** Extra CSS of a bill design (dompdf: simple selectors only). */
function bill_design_css(string $d): string
{
    $wide = '.hb { margin: -26pt -26pt 0; padding: 20pt 26pt 16pt; } .hb td { vertical-align: middle; color: #ffffff; } .hb .co { color: #ffffff; font-size: 19pt; } .hb .tag { color: #ffffff; }
      .hb .sm, .hb .navy { color: #ffffff; } .hb .doc-title { background: none; color: #ffffff; font-size: 15pt; text-align: right; padding: 0; } .hb .copy { text-align: right; color: #ffffff; }
      .hb .meta td { border: 0; padding: 1.5pt 0; color: #ffffff; } .hb .meta td.k, .hb .meta td.v { color: #ffffff; } .hb .lg { background: #ffffff; padding: 4pt; border-radius: 7pt; width: 52pt; } ';
    return match ($d) {
        'band' => $wide . '.hb { background: #0f766e; border-bottom: 4pt solid #f59e0b; } .box { border-radius: 5pt; } .box-h { border-radius: 5pt 5pt 0 0; color: #0f766e; } .items th { background: #e8f5f3; color: #0f766e; border-bottom: 1.4pt solid #0f766e; padding: 6pt 4pt; }',
        'lines' => '.co { font-size: 15pt; } .doc-title { background: none; color: #111827; font-size: 17pt; letter-spacing: 0; text-align: right; padding: 0; } .copy { text-align: right; } .accent { height: 1.2pt; background: #111827; }
           .box { border: 0; border-top: 0.6pt solid #111827; } .box-h { background: none; border: 0; padding: 5pt 0 0; } .box-b { padding: 4pt 0; } .items th { background: none; color: #111827; border-top: 1.2pt solid #111827; border-bottom: 0.6pt solid #111827; }
           .items tr.alt td { background: none; } .items tfoot td { background: none; } .words { background: none; border-left: 0; padding: 2pt 0; } .gstd th, .gstd td { border: 0; border-bottom: 0.5pt solid #d1d5db; } .gstd th { background: none; }
           .tot td { padding-left: 0; padding-right: 0; } .grand td { background: none; color: #111827; border-top: 1.2pt solid #111827; border-bottom: 1.2pt solid #111827; font-size: 13pt; } .sign { border-top: 0; }',
        'elegant' => 'body { font-family: "DejaVu Serif", serif; } .hc { text-align: center; } .hc .co { font-size: 18pt; letter-spacing: 1pt; line-height: 1.1; } .hc .tag { margin: 0 0 1pt; } .hc img { height: 34pt; } .tot td { padding: 2.6pt 8pt; } .bank td { font-size: 7.2pt; } .gstd td, .gstd th { padding: 2pt 4pt; } .foot { margin-top: 4pt; } .hc .rule { border-top: 0.6pt solid #b8893b; border-bottom: 1.8pt solid #7a1f2b; height: 2pt; margin: 4pt 0 0; } .items { margin-top: 5pt; } .items td { padding: 2.4pt 4pt; } .box-b { padding: 3pt 8pt; } .box-h { padding: 2.6pt 8pt; } .grand td { padding: 6pt 8pt; }
           .hc .doc-title { background: none; color: #7a1f2b; font-size: 11.5pt; letter-spacing: 3pt; padding: 0; } .hc .copy { padding: 0; } .hm { margin-bottom: 7pt; } .hm td { font-size: 8pt; vertical-align: middle; border-bottom: 0.5pt solid #d9c9a3; padding: 3pt 2pt; }
           .box { border-color: #d9c9a3; } .box-h { border-color: #d9c9a3; color: #7a1f2b; } .items td { border-color: #eadfc6; } .items tr.alt td { background: #fdfaf3; } .items tfoot td { border-top: 0.8pt solid #b8893b; border-bottom: 0.8pt solid #b8893b; }
           .grand td { border-top: 2pt solid #b8893b; } .words { background: #faf5ec; }',
        'royal' => $wide . '.frame { position: fixed; top: -14pt; left: -14pt; right: -14pt; bottom: -14pt; border: 1.4pt solid #c9a24b; } .hb { margin: -10pt -10pt 0; padding: 16pt 16pt 13pt; background: #0b1f4b; border-bottom: 2.4pt solid #c9a24b; }
           .hb .co, .hb .tag, .hb .doc-title { color: #f0d48a; } .hb .meta td.v { color: #f0d48a; } .items th { color: #f0d48a; } .items tfoot td { border-top: 1pt solid #c9a24b; border-bottom: 1pt solid #c9a24b; } .box { border-color: #d9c68f; } .box-h { border-color: #d9c68f; color: #0b1f4b; }
           .grand td { color: #f0d48a; font-size: 13pt; padding: 9pt 8pt; } .words { background: #f8f3e6; }',
        'wave' => $wide . '.hb { padding-top: 15pt; padding-bottom: 30pt; background-image: url("' . design_wave_uri() . '"); background-size: 100% 100%; background-repeat: no-repeat; } .accent { display: none; } .box { border-radius: 7pt; border-color: #cfe0f2; } .box-h { border-radius: 7pt 7pt 0 0; border-color: #cfe0f2; }
           .items td { padding: 3.4pt 4pt; } .grand td { font-size: 13pt; padding: 8pt; }',
        default => '',
    };
}

/** The head of the Colour wave bill: blue to green with a curved lower edge (JPEG data address, drawn once per request). */
function design_wave_uri(): string
{
    static $uri = null;
    if ($uri !== null) return $uri;
    $w = 1190; $h = 330;
    $im = imagecreatetruecolor($w, $h);
    $cols = [];
    for ($i = 0; $i < 256; $i++) { $k = $i / 255; $cols[$i] = imagecolorallocate($im, (int) (19 + $k * -4), (int) (54 + $k * 102), (int) (156 + $k * -2)); }
    $white = imagecolorallocate($im, 255, 255, 255);
    imagefill($im, 0, 0, $white);
    $light = imagecolorallocate($im, 159, 218, 222);
    for ($x = 0; $x < $w; $x++) {
        $t = $x / $w;
        $y2 = (int) (300 + 22 * sin($t * 5.2 + 0.4));
        $y1 = (int) (276 + 22 * sin($t * 5.2 + 1.1));
        imageline($im, $x, 0, $x, $y2, $light);
        imageline($im, $x, 0, $x, $y1, $cols[(int) ($t * 255)]);
    }
    imagealphablending($im, true);
    for ($r = 0; $r < 3; $r++) imagefilledellipse($im, 1040 - $r * 60, 20, 360 - $r * 90, 360 - $r * 90, imagecolorallocatealpha($im, 255, 255, 255, 118));
    ob_start(); imagejpeg($im, null, 88); $b = (string) ob_get_clean(); imagedestroy($im);
    return $uri = 'data:image/jpeg;base64,' . base64_encode($b);
}

/** Extra CSS of a receipt design. */
function receipt_design_css(string $d): string
{
    $sans = 'body { font-family: "DejaVu Sans", sans-serif; } ';
    $head = fn($bg, $fg, $line) => $sans . ".rh { margin: -10pt -10pt 4pt; padding: 12pt 10pt 9pt; background: $bg; text-align: center; border-bottom: 2.4pt solid $line; } .rh div { color: $fg; } .rh .lg { background: #ffffff; padding: 3pt; border-radius: 6pt; }
        .title span { border: 0; color: $bg; } .grand td { color: #ffffff; background: $bg; border: 0; padding: 4pt 5pt; font-size: 8.8pt; white-space: nowrap; } .grand .small { font-size: 5.8pt; } .ih td { color: $bg; border-bottom: 0.9pt solid $bg; } .cut { border-top: 0.6pt solid #cbd5e1; } ";
    return match ($d) {
        'center'  => $sans . '.rh { text-align: center; margin-bottom: 3pt; } .co { font-size: 14pt; } .title span { border: 0; letter-spacing: 1.4pt; font-size: 9pt; } .cut { border-top: 0.6pt solid #000; }',
        'boxed'   => $sans . '.title { background: #000; padding: 2.4pt 0 3pt; } .title span { color: #fff; border: 0; } .co { font-size: 12.5pt; } .cut { border-top: 0; margin: 4pt 0; } .items { border: 0.8pt solid #000; } .items td { padding: 2pt 3pt; border-bottom: 0.4pt solid #999; } .items td:first-child { padding-left: 3pt; } .ih td { border-bottom: 0.8pt solid #000; }
            .grand { margin: 3pt 0; } .grand td { background: #000; color: #fff; padding: 4pt 5pt; border: 0; font-size: 8.8pt; white-space: nowrap; } .grand .small { font-size: 5.8pt; }',
        'big'     => $sans . 'body { font-size: 9.2pt; } .co { font-size: 16pt; } .small, .sub td, .ih td { font-size: 7.8pt; } .co-addr { font-size: 8.6pt; } .grand td { font-size: 9.8pt; padding: 4pt 0; border-top: 1.4pt solid #000; white-space: nowrap; } .grand .small { font-size: 5.6pt; } table.grand td { font-size: 13pt; } table.grand .small { font-size: 7pt; }',
        'compact' => 'body { font-size: 6.6pt; line-height: 1.15; } .co { font-size: 9.6pt; } .co-addr { font-size: 6.4pt; } .co-ph { font-size: 6.6pt; } td { padding: 0.2pt 0; } .items td { padding: 0.4pt 0 0.4pt 3pt; } .small, .sub td, .ih td { font-size: 5.8pt; } .cut { margin: 1.4pt 0; border-top: 0.5pt dotted #000; } .title { margin-bottom: 1pt; } .title span { font-size: 7pt; letter-spacing: 1pt; border: 0; } .grand td { font-size: 8.4pt; padding: 1pt 0; }',
        'colour'  => $head('#0f766e', '#ffffff', '#f59e0b'),
        'royal'   => $head('#0b1f4b', '#f0d48a', '#c9a24b') . '.grand td { color: #f0d48a; }',
        default   => '',
    };
}
