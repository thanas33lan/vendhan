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
