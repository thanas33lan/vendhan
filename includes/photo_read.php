<?php
/**
 * AI fills a form from a photo (app 1.22+; Enterprise / Premium, like AI bill reading):
 *   supplier  a supplier's bill → the SELLER's name, phone, GSTIN, address (New supplier)
 *   customer  the customer's shop / sign board (flex) / visiting card → shop name, phones, GSTIN, address (New customer)
 *   product   a product, its box or label → name, brand, category, maker's part no., MRP, HSN, GST, unit (New product)
 * Nothing is saved here: the app shows the filled form to check, and the person presses Save.
 * Same AI model, key, monthly limit and usage log as the bill reading (includes/bill_scan.php, includes/ai.php: feature 'photo_read').
 */
require_once __DIR__ . '/bill_scan.php';   // bill_ocr_configured(), BillExtractError, own_gstin()
require_once __DIR__ . '/ai.php';

const PHOTO_READ_KINDS = ['supplier', 'customer', 'product'];

/** May this copy use it? Enterprise / Premium (and a Billora company on its trial), with the AI set up. */
function photo_read_allowed(): bool
{
    return !edition_denies('purchases.scan') && bill_ocr_configured();
}

function photo_read_schema(string $kind): array
{
    $s = fn(string $d) => ['type' => 'string', 'description' => $d . ' Empty string if it is not on the picture.'];
    $n = fn(string $d) => ['type' => ['number', 'null'], 'description' => $d . ' null if it is not on the picture.'];
    $props = $kind === 'product' ? [
        'readable'    => ['type' => 'boolean', 'description' => 'false if the picture shows no product / label that can be read.'],
        'name'        => $s('Short product name as a shop would write it on a bill, in CAPITALS, e.g. "AMARON BATTERY 35AH" or "CASTROL ACTIV 4T 20W40 1L". Include size / capacity / pack.'),
        'brand'       => $s('Brand / maker, in CAPITALS.'),
        'category'    => $s('Simple category in CAPITALS, e.g. BATTERY, ENGINE OIL, SPARK PLUG, BRAKE SHOE, BULB, FILTER.'),
        'part_no'     => $s('The maker\'s part number / model number printed on it (not the barcode).'),
        'barcode'     => $s('The barcode number (EAN / UPC digits) if readable.'),
        'mrp'         => $n('MRP in rupees printed on it (the "MRP Rs." / "M.R.P." amount, incl. of all taxes).'),
        'unit'        => $s('Unit to sell it in: Nos, Ltr, Kg, Set, Pair, Box or Mtr.'),
        'hsn'         => $s('HSN code if printed.'),
        'gst'         => $n('GST rate in percent if printed; otherwise the usual Indian GST rate for this kind of product (0, 5, 12, 18 or 28).'),
        'problem'     => $s('If readable is false or something is unclear: one short sentence why.'),
    ] : [
        'readable'    => ['type' => 'boolean', 'description' => 'false if no business name or contact details can be read.'],
        'name'        => $s('The business / shop name, in CAPITALS, as it is written (without "M/s.").'),
        'owner'       => $s('The owner\'s / contact person\'s name if shown.'),
        'phone'       => $s('Main mobile / phone number, digits only (10 digits for an Indian mobile, no +91).'),
        'phone2'      => $s('A second phone number if shown, digits only.'),
        'email'       => $s('Email address.'),
        'gstin'       => $s('GSTIN (15 characters, like 33ABCDE1234F1Z5).'),
        'address'     => $s('Street address: door number, street, area, town — one line, commas between parts, without the PIN code.'),
        'pincode'     => $s('6-digit PIN code.'),
        'problem'     => $s('If readable is false or something is unclear: one short sentence why.'),
    ];
    return ['type' => 'object', 'properties' => $props, 'required' => array_keys($props), 'additionalProperties' => false];
}

function photo_read_prompt(string $kind): string
{
    $own = own_gstin();
    return match ($kind) {
        'supplier' => "This is a photo of a supplier's bill (tax invoice) that our shop received. Read the details of the SELLER — the business that issued "
                    . "the bill (usually at the top, in the letterhead) — not the buyer (\"Bill to\" / \"Buyer\")."
                    . ($own !== '' ? " Our own GSTIN is $own: never give it as the seller's." : '') . ' Copy only what is printed; never guess.',
        'customer' => 'This is a photo taken at a customer\'s shop: the shop front with its sign board (flex banner), a visiting card, or a letterhead. '
                    . 'Read the business name and contact details. Shop boards are often in Tamil and English: give the name in English letters. '
                    . 'Copy only what is written; never guess numbers.',
        default    => 'This is a photo of a product, its box or its label, in an Indian spare-parts / general shop. Read what is printed to describe the product '
                    . 'for the shop\'s stock list. Copy numbers (MRP, part number, barcode) only when you can read them clearly.',
    };
}

/**
 * Reads a JPEG (bytes) for $kind. Returns the cleaned fields. Throws BillExtractError with a message for the person.
 * $caller (tests): fn(string $bytes, string $kind): array instead of the AI.
 */
function photo_read(string $kind, string $jpeg, ?callable $caller = null): array
{
    if (!in_array($kind, PHOTO_READ_KINDS, true)) throw new BillExtractError('Unknown kind of photo.');
    $raw = $caller ? $caller($jpeg, $kind) : photo_read_call($kind, $jpeg);
    return photo_read_clean($kind, $raw);
}

/** The AI's answer → tidy values (phones as digits, GSTIN checked, our own GSTIN dropped, numbers in range). */
function photo_read_clean(string $kind, array $r): array
{
    $t = fn($k, $max = 200) => mb_substr(trim(preg_replace('/\s+/', ' ', (string) ($r[$k] ?? ''))), 0, $max);
    $out = ['readable' => !empty($r['readable']), 'problem' => $t('problem', 200)];
    if ($kind === 'product') {
        $gst = isset($r['gst']) && is_numeric($r['gst']) ? (float) $r['gst'] : null;
        $mrp = isset($r['mrp']) && is_numeric($r['mrp']) ? round((float) $r['mrp'], 2) : null;
        return $out + ['name' => mb_strtoupper($t('name', 180)), 'brand' => mb_strtoupper($t('brand', 100)), 'category' => mb_strtoupper($t('category', 100)),
            'part_no' => $t('part_no', 80), 'barcode' => preg_replace('/\D/', '', $t('barcode', 40)), 'mrp' => $mrp !== null && $mrp > 0 && $mrp < 10000000 ? $mrp : null,
            'unit' => $t('unit', 20), 'hsn' => preg_replace('/[^0-9]/', '', $t('hsn', 20)), 'gst' => in_array($gst, [0.0, 5.0, 12.0, 18.0, 28.0], true) ? $gst : null];
    }
    $phone = function ($k) use ($t) {
        $d = preg_replace('/\D/', '', $t($k, 40));
        if (strlen($d) === 12 && str_starts_with($d, '91')) $d = substr($d, 2);
        if (strlen($d) === 11 && $d[0] === '0') $d = substr($d, 1);
        return strlen($d) >= 6 && strlen($d) <= 12 ? $d : '';
    };
    $gstin = strtoupper(preg_replace('/\s+/', '', $t('gstin', 20)));
    if (!preg_match('/^\d{2}[A-Z]{5}\d{4}[A-Z][0-9A-Z]Z[0-9A-Z]$/', $gstin) || ($gstin === own_gstin() && $gstin !== '')) $gstin = '';
    $email = $t('email', 150);
    $pin = preg_replace('/\D/', '', $t('pincode', 10));
    $addr = $t('address', 400);
    return $out + ['name' => mb_strtoupper(preg_replace('/^M\/?s\.?\s*/i', '', $t('name', 150))), 'owner' => $t('owner', 100),
        'phone' => $phone('phone'), 'phone2' => $phone('phone2'), 'email' => filter_var($email, FILTER_VALIDATE_EMAIL) ? strtolower($email) : '',
        'gstin' => $gstin, 'address' => trim($addr . (strlen($pin) === 6 ? ' - ' . $pin : ''), ' ,-'), 'pincode' => strlen($pin) === 6 ? $pin : '',
        'state_code' => $gstin !== '' ? substr($gstin, 0, 2) : ''];
}

/** Serial numbers printed on a product label (website: a label photo without a barcode; the app reads the print itself). */
function serial_read(string $jpeg, ?callable $caller = null): array
{
    require_once __DIR__ . '/serials.php';
    $schema = ['type' => 'object', 'properties' => ['serials' => ['type' => 'array', 'items' => ['type' => 'string'],
        'description' => 'Every serial number on the picture, exactly as printed. [] if there is none that can be read for sure.']], 'required' => ['serials'], 'additionalProperties' => false];
    $prompt = 'This is a photo of a product (battery, inverter, spare part …) or its label. Read the serial number of the unit, usually marked "S/N", "Serial No", "Sl. No" or '
            . 'stamped alone. If there are several units, give each one\'s number. Not the model, part number, MRP, batch, dates or the product barcode digits. Copy exactly; never guess a letter or digit.';
    if (serials_imei()) $prompt = 'This is a photo of a mobile phone, its box or label, or its "About phone" screen. Read every IMEI number '
            . '(15 digits, often marked "IMEI", "IMEI1", "IMEI 2"; printed in one run or in groups like "35 209900 176148 1"): give each as 15 digits without spaces. '
            . 'Also give the serial number if one is marked "S/N" or "Serial No". Not the model, MEID, EAN barcode digits, MRP or dates. Copy exactly; never guess a digit.';
    $r = $caller ? $caller($jpeg) : photo_ai_json($jpeg, $schema, $prompt, 'photo_read', 800);
    return array_slice(array_values(array_filter(serials_parse(implode("\n", array_filter((array) ($r['serials'] ?? []), 'is_string'))), fn($s) => preg_match('/\d/', $s) && mb_strlen($s) >= 4)), 0, 30);
}

/** One call to the AI with the photo and this kind's answer format. */
function photo_read_call(string $kind, string $jpeg): array
{
    return photo_ai_json($jpeg, photo_read_schema($kind), photo_read_prompt($kind), 'photo_read');
}

/**
 * A JPEG + a question → the AI's JSON answer in $schema (structured output). Same key, model, monthly limit and usage
 * log as the bill reading; $feature names the use in ai_log. Throws BillExtractError with a message for the person.
 */
function photo_ai_json(string $jpeg, array $schema, string $prompt, string $feature, int $maxTokens = 2000): array
{
    if ($why = ai_blocked_reason()) throw new BillExtractError($why);
    if (!bill_ocr_configured()) throw new BillExtractError('Reading photos is not set up on this shop\'s website (no AI key).');
    $autoload = APP_ROOT . '/vendor/autoload.php';
    if (!is_file($autoload)) throw new BillExtractError('The Anthropic SDK is not installed (run composer install).');
    require_once $autoload;
    $client = new Anthropic\Client(apiKey: ANTHROPIC_API_KEY, requestOptions: ['timeout' => 90, 'maxRetries' => 2]);
    try {
        $msg = $client->beta->messages->create(
            model: BILL_OCR_MODEL,
            maxTokens: $maxTokens,
            outputConfig: ['format' => ['type' => 'json_schema', 'schema' => $schema]],
            messages: [['role' => 'user', 'content' => [
                ['type' => 'image', 'source' => ['type' => 'base64', 'mediaType' => 'image/jpeg', 'data' => base64_encode($jpeg)]],
                ['type' => 'text', 'text' => $prompt],
            ]]],
        );
    } catch (Anthropic\Core\Exceptions\RateLimitException | Anthropic\Core\Exceptions\OverloadedException $e) {
        throw new BillExtractError('The reading service is busy right now. Wait a minute and try again.');
    } catch (Anthropic\Core\Exceptions\APIStatusException $e) {
        error_log($feature . ': Anthropic API status error ' . get_class($e) . ' ' . $e->getCode() . ' ' . substr(preg_replace('/\s+/', ' ', $e->getMessage()), 0, 300));
        if (stripos($e->getMessage(), 'credit balance') !== false) throw new BillExtractError('Reading photos is paused: the AI account has no credit left. Ask the administrator.');
        throw new BillExtractError('The reading service returned an error. Try again, or type the details.');
    } catch (Anthropic\Core\Exceptions\APIException $e) {
        error_log($feature . ': Anthropic error ' . get_class($e));
        throw new BillExtractError('Could not reach the reading service (network problem). Try again, or type the details.');
    }
    ai_log_use($feature, BILL_OCR_MODEL, $msg->usage ?? null);
    if ($msg->stopReason === 'refusal') throw new BillExtractError('The reading service declined this picture. Please type the details.');
    foreach ($msg->content as $block) {
        if ($block->type === 'text' && is_array($data = json_decode($block->text, true))) return $data;
    }
    throw new BillExtractError('The reading service gave an unreadable answer. Try again.');
}

/* ---------------------------------------------------------------------------------------------------------------
 * App 1.33 (Part C): a SALES bill from a photo, and an EXPENSE from a receipt photo. Same key, model, limit and log.
 *   sale_read     a hand-written or printed order list / chit / bill → lines matched to our own products (match_item);
 *                 lines without a sure match come back with up to 3 likely products for the person to pick (or skip).
 *   expense_read  a shop receipt / bill / UPI screenshot → amount, date, paid to, mode, category (from the shop's list).
 * Nothing is saved here: the app fills the New bill / Add expense form, the person checks it and presses Save.
 */

function sale_read_schema(): array
{
    $s = fn(string $d) => ['type' => 'string', 'description' => $d . ' Empty string if it is not on the picture.'];
    $n = fn(string $d) => ['type' => ['number', 'null'], 'description' => $d . ' null if it is not written.'];
    $line = ['type' => 'object', 'properties' => [
        'name'    => ['type' => 'string', 'description' => 'The product as written, in CAPITALS and English letters (write Tamil words in English letters). Keep brand, size, model and vehicle words, e.g. "CLUTCH CABLE SPLENDOR", "CASTROL 20W40 1L".'],
        'part_no' => $s('A part number / code written on this line.'),
        'qty'     => $n('Quantity (number of pieces / litres). 1 if a product is written without a quantity.'),
        'rate'    => $n('Rate per piece in rupees if written on this line (not the line amount).'),
    ], 'required' => ['name', 'part_no', 'qty', 'rate'], 'additionalProperties' => false];
    $props = [
        'readable'       => ['type' => 'boolean', 'description' => 'false if no product lines can be read.'],
        'customer_name'  => $s('The customer / buyer name (a shop or a person) if written, in English letters.'),
        'customer_phone' => $s('The customer\'s phone number, digits only.'),
        'lines'          => ['type' => 'array', 'items' => $line, 'description' => 'Every product line, top to bottom. Skip totals, dates, signatures and crossed-out lines.'],
        'problem'        => $s('If readable is false or a part is unclear: one short sentence why.'),
    ];
    return ['type' => 'object', 'properties' => $props, 'required' => array_keys($props), 'additionalProperties' => false];
}

const SALE_READ_PROMPT = 'This is a photo of an order list or a bill for a SALE at an Indian spare-parts / general shop: a hand-written chit, a page from a note book, '
    . 'a customer\'s WhatsApp list or a printed estimate. Read every product line with its quantity (and the rate only if one is written for that line). '
    . 'Hand writing is often a mix of Tamil and English and uses short forms (e.g. "Splr" = Splendor, "Pls" = Pulsar, "Brk shoe" = brake shoe): '
    . 'write each product in CAPITALS, in English letters, expanding obvious short forms. Copy numbers only when you can read them; never invent lines.';

/** The AI's answer → tidy lines (at most 60) and customer details. */
function sale_read_clean(array $r): array
{
    $t = fn($v, $max = 200) => mb_substr(trim(preg_replace('/\s+/', ' ', (string) ($v ?? ''))), 0, $max);
    $lines = [];
    foreach (array_slice((array) ($r['lines'] ?? []), 0, 60) as $l) {
        $name = mb_strtoupper($t($l['name'] ?? '', 150));
        if ($name === '' || preg_match('/^(TOTAL|GRAND TOTAL|SUB ?TOTAL|NET|AMOUNT)\b/', $name)) continue;
        $q = isset($l['qty']) && is_numeric($l['qty']) ? round((float) $l['qty'], 3) : 1.0;
        $rate = isset($l['rate']) && is_numeric($l['rate']) ? round((float) $l['rate'], 2) : null;
        $lines[] = ['name' => $name, 'part_no' => $t($l['part_no'] ?? '', 60), 'qty' => $q > 0 && $q < 100000 ? $q : 1.0,
                    'rate' => $rate !== null && $rate > 0 && $rate < 10000000 ? $rate : null];
    }
    $ph = preg_replace('/\D/', '', $t($r['customer_phone'] ?? '', 40));
    if (strlen($ph) === 12 && str_starts_with($ph, '91')) $ph = substr($ph, 2);
    return ['readable' => !empty($r['readable']) && $lines, 'problem' => $t($r['problem'] ?? ''), 'lines' => $lines,
            'customer_name' => $t($r['customer_name'] ?? '', 150), 'customer_phone' => strlen($ph) >= 8 && strlen($ph) <= 12 ? $ph : ''];
}

/**
 * Lines read from the photo → our products. A sure match (part number, or name + brand + pack size) is put on the bill;
 * the rest come back as "pending" with up to 3 likely products (score ≥ 0.45) to pick from.
 * $items (tests): the product list to match against instead of the database.
 */
function sale_read_match(array $read, ?array $items = null): array
{
    $matched = []; $pending = [];
    foreach ($read['lines'] as $l) {
        $m = match_item(['pn' => $l['part_no'], 'name' => $l['name']], $items);
        if ($m['selected']) { $matched[] = ['id' => (int) $m['selected'], 'qty' => $l['qty'], 'rate' => $l['rate'], 'read' => $l['name']]; continue; }
        $c = array_values(array_filter($m['candidates'], fn($x) => $x['score'] >= 0.45));
        $pending[] = ['name' => $l['name'] . ($l['part_no'] !== '' ? ' (' . $l['part_no'] . ')' : ''), 'q' => trim($l['part_no'] ?: $l['name']), 'qty' => $l['qty'], 'rate' => $l['rate'],
                      'cands' => array_map(fn($x) => ['id' => $x['id'], 'name' => $x['name'], 'part' => (string) $x['part_number'], 'stock' => $x['stock_qty'] !== null ? (float) $x['stock_qty'] : null],
                                           array_slice($c, 0, 3))];
    }
    return ['lines' => $matched, 'pending' => $pending];
}

/** The customer written on the photo, when it is clear: same phone, or the same name (nearly). Null otherwise. */
function sale_read_customer(array $read): ?array
{
    $w = ['active = 1', party_sql('customer', 'id')];
    if ($read['customer_phone'] !== '') {
        $c = one("SELECT id FROM customers WHERE " . implode(' AND ', $w) . " AND (RIGHT(REPLACE(REPLACE(phone, ' ', ''), '-', ''), 10) = ? OR RIGHT(REPLACE(REPLACE(whatsapp, ' ', ''), '-', ''), 10) = ?) LIMIT 1",
                 [substr($read['customer_phone'], -10), substr($read['customer_phone'], -10)]);
        if ($c) return ['id' => (int) $c['id']];
    }
    $nm = norm_company($read['customer_name']);
    if (mb_strlen($nm) < 3) return null;
    $best = null; $bs = 0.0; $second = 0.0;
    foreach (all("SELECT id, name FROM customers WHERE " . implode(' AND ', $w) . " AND name LIKE ? LIMIT 50", ['%' . explode(' ', $nm)[0] . '%']) as $c) {
        $s = name_similarity($nm, norm_company($c['name']));
        if ($s > $bs) { $second = $bs; $bs = $s; $best = $c; } elseif ($s > $second) $second = $s;
    }
    return $best && $bs >= 0.85 && $bs - $second >= 0.1 ? ['id' => (int) $best['id']] : null;
}

/** Reads a sales order / bill photo. $caller (tests): fn(string $jpeg): array instead of the AI. */
function sale_read(string $jpeg, ?callable $caller = null): array
{
    $raw = $caller ? $caller($jpeg) : photo_ai_json($jpeg, sale_read_schema(), SALE_READ_PROMPT, 'sale_read', 4000);
    return sale_read_clean($raw);
}

function expense_read_schema(array $cats): array
{
    $s = fn(string $d) => ['type' => 'string', 'description' => $d . ' Empty string if it is not on the picture.'];
    $props = [
        'readable' => ['type' => 'boolean', 'description' => 'false if this is not a receipt / bill / payment screenshot, or nothing can be read.'],
        'amount'   => ['type' => ['number', 'null'], 'description' => 'The total amount paid in rupees (grand total / net amount / amount paid), null if not readable.'],
        'date'     => $s('Date of the receipt as YYYY-MM-DD (Indian receipts write day first: 05/12/26 is 2026-12-05).'),
        'paid_to'  => $s('Who was paid: the shop / company / person name (for a UPI screenshot, the name it was paid to).'),
        'mode'     => ['type' => 'string', 'enum' => ['Cash', 'UPI', 'Card', 'Bank Transfer', ''], 'description' => 'How it was paid if shown (UPI for GPay / PhonePe / Paytm screenshots), else empty.'],
        'category' => ['type' => 'string', 'description' => 'The best category for this expense. Use one of these when it fits: ' . implode(', ', $cats) . '. Otherwise a short new one (2 words at most).'],
        'note'     => ['type' => 'string', 'description' => 'What was bought or paid for, a few words (e.g. "Diesel 20 L", "Tea and snacks", "Electricity bill Nov").'],
        'problem'  => $s('If readable is false or something is unclear: one short sentence why.'),
    ];
    return ['type' => 'object', 'properties' => $props, 'required' => array_keys($props), 'additionalProperties' => false];
}

/** Reads a receipt for an expense; $cats = the shop's expense categories. $caller (tests): fn(string $jpeg): array. */
function expense_read(string $jpeg, array $cats, ?callable $caller = null): array
{
    $cats = array_values(array_slice(array_filter(array_map('trim', $cats), 'strlen'), 0, 60));
    $raw = $caller ? $caller($jpeg) : photo_ai_json($jpeg, expense_read_schema($cats), 'This is a photo of a receipt, a bill or a payment screenshot for a shop\'s expense '
        . '(fuel, transport, tea, electricity, rent, repairs, stationery …). Read what was paid. Copy numbers only when you can read them clearly.', 'expense_read', 800);
    $t = fn($k, $max = 150) => mb_substr(trim(preg_replace('/\s+/', ' ', (string) ($raw[$k] ?? ''))), 0, $max);
    $amt = isset($raw['amount']) && is_numeric($raw['amount']) ? round((float) $raw['amount'], 2) : null;
    $date = $t('date', 10);
    $ts = preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) ? strtotime($date) : false;
    $date = $ts && $ts <= time() && $ts > strtotime('-2 years') ? date('Y-m-d', $ts) : '';
    $cat = $t('category', 80);
    foreach ($cats as $c) if (strcasecmp($c, $cat) === 0) $cat = $c;   // the shop's own spelling
    return ['readable' => !empty($raw['readable']) && $amt !== null, 'problem' => $t('problem', 200),
            'amount' => $amt !== null && $amt > 0 && $amt < 100000000 ? $amt : null, 'date' => $date, 'paid_to' => $t('paid_to'),
            'mode' => in_array($raw['mode'] ?? '', ['Cash', 'UPI', 'Card', 'Bank Transfer'], true) ? $raw['mode'] : '',
            'category' => $cat, 'note' => $t('note', 300)];
}
