<?php
/**
 * Barcodes for products that have none from the maker (app 1.30). Each product gets an in-shop EAN-13 made from its
 * own number (items.id): "2" (in-store range) + "0" + the id in 10 digits + the check digit — e.g. id 57 → 2000000000572.
 * It is saved in items.barcode the first time it is needed, so scanning finds the product (bill, stock) like any barcode.
 * ean13_svg() draws it for the label page (admin/items/label.php); the app prints it on the Bluetooth printer.
 */

/** The EAN-13 check digit of 12 digits. */
function ean13_check(string $d12): int
{
    $s = 0;
    for ($i = 0; $i < 12; $i++) $s += (int) $d12[$i] * ($i % 2 ? 3 : 1);
    return (10 - $s % 10) % 10;
}

/** The in-shop code for a product id ("2" + "0"…; another prefix digit when that code is taken by a different product). */
function item_internal_barcode(int $id): string
{
    foreach (['20', '21', '22', '23', '24'] as $pre) {
        $d12 = $pre . str_pad((string) $id, 10, '0', STR_PAD_LEFT);
        $code = $d12 . ean13_check($d12);
        $other = scalar("SELECT id FROM items WHERE barcode = ? AND id <> ? LIMIT 1", [$code, $id]);
        if (!$other) return $code;
    }
    throw new RuntimeException('Could not make a free barcode for this product.');
}

/** The product's barcode — its own, or a new in-shop one saved now ($make = false: only read). null when none. */
function item_barcode_ensure(int $id, bool $make = true): ?string
{
    $cur = trim((string) scalar("SELECT barcode FROM items WHERE id = ?", [$id]));
    if ($cur !== '') return $cur;
    if (!$make) return null;
    $code = item_internal_barcode($id);
    q("UPDATE items SET barcode = ? WHERE id = ? AND (barcode IS NULL OR barcode = '')", [$code, $id]);
    return trim((string) scalar("SELECT barcode FROM items WHERE id = ?", [$id])) ?: $code;
}

/** Is it a valid EAN-13 (13 digits, right check digit)? */
function is_ean13(string $c): bool
{
    return (bool) preg_match('/^\d{13}$/', $c) && ean13_check(substr($c, 0, 12)) === (int) $c[12];
}

/** SVG of a barcode: EAN-13 when the code is one, else Code 128 (any text a maker printed). $h = bar height in px. */
function barcode_svg(string $code, int $h = 56, float $m = 2.0): string
{
    $bits = is_ean13($code) ? ean13_bits($code) : code128_bits($code);
    $w = strlen($bits) * $m + 20 * $m;
    $x = 10 * $m; $rects = '';
    for ($i = 0, $n = strlen($bits); $i < $n; $i++) {
        if ($bits[$i] !== '1') continue;
        $j = $i; while ($j + 1 < $n && $bits[$j + 1] === '1') $j++;
        $rects .= '<rect x="' . ($x + $i * $m) . '" y="0" width="' . (($j - $i + 1) * $m) . '" height="' . $h . '"/>';
        $i = $j;
    }
    $txt = htmlspecialchars($code, ENT_QUOTES);
    return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ' . $w . ' ' . ($h + 16) . '" width="' . $w . '" height="' . ($h + 16) . '" role="img" aria-label="' . $txt . '">'
        . '<rect width="100%" height="100%" fill="#fff"/><g fill="#000">' . $rects . '</g>'
        . '<text x="' . ($w / 2) . '" y="' . ($h + 13) . '" font-family="monospace" font-size="13" text-anchor="middle" letter-spacing="1">' . $txt . '</text></svg>';
}

function ean13_bits(string $c): string
{
    $L = ['0001101', '0011001', '0010011', '0111101', '0100011', '0110001', '0101111', '0111011', '0110111', '0001011'];
    $G = ['0100111', '0110011', '0011011', '0100001', '0011101', '0111001', '0000101', '0010001', '0001001', '0010111'];
    $R = ['1110010', '1100110', '1101100', '1000010', '1011100', '1001110', '1010000', '1000100', '1001000', '1110100'];
    $P = ['LLLLLL', 'LLGLGG', 'LLGGLG', 'LLGGGL', 'LGLLGG', 'LGGLLG', 'LGGGLL', 'LGLGLG', 'LGLGGL', 'LGGLGL'];
    $par = $P[(int) $c[0]];
    $b = '101';
    for ($i = 1; $i <= 6; $i++) $b .= $par[$i - 1] === 'L' ? $L[(int) $c[$i]] : $G[(int) $c[$i]];
    $b .= '01010';
    for ($i = 7; $i <= 12; $i++) $b .= $R[(int) $c[$i]];
    return $b . '101';
}

/** Code 128 (set B, printable ASCII) as bars. */
function code128_bits(string $s): string
{
    static $P = ['11011001100','11001101100','11001100110','10010011000','10010001100','10001001100','10011001000','10011000100','10001100100','11001001000',
      '11001000100','11000100100','10110011100','10011011100','10011001110','10111001100','10011101100','10011100110','11001110010','11001011100',
      '11001001110','11011100100','11001110100','11101101110','11101001100','11100101100','11100100110','11101100100','11100110100','11100110010',
      '11011011000','11011000110','11000110110','10100011000','10001011000','10001000110','10110001000','10001101000','10001100010','11010001000',
      '11000101000','11000100010','10110111000','10110001110','10001101110','10111011000','10111000110','10001110110','11101110110','11010001110',
      '11000101110','11011101000','11011100010','11011101110','11101011000','11101000110','11100010110','11101101000','11101100010','11100011010',
      '11101111010','11001000010','11110001010','10100110000','10100001100','10010110000','10010000110','10000101100','10000100110','10110010000',
      '10110000100','10011010000','10011000010','10000110100','10000110010','11000010010','11001010000','11110111010','11000010100','10001111010',
      '10100111100','10010111100','10010011110','10111100100','10011110100','10011110010','11110100100','11110010100','11110010010','11011011110',
      '11011110110','11110110110','10101111000','10100011110','10001011110','10111101000','10111100010','11110101000','11110100010','10111011110',
      '10111101110','11101011110','11110101110','11010000100','11010010000','11010011100','1100011101011'];
    $s = preg_replace('/[^\x20-\x7E]/', '', $s);
    $sum = 104; $b = $P[104];
    for ($i = 0, $n = strlen($s); $i < $n; $i++) { $v = ord($s[$i]) - 32; $sum += $v * ($i + 1); $b .= $P[$v]; }
    return $b . $P[$sum % 103] . $P[106];
}
