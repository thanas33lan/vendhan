<?php
/**
 * Calculator → "Check a photo" (app 1.28+): a photo of a hand-written bill, estimate or sum. The AI only READS what is
 * written — each line's quantity, rate and the amount written, and the total written. The sums are done here, so a
 * wrong line or total is marked with the right figure (the AI is never trusted with the arithmetic).
 * Same AI key, model, monthly limit and edition rule as reading photos (includes/photo_read.php).
 */
require_once __DIR__ . '/photo_read.php';

function calc_check_allowed(): bool { return photo_read_allowed(); }

function calc_check_schema(): array
{
    $num = fn(string $d) => ['type' => ['number', 'null'], 'description' => $d . ' null if not written.'];
    return ['type' => 'object', 'additionalProperties' => false,
        'required' => ['readable', 'lines', 'written_total', 'problem'],
        'properties' => [
            'readable' => ['type' => 'boolean', 'description' => 'false if no calculation, bill or list of amounts can be read.'],
            'lines' => ['type' => 'array', 'description' => 'Every line with an amount, top to bottom, with subtotals, money received and the balance as lines of their own. Also lines that are only an amount (a sum like 250 + 300).',
                'items' => ['type' => 'object', 'additionalProperties' => false, 'required' => ['text', 'kind', 'qty', 'rate', 'amount', 'minus'],
                    'properties' => [
                        'kind'   => ['type' => 'string', 'enum' => ['item', 'subtotal', 'received', 'balance'],
                                     'description' => 'item = something that is added (goods, an old / previous balance) or taken off (discount, less, returned). subtotal = the sum of the lines above it, written under a rule, often without words. received = money the customer gave (received, paid, advance, cash, jama, varavu / வரவு). balance = what is left after the money received (balance, bal, baaki, meethi / மீதி, பாக்கி).'],
                        'text'   => ['type' => 'string', 'description' => 'The item / words on the line as written, short (English letters).'],
                        'qty'    => $num('Quantity on the line (the number before × / x / @ / "nos").'),
                        'rate'   => $num('Rate per piece on the line.'),
                        'amount' => $num('The amount WRITTEN at the end of the line (copy it, do not calculate).'),
                        'minus'  => ['type' => 'boolean', 'description' => 'true when the line is taken away (discount, less, advance paid, minus sign).'],
                    ]]],
            'written_total' => $num('The last figure WRITTEN at the bottom: the balance when money received is taken off, else the grand total (copy it, do not calculate).'),
            'problem' => ['type' => 'string', 'description' => 'If unreadable or something is unclear: one short sentence. Else empty.'],
        ]];
}

const CALC_CHECK_PROMPT = 'This is a photo of a hand-written (or printed) bill, estimate or calculation from a shop in India. '
    . 'Copy exactly what is WRITTEN: for every line its quantity, rate and the amount written at the end, and the total written at the bottom. '
    . 'Do not correct anything and do not calculate — we check the arithmetic ourselves. Indian numbers: 1,00,000 = 100000. '
    . 'Say for every line what kind it is. A figure under a rule that is the sum of the lines above is a subtotal, not another item. '
    . 'Example: "Inner 40, Tube pin 10, ---, 50, varavu 30, ---, balance 20" is item 40, item 10, subtotal 50, received 30, balance 20, and the last figure is 20. '
    . 'The notes may be in Tamil or another Indian language. Ignore the printed letterhead, phone numbers, dates and bill numbers.';

/**
 * Reads the photo and checks it. Returns ['lines' => [{text, qty, rate, written, right, ok}], 'total' => [written, right, ok],
 * 'all_ok' => bool, 'problem' => string]. $caller (tests): fn(string $jpeg): array instead of the AI.
 */
function calc_check(string $jpeg, ?callable $caller = null): array
{
    $r = $caller ? $caller($jpeg) : photo_ai_json($jpeg, calc_check_schema(), CALC_CHECK_PROMPT, 'calc_check', 3000);
    if (empty($r['readable']) || !is_array($r['lines'] ?? null) || !$r['lines'])
        throw new BillExtractError('No sum could be read' . (!empty($r['problem']) ? ': ' . $r['problem'] : '') . '. Take the photo again, closer and in good light.');
    return calc_check_math($r);
}

/**
 * What a line is, going by the AI's 'kind' and the words on it: item | subtotal | received | balance.
 * An old balance is an amount to add, so it is an item.
 */
function calc_line_kind(array $l): string
{
    $k = (string) ($l['kind'] ?? 'item');
    $t = mb_strtolower(trim((string) ($l['text'] ?? '')));
    if (preg_match('/\b(old|prev|previous|last|opening|pazhaya)\b|^o\/?b\b|பழைய|முந்தைய/u', $t)) return 'item';
    if (in_array($k, ['subtotal', 'received', 'balance'], true)) return $k;
    if (is_numeric($l['qty'] ?? null) && is_numeric($l['rate'] ?? null)) return 'item';
    if (preg_match('/^(balance|bal\.?|baaki|bakki|baki|meethi|meedhi)\b|மீதி|பாக்கி|நிலுவை/u', $t)) return 'balance';
    if (preg_match('/^(varavu|received|recd\.?|paid|cash paid|cash received|jama)\b|வரவு/u', $t)) return 'received';
    if (preg_match('/^(sub ?total|total|grand total|mot+ham)\b|மொத்தம்/u', $t)) return 'subtotal';
    return 'item';
}

/**
 * The arithmetic: each line's qty × rate against the written amount, subtotals and the balance against the sum so far, and the last figure.
 * Goods add, "less" lines and money received take away; a subtotal or balance is only checked, never added (40 + 10 = 50, received 30, balance 20).
 */
function calc_check_math(array $r): array
{
    $L = array_slice(array_values($r['lines']), 0, 80);
    $kinds = array_map('calc_line_kind', $L);
    $out = calc_check_sum($L, $kinds, $r);
    if ($out['total']['written'] !== null && !$out['total']['ok']) {
        // a bare figure that is exactly the sum of the lines above it may be a subtotal that was read as an item: taken as one when the last figure then agrees
        $k2 = $kinds; $sum = 0.0;
        foreach ($L as $i => $l) {
            $a = is_numeric($l['amount'] ?? null) ? (float) $l['amount'] : 0.0;
            if ($i > 1 && $kinds[$i] === 'item' && empty($l['minus']) && trim((string) ($l['text'] ?? '')) === '' && !is_numeric($l['qty'] ?? null) && abs($a - $sum) < 0.51) { $k2[$i] = 'subtotal'; continue; }
            if ($kinds[$i] === 'item') $sum += !empty($l['minus']) ? -$a : $a; elseif ($kinds[$i] === 'received') $sum -= $a;
        }
        if ($k2 !== $kinds && ($o2 = calc_check_sum($L, $k2, $r))['total']['ok']) $out = $o2;
    }
    return $out + ['problem' => mb_substr(trim((string) ($r['problem'] ?? '')), 0, 200)];
}

function calc_check_sum(array $L, array $kinds, array $r): array
{
    $n = fn($v) => is_numeric($v) ? round((float) $v, 2) : null;
    $near = fn($a, $b) => abs($a - $b) < 0.51;   // rounding to the rupee is fine
    $lines = []; $sum = 0.0; $allOk = true; $last = null;
    foreach ($L as $i => $l) {
        $kind = $kinds[$i];
        $q = $n($l['qty'] ?? null); $rt = $n($l['rate'] ?? null); $w = $n($l['amount'] ?? null);
        if ($kind === 'subtotal' || $kind === 'balance') { $right = round($sum, 2); $q = $rt = null; $last = $w; }
        else $right = $q !== null && $rt !== null ? round($q * $rt, 2) : $w;
        $minus = $kind === 'received' || ($kind === 'item' && !empty($l['minus']));
        if ($w !== null && $minus) $w = abs($w);
        if ($right !== null && $minus) $right = abs($right);
        $ok = $w === null || $right === null || $near($w, $right);
        if (!$ok) $allOk = false;
        if ($kind === 'item' || $kind === 'received') { $sum += $minus ? -($right ?? 0.0) : ($right ?? 0.0); $last = null; }
        $lines[] = ['text' => mb_substr(trim((string) ($l['text'] ?? '')), 0, 80), 'kind' => $kind, 'qty' => $q, 'rate' => $rt, 'written' => $w, 'right' => $right,
                    'minus' => $minus, 'ok' => $ok];
    }
    $sum = round($sum, 2);
    $wt = $last ?? $n($r['written_total'] ?? null);   // the paper ends with a total / balance line: that is the last figure
    $tOk = $wt === null || $near($wt, $sum);
    return ['lines' => $lines, 'total' => ['written' => $wt, 'right' => $sum, 'ok' => $tOk, 'balance' => in_array('received', $kinds, true) || in_array('balance', $kinds, true)],
            'all_ok' => $allOk && $tOk];
}
