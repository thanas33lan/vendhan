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
            'lines' => ['type' => 'array', 'description' => 'Every line with an amount, top to bottom (not the total line). Also lines that are only an amount (a sum like 250 + 300).',
                'items' => ['type' => 'object', 'additionalProperties' => false, 'required' => ['text', 'qty', 'rate', 'amount', 'minus'],
                    'properties' => [
                        'text'   => ['type' => 'string', 'description' => 'The item / words on the line as written, short (English letters).'],
                        'qty'    => $num('Quantity on the line (the number before × / x / @ / "nos").'),
                        'rate'   => $num('Rate per piece on the line.'),
                        'amount' => $num('The amount WRITTEN at the end of the line (copy it, do not calculate).'),
                        'minus'  => ['type' => 'boolean', 'description' => 'true when the line is taken away (discount, less, advance paid, minus sign).'],
                    ]]],
            'written_total' => $num('The grand total WRITTEN on the paper (copy it, do not calculate).'),
            'problem' => ['type' => 'string', 'description' => 'If unreadable or something is unclear: one short sentence. Else empty.'],
        ]];
}

const CALC_CHECK_PROMPT = 'This is a photo of a hand-written (or printed) bill, estimate or calculation from a shop in India. '
    . 'Copy exactly what is WRITTEN: for every line its quantity, rate and the amount written at the end, and the total written at the bottom. '
    . 'Do not correct anything and do not calculate — we check the arithmetic ourselves. Indian numbers: 1,00,000 = 100000. '
    . 'Ignore phone numbers, dates and bill numbers.';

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

/** The arithmetic: each line's qty × rate against the written amount, and the sum against the written total. */
function calc_check_math(array $r): array
{
    $n = fn($v) => is_numeric($v) ? round((float) $v, 2) : null;
    $near = fn($a, $b) => abs($a - $b) < 0.51;   // rounding to the rupee is fine
    $lines = []; $sum = 0.0; $allOk = true;
    foreach (array_slice($r['lines'], 0, 80) as $l) {
        $q = $n($l['qty'] ?? null); $rt = $n($l['rate'] ?? null); $w = $n($l['amount'] ?? null);
        $right = $q !== null && $rt !== null ? round($q * $rt, 2) : $w;
        $ok = $w === null || $right === null || $near($w, $right);
        if (!$ok) $allOk = false;
        $val = $right ?? 0.0;
        $sum += !empty($l['minus']) ? -$val : $val;
        $lines[] = ['text' => mb_substr(trim((string) ($l['text'] ?? '')), 0, 80), 'qty' => $q, 'rate' => $rt, 'written' => $w, 'right' => $right,
                    'minus' => !empty($l['minus']), 'ok' => $ok];
    }
    $sum = round($sum, 2);
    $wt = $n($r['written_total'] ?? null);
    $tOk = $wt === null || $near($wt, $sum);
    return ['lines' => $lines, 'total' => ['written' => $wt, 'right' => $sum, 'ok' => $tOk], 'all_ok' => $allOk && $tOk,
            'problem' => mb_substr(trim((string) ($r['problem'] ?? '')), 0, 200)];
}
