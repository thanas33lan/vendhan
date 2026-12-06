<?php
/**
 * Voice control (Premium edition — EDITION_FEATURES_OFF 'voice' / 'ai').
 *
 *   Browser (assets/js/voice.js): speech → text with the browser's own speech recognition (Chrome / Edge,
 *   ta-IN or en-IN). Simple commands ("open stock", "back") are done right there, without AI.
 *   Everything else comes here (admin/api/voice.php):
 *     1. voice_interpret()  sentence → one structured command — FREE: the built-in reader (voice_parse_local:
 *                           English / Tanglish / Tamil counter phrases, sound-alike matching). Optional paid AI
 *                           (Claude, via the licence server and the provider's key) only when VOICE_USE_AI is on.
 *     2. voice_resolve()    the command → this shop's own products / customers / figures (matched here, locally)
 *                           → what the page should do: fill a bill, open a page, show and say an answer.
 */
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/ai.php';   // cost log, provider switches

defined('VOICE_AI_MODEL') || define('VOICE_AI_MODEL', 'claude-haiku-5-5');   // short commands: the cheapest model is enough
/** AI calls one licence may make per day through the provider's server (protects the provider's AI bill). */
const VOICE_DAILY_LIMIT = 400;
/** Pages voice can open: key => [path, words people say (English / Tamil)]. */
const VOICE_PAGES = [
    'quick'      => ['admin/invoices/quick.php',       'quick bill, new bill, billing counter, பில், புது பில்'],
    'dashboard'  => ['admin/index.php',                'dashboard, home, முகப்பு'],
    'invoices'   => ['admin/invoices/index.php',       'bills, all bills, sales bills, invoices, பில்கள்'],
    'daybills'   => ['admin/invoices/day_bills.php',   'day bills, day bill'],
    'quotations' => ['admin/quotations/index.php',     'quotations, quotation, estimate, மதிப்பீடு'],
    'items'      => ['admin/items/index.php',          'stock, products, items, parts, சரக்கு, ஸ்டாக், பொருட்கள்'],
    'purchases'  => ['admin/purchases/index.php',      'purchases, purchase, buying, கொள்முதல்'],
    'new_purchase' => ['admin/purchases/edit.php',     'new purchase, purchase entry, புது கொள்முதல்'],
    'returns'    => ['admin/purchases/returns.php',    'purchase returns, returns'],
    'suppliers'  => ['admin/suppliers/index.php',      'suppliers, supplier, விநியோகஸ்தர்'],
    'customers'  => ['admin/customers/index.php',      'customers, customer, வாடிக்கையாளர்'],
    'expenses'   => ['admin/expenses/index.php',       'expenses, expense, செலவு'],
    'reminders'  => ['admin/reminders/index.php',      'reminders, service reminders, நினைவூட்டல்'],
    'reports'    => ['admin/reports/index.php',        'reports, report, business summary, அறிக்கை'],
    'sales_report' => ['admin/reports/sales.php',      'sales report, விற்பனை அறிக்கை'],
    'gst'        => ['admin/reports/gst_month.php',    'gst, gst report, gst monthly'],
    'settings'   => ['admin/settings/index.php',       'settings, அமைப்புகள்'],
];

/* ================================================================ 1. sentence → command (AI) */

/** The JSON shape the AI must answer in (structured outputs). Every field is present; unused ones are null / []. */
function voice_schema(): array
{
    $str = ['type' => ['string', 'null']];
    return [
        'type' => 'object', 'additionalProperties' => false,
        'required' => ['intent', 'page', 'customer', 'items', 'payment', 'discount', 'save', 'question', 'subject', 'search', 'reply'],
        'properties' => [
            'intent'   => ['type' => 'string', 'enum' => ['bill', 'navigate', 'question', 'search', 'unknown'],
                           'description' => 'bill = add products / customer / payment to the bill being made; navigate = open a page; question = ask a figure; search = find a product or customer'],
            'page'     => ['type' => 'string', 'enum' => array_merge(array_keys(VOICE_PAGES), ['none'])],
            'customer' => $str + ['description' => 'customer name or phone as said, for intent bill or a question about one customer'],
            'items'    => ['type' => 'array', 'items' => [
                'type' => 'object', 'additionalProperties' => false, 'required' => ['name', 'qty', 'rate', 'serial'],
                'properties' => [
                    'name'   => ['type' => 'string', 'description' => 'product as said, in English letters (brand, model, size), e.g. "amaron 35ah", "engine oil 1 litre"'],
                    'qty'    => ['type' => 'number'],
                    'rate'   => ['type' => ['number', 'null'], 'description' => 'price per unit only if the user said one'],
                    'serial' => $str,
                ]]],
            'payment'  => ['type' => 'string', 'enum' => ['Cash', 'UPI', 'Card', 'Credit', 'none']],
            'discount' => ['type' => ['number', 'null'], 'description' => 'discount in rupees for the whole bill, if said'],
            'save'     => ['type' => 'boolean', 'description' => 'true only if the user clearly said to save / finish the bill'],
            'question' => ['type' => 'string', 'enum' => ['stock', 'price', 'customer_due', 'supplier_due', 'sales_today', 'sales_month', 'purchases_today', 'none']],
            'subject'  => $str + ['description' => 'the product, customer or supplier a question is about'],
            'search'   => $str + ['description' => 'text to search for (intent search)'],
            'reply'    => ['type' => 'string', 'description' => 'one short sentence confirming what you understood, in the language the user spoke (Tamil or English)'],
        ],
    ];
}

const VOICE_PROMPT = <<<'TXT'
You turn what a shop owner said into ONE command for their billing software. The shop may sell anything — spare parts,
groceries, hardware, electricals, mobiles, textiles — in Tamil Nadu. People speak English, Tamil or a mix ("Tanglish"), and the speech recogniser makes
mistakes — guess the most likely meaning for a shop counter.

- Tamil numbers: onnu/ஒன்னு=1, rendu/ரெண்டு=2, moonu=3, naalu=4, anju=5, aaru=6, ezhu=7, ettu=8, ombodhu=9, pathu=10.
  "half"/"arai" = 0.5. A product said without a quantity has qty 1.
- intent "bill": products being added and/or the customer and/or payment and/or discount for the bill on screen.
  Keep product names short and in English letters as a shopkeeper would type them (brand, model, size).
  Payment words: cash/kaasu → Cash; gpay, phonepe, paytm, upi, scan → UPI; card → Card; credit, kadan, later, account → Credit.
  save = true only for "save", "finish", "bill pannu", "print" said as an order.
- intent "navigate": open a page (use the page list keys).
- intent "question": stock of a product, price of a product, how much a customer owes (customer_due), what we owe a
  supplier (supplier_due: "supplier X balance", "how much do we owe X"), today's or this month's sales, today's purchases.
- intent "search": find a product or customer without adding it.
- Anything else: intent "unknown" and a short polite reply.
- Fields that do not apply: "none" for page / payment / question, null for text and numbers, [] for items, false for save.
Never invent products, prices or customers that were not said.
TXT;

/**
 * Ask the AI model (only on the licence server, with the provider's key). Returns the command array.
 * $for: the copy it is asked for (install_id, company) — kept with the cost in ai_log; [] = this site.
 */
function voice_ai_call(string $text, string $lang, string $page, array $for = []): array
{
    if (!defined('ANTHROPIC_API_KEY') || ANTHROPIC_API_KEY === '') throw new RuntimeException('AI is not set up on the software provider\'s server yet.');
    $autoload = APP_ROOT . '/vendor/autoload.php';
    if (!is_file($autoload)) throw new RuntimeException('The AI library is not installed on the server (composer install).');
    require_once $autoload;
    $client = new Anthropic\Client(apiKey: ANTHROPIC_API_KEY, requestOptions: ['timeout' => 30, 'maxRetries' => 1]);
    try {
        $msg = $client->beta->messages->create(
            // if a safety classifier declines, Anthropic retries on a fallback model — not on Haiku, which has none
            ...(str_contains(VOICE_AI_MODEL, 'haiku') ? [] : ['fallbacks' => 'default', 'betas' => ['server-side-fallback-2026-07-01']]),
            model: VOICE_AI_MODEL,
            maxTokens: 2000,
            outputConfig: [
                'effort' => 'low',   // short commands: answer fast
                'format' => ['type' => 'json_schema', 'schema' => voice_schema()],
            ],
            system: VOICE_PROMPT,
            messages: [['role' => 'user', 'content' => "Screen: $page\nLanguage setting: $lang\nThe user said: \"" . mb_substr($text, 0, 500) . '"']],
        );
    } catch (Anthropic\Core\Exceptions\RateLimitException | Anthropic\Core\Exceptions\OverloadedException $e) {
        throw new RuntimeException('The AI is busy right now — say it again in a moment.');
    } catch (Anthropic\Core\Exceptions\APIStatusException $e) {
        error_log('voice: AI status error ' . get_class($e) . ' ' . $e->getCode());
        throw new RuntimeException('The AI could not answer. Try again, or type it.');
    } catch (Anthropic\Core\Exceptions\APIException $e) {
        error_log('voice: AI connection error ' . get_class($e));
        throw new RuntimeException('Could not reach the AI (network). Try again.');
    }
    ai_log_use('voice', VOICE_AI_MODEL, $msg->usage ?? null, null, $for);
    if ($msg->stopReason === 'refusal') return ['intent' => 'unknown', 'reply' => 'Sorry, I can\'t help with that.'];
    foreach ($msg->content as $block) {
        if ($block->type === 'text' && is_array($j = json_decode($block->text, true))) return $j;
    }
    throw new RuntimeException('The AI gave an unreadable answer. Try again.');
}

/* ================================================================ 1a. sentence → command, FREE (no AI) */
// The built-in command reader: shop-counter phrases in English, Tanglish and Tamil → the same command shape the AI
// would give. Runs on this copy, costs nothing. The paid AI (above) is used only when VOICE_USE_AI is switched on.

defined('VOICE_USE_AI') || define('VOICE_USE_AI', true);   // free reader first, the AI only as backup (provider's choice 2026-12-04)

/** Tamil letters → English letters (rough, for matching names: "அமரான்" → "amaraan"). */
function voice_translit(string $s): string
{
    static $cons = ['க' => 'k', 'ங' => 'ng', 'ச' => 's', 'ஞ' => 'ny', 'ட' => 'd', 'ண' => 'n', 'த' => 'th', 'ந' => 'n', 'ப' => 'p', 'ம' => 'm',
                    'ய' => 'y', 'ர' => 'r', 'ல' => 'l', 'வ' => 'v', 'ழ' => 'zh', 'ள' => 'l', 'ற' => 'r', 'ன' => 'n', 'ஜ' => 'j', 'ஷ' => 'sh',
                    'ஸ' => 's', 'ஹ' => 'h', 'க்ஷ' => 'ksh'];
    static $vow = ['அ' => 'a', 'ஆ' => 'aa', 'இ' => 'i', 'ஈ' => 'ee', 'உ' => 'u', 'ஊ' => 'oo', 'எ' => 'e', 'ஏ' => 'e', 'ஐ' => 'ai', 'ஒ' => 'o', 'ஓ' => 'o', 'ஔ' => 'au'];
    static $sign = ['ா' => 'aa', 'ி' => 'i', 'ீ' => 'ee', 'ு' => 'u', 'ூ' => 'oo', 'ெ' => 'e', 'ே' => 'e', 'ை' => 'ai', 'ொ' => 'o', 'ோ' => 'o', 'ௌ' => 'au', '்' => ''];
    if (!preg_match('/[\x{0B80}-\x{0BFF}]/u', $s)) return $s;
    $out = ''; $chars = preg_split('//u', $s, -1, PREG_SPLIT_NO_EMPTY);
    for ($i = 0, $n = count($chars); $i < $n; $i++) {
        $c = $chars[$i];
        if (isset($cons[$c])) {
            $next = $chars[$i + 1] ?? '';
            if (isset($sign[$next])) { $out .= $cons[$c] . $sign[$next]; $i++; } else $out .= $cons[$c] . 'a';
        } elseif (isset($vow[$c])) $out .= $vow[$c];
        elseif (isset($sign[$c])) $out .= $sign[$c];
        else $out .= $c;
    }
    return $out;
}

/** A word's sound: no vowels, look-alike letters merged ("amaron", "amaran", "amaraan" → "mrn"). */
function voice_sound(string $w): string
{
    $w = strtolower(voice_translit($w));
    $w = strtr($w, ['th' => 't', 'dh' => 't', 'sh' => 's', 'ch' => 's', 'zh' => 'l', 'ph' => 'p', 'bh' => 'p', 'kh' => 'k', 'gh' => 'k', 'ng' => 'n', 'ny' => 'n']);
    $w = strtr($w, ['d' => 't', 'b' => 'p', 'g' => 'k', 'c' => 'k', 'q' => 'k', 'z' => 's', 'j' => 's', 'f' => 'p', 'w' => 'v']);
    $first = $w[0] ?? '';
    $w = preg_replace('/[aeiouyh]+/', '', $w);
    $w = preg_replace('/(.)\1+/', '$1', $w);
    return (ctype_digit($first) ? '' : '') . $w;
}

/** Number words (English, Tanglish, Tamil) → number, or null. */
function voice_number(string $w): ?float
{
    static $nums = [
        'a' => 1, 'an' => 1, 'one' => 1, 'two' => 2, 'three' => 3, 'four' => 4, 'five' => 5, 'six' => 6, 'seven' => 7, 'eight' => 8, 'nine' => 9, 'ten' => 10,
        'eleven' => 11, 'twelve' => 12, 'fifteen' => 15, 'twenty' => 20, 'twenty five' => 25, 'thirty' => 30, 'forty' => 40, 'fifty' => 50, 'hundred' => 100,
        'half' => 0.5, 'dozen' => 12,
        'onnu' => 1, 'onru' => 1, 'oru' => 1, 'oru' => 1, 'rendu' => 2, 'randu' => 2, 'irandu' => 2, 'moonu' => 3, 'munu' => 3, 'moondru' => 3, 'naalu' => 4, 'nalu' => 4,
        'anju' => 5, 'ainthu' => 5, 'aaru' => 6, 'aru' => 6, 'ezhu' => 7, 'elu' => 7, 'ettu' => 8, 'ombodhu' => 9, 'onbathu' => 9, 'pathu' => 10, 'padhu' => 10, 'arai' => 0.5,
        'ஒன்று' => 1, 'ஒன்னு' => 1, 'ஒரு' => 1, 'இரண்டு' => 2, 'ரெண்டு' => 2, 'மூன்று' => 3, 'மூணு' => 3, 'நான்கு' => 4, 'நாலு' => 4, 'ஐந்து' => 5, 'அஞ்சு' => 5,
        'ஆறு' => 6, 'ஏழு' => 7, 'எட்டு' => 8, 'ஒன்பது' => 9, 'பத்து' => 10, 'அரை' => 0.5,
    ];
    $w = mb_strtolower(trim($w));
    if (preg_match('/^\d+(\.\d+)?$/', $w)) return (float) $w;
    return $nums[$w] ?? null;
}

/** Payment said in the sentence (and the sentence without it). */
function voice_take_payment(string &$s): ?string
{
    $map = ['UPI' => 'upi|gpay|g pay|google pay|phonepe|phone pe|paytm|scan|qr|யுபிஐ|ஜிபே|ஜி பே|போன் பே',
            'Card' => 'card|debit card|credit card|கார்டு', 'Credit' => 'credit|on credit|kadan|kadana|account|later|கடன்|கிரெடிட்',
            'Cash' => 'cash|kaasu|kasu|பணம்|கேஷ்|காசு'];
    foreach ($map as $mode => $re) {
        if (preg_match('/(?:^|\s|,)(?:by |in |through |payment |paid )?(' . $re . ')(?:\s*(?:payment|la|il|ல|இல்))?(?=$|\s|,|\.)/iu', $s, $m)) {
            $s = trim(str_replace($m[0], ' ', $s));
            return $mode;
        }
    }
    return null;
}

/**
 * The free reader: sentence → command (same shape as voice_schema()). Recognises page commands, questions,
 * "find …", and bills: "2 amaron 35ah, 1 engine oil for ravi motors, upi, discount 100, save".
 */
function voice_parse_local(string $text, string $lang = 'en-IN'): array
{
    $c = ['intent' => 'unknown', 'page' => 'none', 'customer' => null, 'items' => [], 'payment' => 'none', 'discount' => null,
          'save' => false, 'question' => 'none', 'subject' => null, 'search' => null, 'reply' => ''];
    $s = mb_strtolower(trim(preg_replace('/\s+/u', ' ', $text)));
    $s = str_replace(['₹', 'rs.', 'rupees', 'ரூபாய்'], ' ', $s);
    $s = trim(preg_replace('/[?!]+/u', ' ', $s));
    if ($s === '') return $c;

    // page commands ("open purchases", "stock page", "கொள்முதல் திற")
    $p = trim(preg_replace('/^(please |pls )?(open|go to|goto|show|show me|take me to)\s+/u', '', $s));
    $p = trim(preg_replace('/\s+(page|screen|திற|காட்டு|போ)$/u', '', $p));
    if ($p !== $s || mb_strlen($p) <= 24) {
        foreach (VOICE_PAGES as $key => [, $words]) {
            if (in_array($p, array_map('trim', explode(',', mb_strtolower($words))), true)) return ['intent' => 'navigate', 'page' => $key] + $c;
        }
    }
    // "find / search …"
    if (preg_match('/^(find|search|search for|look for|தேடு)\s+(.+)$/u', $s, $m)) return ['intent' => 'search', 'search' => $m[2]] + $c;

    // questions
    $has = fn(string $re) => (bool) preg_match('/(?:^|\s)(?:' . $re . ')(?:$|\s)/u', $s);
    $strip = fn(string $re) => trim(preg_replace('/\s+/u', ' ', preg_replace('/(?:^|\s)(?:' . $re . ')(?=$|\s)/u', ' ', $s)));
    $q = '(what is|whats|what\'s|how much|how many|tell me|the|of|is|are|for|in|do we have|we have|left|irukku|irukka|evvalavu|ethana|enna|எவ்வளவு|எத்தனை|இருக்கு|இருக்கா|என்ன)';
    if ($has('stock|in stock|kaiyiruppu|கையிருப்பு|ஸ்டாக்') && !$has('open|go to')) {
        return ['intent' => 'question', 'question' => 'stock', 'subject' => $strip('stock|in stock|kaiyiruppu|கையிருப்பு|ஸ்டாக்|' . trim($q, '()'))] + $c;
    }
    if ($has('price|rate|vilai|mrp|விலை|ரேட்')) {
        return ['intent' => 'question', 'question' => 'price', 'subject' => $strip('price|rate|vilai|mrp|விலை|ரேட்|' . trim($q, '()'))] + $c;
    }
    if (($has('supplier|suppliers|sapplier|சப்ளையர்|விநியோகஸ்தர்') && $has('balance|due|dues|owe|outstanding|baaki|baki|pending|பாக்கி|நிலுவை|பேலன்ஸ்'))
        || preg_match('/^how much (?:do |did )?(?:we|i) owe\s/u', $s)) {
        return ['intent' => 'question', 'question' => 'supplier_due',
                'subject' => preg_replace('/(\'s|ku|க்கு|ோட|ுடைய)$/u', '', $strip('supplier|suppliers|sapplier|சப்ளையர்|விநியோகஸ்தர்|balance|due|dues|owe|outstanding|baaki|baki|pending|பாக்கி|நிலுவை|பேலன்ஸ்|how much|do|did|we|i|to|' . trim($q, '()')))] + $c;
    }
    if ($has('balance|due|dues|owes|outstanding|baaki|baki|pending|tharanum|பாக்கி|நிலுவை|பேலன்ஸ்|தரணும்')) {
        return ['intent' => 'question', 'question' => 'customer_due',
                'subject' => preg_replace('/(\'s|ku|க்கு|ோட|ுடைய)$/u', '', $strip('balance|due|dues|owes|outstanding|baaki|baki|pending|tharanum|பாக்கி|நிலுவை|பேலன்ஸ்|தரணும்|' . trim($q, '()')))] + $c;
    }
    if ($has('sales|sale|selling|vikkal|vithurukku|விற்பனை|சேல்ஸ்|vitrpanai')) {
        $month = $has('month|this month|maasam|மாதம்|மாசம்|month la');
        return ['intent' => 'question', 'question' => $month ? 'sales_month' : 'sales_today'] + $c;
    }
    if ($has('purchase|purchases|kolmuthal|கொள்முதல்') && $has('today|inniku|innaikku|இன்று|இன்னிக்கு')) {
        return ['intent' => 'question', 'question' => 'purchases_today'] + $c;
    }

    // a bill
    $bill = $c;
    if (preg_match('/(?:^|\s|,)(save( the)? bill|save it|save|finish|bill pannu|bill podu|சேமி|பில் போடு|பில் பண்ணு)(?=$|\s|,|\.)/u', $s, $m)) {
        $bill['save'] = true; $s = trim(str_replace($m[0], ' ', $s));
    }
    if (preg_match('/(?:discount|less|kazhivu|கழிவு|டிஸ்கவுண்ட்)\s*(?:of\s*)?(\d+(?:\.\d+)?)|(\d+(?:\.\d+)?)\s*(?:rupees\s*)?(?:discount|less|kazhivu|கழிவு|டிஸ்கவுண்ட்)/u', $s, $m)) {
        $bill['discount'] = (float) ($m[1] !== '' ? $m[1] : $m[2]); $s = trim(str_replace($m[0], ' ', $s));
    }
    if ($pay = voice_take_payment($s)) $bill['payment'] = $pay;
    // customer: "for ravi motors", "to ravi", "customer ravi", "ravi motors ku", "ரவிக்கு"
    if (preg_match('/(?:^|\s|,)(?:for|to|customer|kudu|kodu)\s+([^,]+?)(?=$|,|\s+and\s)/u', $s, $m)) {
        $bill['customer'] = trim($m[1]); $s = trim(str_replace($m[0], ' ', $s));
    } elseif (preg_match('/(?:^|,|\s)([^\s,]+(?:\s+[^\s,]+)?)\s*(?:ku|kku|க்கு)(?=$|\s|,)/u', $s, $m)) {
        $bill['customer'] = trim($m[1]); $s = trim(str_replace($m[0], ' ', $s));
    }
    // products: split on commas / "and" / "um" / "plus" / "matrum"
    foreach (preg_split('/\s*(?:,|;|\band\b|\bplus\b|\bmatrum\b|மற்றும்|\bum\b)\s*/u', $s) as $seg) {
        $seg = trim($seg, " .\t");
        if ($seg === '') continue;
        $words = preg_split('/\s+/u', $seg);
        $qty = 1.0; $rate = null;
        // "at 3000" / "rate 3000" / "@ 3000"
        if (preg_match('/(?:@|at|rate)\s*(\d+(?:\.\d+)?)/u', $seg, $m)) { $rate = (float) $m[1]; $seg = trim(str_replace($m[0], ' ', $seg)); $words = preg_split('/\s+/u', $seg); }
        // quantity: a number first ("2 amaron …", "rendu battery"), or "… x 2" / "… 2 nos" at the end
        if (count($words) > 1 && ($n = voice_number($words[0])) !== null) { $qty = $n; array_shift($words); }
        elseif (count($words) > 2 && preg_match('/^(x|into|qty|nos|pcs|piece|pieces)$/', $words[count($words) - 2]) && ($n = voice_number(end($words))) !== null) { $qty = $n; array_splice($words, -2); }
        elseif (count($words) > 1 && preg_match('/^(nos|pcs|pieces|piece|number|ennam|எண்ணம்)$/u', end($words)) && ($n = voice_number($words[count($words) - 2])) !== null) { $qty = $n; array_splice($words, -2); }
        $name = trim(implode(' ', $words));
        if ($name === '' || $qty <= 0) continue;
        $bill['items'][] = ['name' => $name, 'qty' => $qty, 'rate' => $rate, 'serial' => null];
    }
    if ($bill['items'] || $bill['customer'] || $bill['payment'] !== 'none' || $bill['discount'] !== null || $bill['save']) return ['intent' => 'bill'] + $bill;
    return $c;
}

/** Server: count one AI call for a licence (0 = the server itself); false when today's limit is used up. */
function voice_usage_take(int $keyId): bool
{
    try {
        q("INSERT INTO ai_usage (key_id, day, calls) VALUES (?, ?, 1) ON DUPLICATE KEY UPDATE calls = calls + 1", [$keyId, today()]);
        return (int) scalar("SELECT calls FROM ai_usage WHERE key_id = ? AND day = ?", [$keyId, today()]) <= VOICE_DAILY_LIMIT;
    } catch (PDOException $e) {
        return true;   // table not there yet (V033): do not block
    }
}

/** Sentence → command. On a customer copy through the licence server; on the server directly. */
function voice_interpret(string $text, string $lang, string $page): array
{
    // the free built-in reader first — no cost, no internet service
    $c = voice_parse_local($text, $lang);
    if ($c['intent'] !== 'unknown' || !VOICE_USE_AI) return $c;
    // optional paid AI (switched off unless VOICE_USE_AI is set): only for sentences the free reader did not understand
    if (ai_blocked_reason() !== null) return $c;   // the provider switched the AI off: the free reader's answer stands
    if (licence_is_server()) {
        if (!voice_usage_take(0)) throw new RuntimeException('Today\'s voice limit is used up.');
        return voice_ai_call($text, $lang, $page);
    }
    $u = support_api_url();
    if ($u === '') return $c;
    $r = licence_server_call($u, ['action' => 'ai_voice', 'text' => mb_substr($text, 0, 500), 'lang' => $lang, 'page' => $page] + support_auth_fields(), 35);
    return !empty($r['ok']) && is_array($r['command'] ?? null) ? $r['command'] : $c;
}

/** Server answer to action=ai_voice: only an active Premium licence (key + install id) may use the provider's AI. */
function voice_server_answer(array $req): array
{
    $k = licence_server_key_of($req);
    if (!$k || $k['edition'] !== 'premium') return ['ok' => false, 'error' => 'Voice control comes with the Premium edition.'];
    if ($k['status'] === 'revoked') return ['ok' => false, 'error' => 'The licence of this copy is cancelled.'];
    if (ai_server_off_for((string) $req['install_id']))
        return ['ok' => false, 'error' => 'AI is switched off for this shop by the software provider.'];
    if (!voice_usage_take((int) $k['id'])) return ['ok' => false, 'error' => 'Today\'s voice limit is used up — it starts again tomorrow.'];
    try {
        return ['ok' => true, 'command' => voice_ai_call((string) ($req['text'] ?? ''), (string) ($req['lang'] ?? 'en-IN'), (string) ($req['page'] ?? ''),
                                                         ['install_id' => (string) $req['install_id'], 'company' => (string) ($k['used_company'] ?: ($req['company'] ?? ''))])];
    } catch (RuntimeException $e) {
        return ['ok' => false, 'error' => $e->getMessage()];
    }
}

/* ================================================================ 2. command → this shop's data */

/** Best product for what was said: every word must match name / part no. / brand …; the closest name wins. */
function voice_find_item(string $said): ?array
{
    $said = trim(preg_replace('/\s+/u', ' ', voice_translit($said)));   // Tamil letters → English letters
    if ($said === '') return null;
    $cols = "id, part_number, mfr_part_no, barcode, name, brand, category, hsn_code, unit, gst_rate, price_includes_gst,
             sale_price, dealer_price, mrp, purchase_price, stock_qty, " . (serials_ready() ? 'has_serial' : '0 AS has_serial');
    // exact code first (part no. / supplier part no. / barcode / a serial number in stock)
    $exact = one("SELECT $cols FROM items WHERE active = 1 AND (part_number = ? OR mfr_part_no = ? OR barcode = ?) LIMIT 1", [$said, $said, $said]);
    if ($exact) return $exact;
    $words = array_values(array_filter(preg_split('/[\s\-\/]+/', mb_strtolower($said)), fn($w) => mb_strlen($w) >= 2 && !in_array($w, ['of', 'the', 'and'], true)));
    if (!$words) return null;
    // all words, then fewer words (the recogniser adds or mishears some)
    for ($need = count($words); $need >= max(1, (int) ceil(count($words) / 2)); $need--) {
        $w = []; $p = [];
        foreach ($words as $i => $word) {
            $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $word) . '%';
            $w[] = "(CASE WHEN CONCAT_WS(' ', name, part_number, mfr_part_no, brand, category) LIKE :w$i THEN 1 ELSE 0 END)";
            $p["w$i"] = $like;
        }
        $rows = all("SELECT $cols, (" . implode(' + ', $w) . ") AS hits FROM items WHERE active = 1 HAVING hits >= $need ORDER BY hits DESC, stock_qty > 0 DESC, CHAR_LENGTH(name) LIMIT 5", $p);
        if ($rows) { unset($rows[0]['hits']); return $rows[0]; }
    }
    // nothing by spelling: match by sound ("amaran" / "அமரான்" → Amaron)
    $id = voice_sound_match($words, all("SELECT id, CONCAT_WS(' ', name, brand, part_number) AS t FROM items WHERE active = 1"));
    return $id ? one("SELECT $cols FROM items WHERE id = ?", [$id]) : null;
}

/**
 * Best row by sound: each spoken word scores when a word of the row sounds the same (voice_sound) or nearly
 * (one letter apart); numbers must match exactly. $rows: [id, t (text)]. Returns the id or null.
 */
function voice_sound_match(array $words, array $rows): ?int
{
    $spoken = [];
    foreach ($words as $w) { $snd = ctype_digit($w) ? $w : voice_sound($w); if ($snd !== '') $spoken[] = $snd; }
    if (!$spoken) return null;
    $best = null; $bestScore = 0.0;
    foreach ($rows as $r) {
        $mine = [];
        foreach (preg_split('/[\s\-\/()]+/u', mb_strtolower((string) $r['t'])) as $w) {
            if ($w === '') continue;
            $mine[] = ctype_digit($w) ? $w : voice_sound($w);
            if (preg_match('/^(\d+)([a-z]+)$/', $w, $m)) { $mine[] = $m[1]; $mine[] = voice_sound($m[2]); }   // "35ah" → 35, h
        }
        $score = 0.0;
        foreach ($spoken as $sp) {
            foreach ($mine as $m) {
                if ($sp === $m) { $score += 1; break; }
                if (!ctype_digit($sp) && strlen($sp) >= 3 && levenshtein($sp, $m) === 1) { $score += 0.6; break; }
            }
        }
        if ($score > $bestScore) { $bestScore = $score; $best = (int) $r['id']; }
    }
    // most of what was said must match (app 1.19): one sound-alike word out of two turned chatter into a product
    return $bestScore >= max(1, ceil(count($spoken) * 0.6)) ? $best : null;
}

/** Customer for what was said: phone digits, else the closest name. */
function voice_find_customer(string $said): ?array
{
    $said = trim(voice_translit($said));
    if ($said === '') return null;
    $digits = preg_replace('/\D/', '', $said);
    if (strlen($digits) >= 6) {
        $c = one("SELECT id, name FROM customers WHERE active = 1 AND " . party_sql('customer', 'id') . " AND (REPLACE(phone, ' ', '') LIKE ? OR REPLACE(whatsapp, ' ', '') LIKE ?) LIMIT 1", ['%' . $digits, '%' . $digits]);
        if ($c) return $c;
    }
    $c = one("SELECT id, name FROM customers WHERE active = 1 AND " . party_sql('customer', 'id') . " AND name = ? LIMIT 1", [$said]);
    if ($c) return $c;
    $words = array_values(array_filter(preg_split('/\s+/', mb_strtolower($said)), fn($w) => mb_strlen($w) >= 2));
    if (!$words) return null;
    $w = []; $p = [];
    foreach ($words as $i => $word) { $w[] = "(CASE WHEN name LIKE :w$i THEN 1 ELSE 0 END)"; $p["w$i"] = '%' . $word . '%'; }
    $c = one("SELECT id, name, (" . implode(' + ', $w) . ") AS hits FROM customers WHERE active = 1 AND " . party_sql('customer', 'id') . " HAVING hits >= " . max(1, (int) ceil(count($words) / 2)) . " ORDER BY hits DESC, CHAR_LENGTH(name) LIMIT 1", $p);
    if ($c) return $c;
    $id = voice_sound_match($words, all("SELECT id, name AS t FROM customers WHERE active = 1 AND " . party_sql('customer', 'id')));   // by sound: "ravi mottars" → Ravi Motors
    return $id ? one("SELECT id, name FROM customers WHERE id = ?", [$id]) : null;
}

/**
 * The command → what the page does: ['do' => 'bill'|'go'|'answer'|'search'|'none', 'say' => text, …].
 * $ta: answer in Tamil.
 */
function voice_resolve(array $c, bool $ta): array
{
    foreach (['page', 'payment', 'question'] as $f) if (($c[$f] ?? null) === 'none') $c[$f] = null;   // "none" = not said
    $intent = (string) ($c['intent'] ?? 'unknown');
    $reply = trim((string) ($c['reply'] ?? ''));
    $rs = fn($n) => '₹' . number_format((float) $n, 2);
    if ($intent === 'navigate' && isset(VOICE_PAGES[$c['page'] ?? ''])) {
        return ['do' => 'go', 'url' => url(VOICE_PAGES[$c['page']][0]), 'say' => $reply ?: 'Opening.'];
    }
    if ($intent === 'search') {
        return ['do' => 'search', 'text' => (string) ($c['search'] ?? $c['subject'] ?? ''), 'say' => $reply];
    }
    if ($intent === 'bill') {
        $lines = []; $missing = [];
        foreach ((array) ($c['items'] ?? []) as $it) {
            $r = voice_find_item((string) ($it['name'] ?? ''));
            if (!$r) { $missing[] = (string) ($it['name'] ?? ''); continue; }
            $lines[] = ['item' => $r, 'qty' => max(0.001, (float) ($it['qty'] ?? 1)), 'rate' => isset($it['rate']) && $it['rate'] !== null ? (float) $it['rate'] : null,
                        'serial' => (string) ($it['serial'] ?? ''), 'heard' => (string) ($it['name'] ?? '')];
        }
        $cust = !empty($c['customer']) ? voice_find_customer((string) $c['customer']) : null;
        $say = [];
        foreach ($lines as $l) $say[] = qty_fmt($l['qty']) . ' × ' . $l['item']['name'];
        if ($cust) $say[] = ($ta ? 'வாடிக்கையாளர் ' : 'customer ') . $cust['name'];
        elseif (!empty($c['customer'])) $missing[] = ($ta ? 'வாடிக்கையாளர் ' : 'customer ') . $c['customer'];
        if (!empty($c['payment'])) $say[] = $c['payment'];
        $text = ($say ? ($ta ? 'சேர்த்தேன்: ' : 'Added: ') . implode(', ', $say) . '.' : '')
              . ($missing ? ' ' . ($ta ? 'கிடைக்கவில்லை: ' : 'Not found: ') . implode(', ', $missing) . '.' : '');
        if (!$lines && !$cust && empty($c['payment']) && ($c['discount'] ?? null) === null && empty($c['save'])) {   // nothing usable: not a bill
            return ['do' => 'none', 'miss' => true, 'say' => ($ta ? 'புரியவில்லை' : 'Sorry, I did not understand') . ($missing ? ' — ' . ($ta ? 'பொருள் கிடைக்கவில்லை: ' : 'no product called ') . '"' . implode(', ', $missing) . '"' : '') . '.'];
        }
        return ['do' => 'bill', 'lines' => $lines, 'customer' => $cust, 'payment' => $c['payment'] ?? null,
                'discount' => $c['discount'] ?? null, 'save' => !empty($c['save']), 'missing' => $missing,
                'say' => trim($text) ?: ($reply ?: ($ta ? 'புரியவில்லை, மீண்டும் சொல்லுங்கள்.' : 'I did not catch a product. Please say it again.'))];
    }
    if ($intent === 'question') {
        $q = (string) ($c['question'] ?? '');
        $subj = (string) ($c['subject'] ?? $c['customer'] ?? '');
        if ($q === 'stock' || $q === 'price') {
            $r = voice_find_item($subj);
            if (!$r) return ['do' => 'answer', 'miss' => true, 'say' => ($ta ? 'பொருள் கிடைக்கவில்லை: ' : 'No product found for ') . $subj];
            $incl = fn($p) => (float) $p * (1 + (float) $r['gst_rate'] / 100);
            $say = $q === 'stock'
                ? $r['name'] . ($ta ? ': கையிருப்பு ' : ': ') . qty_fmt((float) $r['stock_qty']) . ' ' . ($r['unit'] ?: '') . ($ta ? '' : ' in stock')
                : $r['name'] . ($ta ? ': விலை ' : ': retail ') . $rs($incl($r['sale_price'])) . ((float) $r['dealer_price'] > 0 ? ($ta ? ', டீலர் ' : ', dealer ') . $rs($incl($r['dealer_price'])) : '') . ($ta ? ' (GST உடன்)' : ' including GST');
            return ['do' => 'answer', 'say' => $say, 'item' => $r];
        }
        if ($q === 'customer_due') {
            $cu = voice_find_customer($subj);
            if (!$cu && ($su = voice_find_supplier($subj))) return voice_supplier_due($su, $ta);   // "Sri Traders balance" — a supplier
            if (!$cu) return ['do' => 'answer', 'miss' => true, 'say' => ($ta ? 'வாடிக்கையாளர் கிடைக்கவில்லை: ' : 'No customer found for ') . $subj];
            $bal = customer_balance((int) $cu['id']);
            return ['do' => 'answer', 'url' => url('admin/customers/view.php?id=' . $cu['id']), 'customer_id' => (int) $cu['id'],
                    'say' => $cu['name'] . ($bal > 0.005 ? ($ta ? ' தர வேண்டியது ' : ' owes ') . $rs($bal) : ($ta ? ' — பாக்கி இல்லை' : ' has nothing due') . ($bal < -0.005 ? ($ta ? ' (முன்பணம் ' : ' (advance ') . $rs(-$bal) . ')' : ''))];
        }
        if ($q === 'supplier_due') {
            $su = voice_find_supplier($subj);
            if (!$su) return ['do' => 'answer', 'miss' => true, 'say' => ($ta ? 'சப்ளையர் கிடைக்கவில்லை: ' : 'No supplier found for ') . $subj];
            return voice_supplier_due($su, $ta);
        }
        if ($q === 'sales_today' || $q === 'sales_month') {
            $from = $q === 'sales_today' ? today() : date('Y-m-01');
            $s = one("SELECT COUNT(*) n, COALESCE(SUM(total), 0) t FROM invoices WHERE invoice_date BETWEEN ? AND ?", [$from, today()]);
            return ['do' => 'answer', 'say' => ($q === 'sales_today' ? ($ta ? 'இன்றைய விற்பனை ' : "Today's sales ") : ($ta ? 'இந்த மாத விற்பனை ' : "This month's sales "))
                    . $rs($s['t']) . ($ta ? ', ' . (int) $s['n'] . ' பில்கள்' : ' from ' . (int) $s['n'] . ' bill' . ((int) $s['n'] === 1 ? '' : 's'))];
        }
        if ($q === 'purchases_today') {
            $s = one("SELECT COUNT(*) n, COALESCE(SUM(total), 0) t FROM purchases WHERE bill_date = ?", [today()]);
            return ['do' => 'answer', 'say' => ($ta ? 'இன்றைய கொள்முதல் ' : "Today's purchases ") . $rs($s['t']) . ($ta ? ', ' . (int) $s['n'] . ' பில்கள்' : ' (' . (int) $s['n'] . ')')];
        }
    }
    return ['do' => 'none', 'miss' => true, 'say' => $reply ?: ($ta ? 'மன்னிக்கவும், புரியவில்லை. மீண்டும் சொல்லுங்கள்.' : 'Sorry, I did not understand. Please say it again.')];
}

/** What we owe a supplier, as a voice answer. */
function voice_supplier_due(array $su, bool $ta): array
{
    $bal = supplier_balance((int) $su['id']);
    $rs = fn($n) => '₹' . number_format((float) $n, 2);
    return ['do' => 'answer', 'supplier_id' => (int) $su['id'], 'url' => url('admin/suppliers/view.php?id=' . (int) $su['id']),
            'say' => $su['name'] . ($bal > 0.005 ? ($ta ? ' — நாம் தர வேண்டியது ' : ': we owe ') . $rs($bal)
                                                 : ($ta ? ' — பாக்கி இல்லை' : ': nothing due') . ($bal < -0.005 ? ($ta ? ' (முன்பணம் ' : ' (advance ') . $rs(-$bal) . ')' : ''))];
}

/** Supplier for what was said: phone digits, else the closest name (same rules as voice_find_customer). */
function voice_find_supplier(string $said): ?array
{
    $said = trim(voice_translit($said));
    if ($said === '') return null;
    $scope = party_sql('supplier', 'id');
    $digits = preg_replace('/\D/', '', $said);
    if (strlen($digits) >= 6) {
        $s = one("SELECT id, name FROM suppliers WHERE active = 1 AND $scope AND REPLACE(phone, ' ', '') LIKE ? LIMIT 1", ['%' . $digits]);
        if ($s) return $s;
    }
    $s = one("SELECT id, name FROM suppliers WHERE active = 1 AND $scope AND name = ? LIMIT 1", [$said]);
    if ($s) return $s;
    $words = array_values(array_filter(preg_split('/\s+/', mb_strtolower($said)), fn($w) => mb_strlen($w) >= 2));
    if (!$words) return null;
    $w = []; $p = [];
    foreach ($words as $i => $word) { $w[] = "(CASE WHEN name LIKE :w$i THEN 1 ELSE 0 END)"; $p["w$i"] = '%' . $word . '%'; }
    $s = one("SELECT id, name, (" . implode(' + ', $w) . ") AS hits FROM suppliers WHERE active = 1 AND $scope HAVING hits >= " . max(1, (int) ceil(count($words) / 2)) . " ORDER BY hits DESC, CHAR_LENGTH(name) LIMIT 1", $p);
    if ($s) return $s;
    $id = voice_sound_match($words, all("SELECT id, name AS t FROM suppliers WHERE active = 1 AND $scope"));
    return $id ? one("SELECT id, name FROM suppliers WHERE id = ?", [$id]) : null;
}

/**
 * Practice examples for the voice tutorial (app 1.19): this shop's own products, customers and suppliers, picked at
 * random, each with the shortest way to say it that the reader still matches back to the same one.
 * ['items' => [[id, name, say]], 'customers' => [...], 'suppliers' => [...]] — a few of each (fewer when the shop has fewer).
 */
function voice_practice_examples(int $each = 4): array
{
    $short = function (string $name, callable $find, int $id): ?string {
        $words = array_values(array_filter(preg_split('/\s+/u', trim(preg_replace('/[^\p{L}\p{N}\s]+/u', ' ', $name))), 'strlen'));
        for ($n = 1; $n <= min(4, count($words)); $n++) {
            $say = implode(' ', array_slice($words, 0, $n));
            if (mb_strlen($say) < 3 || preg_match('/^\d+$/', $say)) continue;
            $hit = $find($say);
            if ($hit && (int) $hit['id'] === $id) return $say;
        }
        return null;
    };
    $pick = function (array $rows, callable $find) use ($short, $each): array {
        $out = [];
        foreach ($rows as $r) {
            if (count($out) >= $each) break;
            $say = $short((string) $r['name'], $find, (int) $r['id']);
            if ($say !== null) $out[] = ['id' => (int) $r['id'], 'name' => (string) $r['name'], 'say' => $say];
        }
        return $out;
    };
    return [
        'items'     => $pick(all("SELECT id, name FROM items WHERE active = 1 AND CHAR_LENGTH(name) BETWEEN 3 AND 60 ORDER BY stock_qty > 0 DESC, RAND() LIMIT 25"), 'voice_find_item'),
        'customers' => $pick(all("SELECT id, name FROM customers WHERE active = 1 AND " . party_sql('customer', 'id') . " AND CHAR_LENGTH(name) BETWEEN 3 AND 40 AND name NOT LIKE '%walk%' ORDER BY RAND() LIMIT 25"), 'voice_find_customer'),
        'suppliers' => $pick(all("SELECT id, name FROM suppliers WHERE active = 1 AND " . party_sql('supplier', 'id') . " AND CHAR_LENGTH(name) BETWEEN 3 AND 40 ORDER BY RAND() LIMIT 25"), 'voice_find_supplier'),
    ];
}

/* ================================================================ 3. the app's screen decides (app 1.28) */

/** App screens (route names) → what voice looks for there. Other screens (Home, Reminders, …) look for everything. */
const VOICE_SCREEN_SCOPE = ['purchases' => 'supplier', 'supplier' => 'supplier', 'buy' => 'supplier', 'buyedit' => 'supplier', 'purchase' => 'supplier',
    'customers' => 'customer', 'customer' => 'customer', 'stock' => 'item', 'bills' => 'bill', 'bill' => 'bill', 'billview' => 'bill'];
/** Where a request belongs when it is not for this screen: VOICE_PAGES key + its name for the question. */
const VOICE_ELSEWHERE = ['item' => ['items', 'Stock', 'ஸ்டாக்'], 'customer' => ['customers', 'Customers', 'வாடிக்கையாளர்'],
    'supplier' => ['suppliers', 'Purchases', 'கொள்முதல்'], 'bill' => ['quick', 'Billing', 'பில்']];

/**
 * voice_resolve() for the app's current screen: on Suppliers a name is a supplier, on Customers a customer, on Stock a
 * product; something for another screen is answered with do=elsewhere ("That is in Stock — shall I open Stock?"),
 * and the app asks before going there. Home and other screens: everything, as before.
 */
function voice_resolve_screen(array $c, bool $ta, string $screen, string $text): array
{
    $scope = VOICE_SCREEN_SCOPE[$screen] ?? 'any';
    $intent = (string) ($c['intent'] ?? 'unknown');
    $q = (string) ($c['question'] ?? 'none');
    if ($scope === 'any' || $intent === 'navigate' || in_array($q, ['sales_today', 'sales_month', 'purchases_today'], true)) return voice_resolve($c, $ta);
    $away = function (string $where) use ($ta): array {
        [$page, $en, $tam] = VOICE_ELSEWHERE[$where];
        return ['do' => 'elsewhere', 'page' => $page, 'say' => $ta ? "அது $tam பக்கத்தில் உள்ளது. $tam திறக்கவா?" : "That is in $en. Shall I open $en?"];
    };
    // a bare name ("VMT", "Ravi motors"): what the reader took for a product with no quantity, or a search
    $plain = trim(preg_replace('/^(open|show|find|search|search for|go to)\s+/iu', '', mb_strtolower(trim($text))));
    $bare = $intent === 'search' || $intent === 'unknown'
        || ($intent === 'bill' && count((array) ($c['items'] ?? [])) <= 1 && empty($c['customer']) && empty($c['payment']) && ($c['discount'] ?? null) === null
            && empty($c['save']) && (float) (($c['items'][0]['qty'] ?? 1)) === 1.0 && !preg_match('/\d/u', $plain));
    $name = $intent === 'search' ? (string) ($c['search'] ?? $plain) : $plain;
    $rs = fn($n) => '₹' . number_format((float) $n, 2);

    if ($scope === 'supplier') {
        if ($q === 'supplier_due' || $q === 'customer_due') {
            $su = voice_find_supplier((string) ($c['subject'] ?? ''));
            if ($su) return voice_supplier_due($su, $ta);
            return $q === 'customer_due' && voice_find_customer((string) ($c['subject'] ?? '')) ? $away('customer')
                 : ['do' => 'answer', 'miss' => true, 'say' => ($ta ? 'சப்ளையர் கிடைக்கவில்லை: ' : 'No supplier found for ') . ($c['subject'] ?? '')];
        }
        if ($q === 'stock' || $q === 'price') return $away('item');
        if ($bare && $name !== '' && ($su = voice_find_supplier($name))) return ['do' => 'open', 'supplier_id' => (int) $su['id']] + voice_supplier_due($su, $ta);
        if ($intent === 'bill' && !$bare) return $away('bill');
        if ($bare && $name !== '' && voice_find_customer($name)) return $away('customer');
        return ['do' => 'none', 'miss' => true, 'say' => $ta ? "சப்ளையர் கிடைக்கவில்லை: $name" : "No supplier called \"$name\". Say the supplier's name."];
    }
    if ($scope === 'customer') {
        if ($q === 'customer_due') return voice_resolve($c, $ta);
        if ($q === 'supplier_due') return $away('supplier');
        if ($q === 'stock' || $q === 'price') return $away('item');
        if ($bare && $name !== '' && ($cu = voice_find_customer($name))) {
            $bal = customer_balance((int) $cu['id']);
            return ['do' => 'open', 'customer_id' => (int) $cu['id'], 'say' => $cu['name'] . ($bal > 0.005 ? ($ta ? ' தர வேண்டியது ' : ' owes ') . $rs($bal) : ($ta ? ' — பாக்கி இல்லை' : ' has nothing due'))];
        }
        if ($intent === 'bill' && !$bare) return $away('bill');
        if ($bare && $name !== '' && voice_find_supplier($name)) return $away('supplier');
        return ['do' => 'none', 'miss' => true, 'say' => $ta ? "வாடிக்கையாளர் கிடைக்கவில்லை: $name" : "No customer called \"$name\". Say the customer's name or phone."];
    }
    if ($scope === 'item') {
        if ($q === 'stock' || $q === 'price') return voice_resolve($c, $ta);
        if ($q === 'customer_due') return $away('customer');
        if ($q === 'supplier_due') return $away('supplier');
        if ($bare && $name !== '' && ($it = voice_find_item($name))) {
            $r = voice_resolve(['intent' => 'question', 'question' => 'stock', 'subject' => $name], $ta);
            return ['do' => 'open', 'item_id' => (int) $it['id'], 'search' => (string) $it['name']] + $r;
        }
        if ($intent === 'bill' && !$bare) return $away('bill');
        return ['do' => 'none', 'miss' => true, 'say' => $ta ? "பொருள் கிடைக்கவில்லை: $name" : "No product called \"$name\" in stock."];
    }
    // Billing: bills, customers, stock and prices; what we owe suppliers belongs to Purchases
    if ($q === 'supplier_due') return $away('supplier');
    return voice_resolve($c, $ta);
}
