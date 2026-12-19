<?php
/**
 * World languages (2026-12-08): the website, the admin, the Billora app and what is sent to customers (bills, receipts,
 * statements, WhatsApp messages) in any language of WORLD_LANGS — not only English and Tamil.
 *
 *  Which languages a shop uses   setting langs_on = JSON list of codes (English is always there). Not set = ['ta'] (as before).
 *  Words of a language           one dictionary, English text => that language (includes/lang.php lang_dict):
 *                                  1. Tamil only: lang/ta.txt, written by hand (wins over everything but the shop's own words)
 *                                  2. the language pack: lang/packs/<code>.json, made by the AI from lang_source_phrases()
 *                                     (every text of the website, the admin, the app and the bills) — shared by every shop
 *                                     on this server; English stays where a text is not in the pack yet
 *                                  3. the shop's own words (Settings → Language), setting lang_custom_<code> — win over all
 *  Making a pack                 Settings → Language → Add a language: lang_pack_step() translates the next batch of texts
 *                                that are not in the pack yet; the page / app calls it again until all are done.
 *                                With an Anthropic key on this copy it translates here; otherwise the software provider's
 *                                server makes the pack (licence_api.php action=lang_build) and this copy downloads it (lang_pack).
 *  Texts of the app              lang/app.txt — made by tools/lang_app_phrases.php from mobile/www/app.js and the app API's messages.
 */

/** code => [English name, own name, writing direction]. The own name is what the language switch shows. */
const WORLD_LANGS = [
    'en' => ['English', 'English', 'ltr'],
    // India
    'ta' => ['Tamil', 'தமிழ்', 'ltr'], 'hi' => ['Hindi', 'हिन्दी', 'ltr'], 'te' => ['Telugu', 'తెలుగు', 'ltr'], 'kn' => ['Kannada', 'ಕನ್ನಡ', 'ltr'],
    'ml' => ['Malayalam', 'മലയാളം', 'ltr'], 'mr' => ['Marathi', 'मराठी', 'ltr'], 'bn' => ['Bengali', 'বাংলা', 'ltr'], 'gu' => ['Gujarati', 'ગુજરાતી', 'ltr'],
    'pa' => ['Punjabi', 'ਪੰਜਾਬੀ', 'ltr'], 'or' => ['Odia', 'ଓଡ଼ିଆ', 'ltr'], 'as' => ['Assamese', 'অসমীয়া', 'ltr'], 'ur' => ['Urdu', 'اردو', 'rtl'],
    'ne' => ['Nepali', 'नेपाली', 'ltr'], 'si' => ['Sinhala', 'සිංහල', 'ltr'], 'kok' => ['Konkani', 'कोंकणी', 'ltr'],
    // Asia
    'zh' => ['Chinese (Simplified)', '简体中文', 'ltr'], 'zh-TW' => ['Chinese (Traditional)', '繁體中文', 'ltr'], 'ja' => ['Japanese', '日本語', 'ltr'],
    'ko' => ['Korean', '한국어', 'ltr'], 'th' => ['Thai', 'ไทย', 'ltr'], 'vi' => ['Vietnamese', 'Tiếng Việt', 'ltr'], 'id' => ['Indonesian', 'Bahasa Indonesia', 'ltr'],
    'ms' => ['Malay', 'Bahasa Melayu', 'ltr'], 'fil' => ['Filipino', 'Filipino', 'ltr'], 'km' => ['Khmer', 'ខ្មែរ', 'ltr'], 'lo' => ['Lao', 'ລາວ', 'ltr'],
    'my' => ['Burmese', 'မြန်မာ', 'ltr'], 'mn' => ['Mongolian', 'Монгол', 'ltr'], 'kk' => ['Kazakh', 'Қазақ', 'ltr'], 'uz' => ['Uzbek', 'Oʻzbek', 'ltr'],
    'ky' => ['Kyrgyz', 'Кыргызча', 'ltr'], 'tg' => ['Tajik', 'Тоҷикӣ', 'ltr'],
    // Middle East
    'ar' => ['Arabic', 'العربية', 'rtl'], 'fa' => ['Persian', 'فارسی', 'rtl'], 'he' => ['Hebrew', 'עברית', 'rtl'], 'tr' => ['Turkish', 'Türkçe', 'ltr'],
    'ps' => ['Pashto', 'پښتو', 'rtl'], 'ku' => ['Kurdish', 'Kurdî', 'ltr'], 'az' => ['Azerbaijani', 'Azərbaycan', 'ltr'], 'hy' => ['Armenian', 'Հայերեն', 'ltr'],
    'ka' => ['Georgian', 'ქართული', 'ltr'],
    // Europe
    'es' => ['Spanish', 'Español', 'ltr'], 'fr' => ['French', 'Français', 'ltr'], 'de' => ['German', 'Deutsch', 'ltr'], 'pt' => ['Portuguese', 'Português', 'ltr'],
    'it' => ['Italian', 'Italiano', 'ltr'], 'nl' => ['Dutch', 'Nederlands', 'ltr'], 'ru' => ['Russian', 'Русский', 'ltr'], 'uk' => ['Ukrainian', 'Українська', 'ltr'],
    'pl' => ['Polish', 'Polski', 'ltr'], 'ro' => ['Romanian', 'Română', 'ltr'], 'el' => ['Greek', 'Ελληνικά', 'ltr'], 'cs' => ['Czech', 'Čeština', 'ltr'],
    'sk' => ['Slovak', 'Slovenčina', 'ltr'], 'hu' => ['Hungarian', 'Magyar', 'ltr'], 'sv' => ['Swedish', 'Svenska', 'ltr'], 'nb' => ['Norwegian', 'Norsk', 'ltr'],
    'da' => ['Danish', 'Dansk', 'ltr'], 'fi' => ['Finnish', 'Suomi', 'ltr'], 'bg' => ['Bulgarian', 'Български', 'ltr'], 'sr' => ['Serbian', 'Српски', 'ltr'],
    'hr' => ['Croatian', 'Hrvatski', 'ltr'], 'sl' => ['Slovenian', 'Slovenščina', 'ltr'], 'lt' => ['Lithuanian', 'Lietuvių', 'ltr'], 'lv' => ['Latvian', 'Latviešu', 'ltr'],
    'et' => ['Estonian', 'Eesti', 'ltr'], 'sq' => ['Albanian', 'Shqip', 'ltr'], 'mk' => ['Macedonian', 'Македонски', 'ltr'], 'be' => ['Belarusian', 'Беларуская', 'ltr'],
    'ca' => ['Catalan', 'Català', 'ltr'], 'ga' => ['Irish', 'Gaeilge', 'ltr'], 'is' => ['Icelandic', 'Íslenska', 'ltr'],
    // Africa
    'sw' => ['Swahili', 'Kiswahili', 'ltr'], 'am' => ['Amharic', 'አማርኛ', 'ltr'], 'ha' => ['Hausa', 'Hausa', 'ltr'], 'yo' => ['Yoruba', 'Yorùbá', 'ltr'],
    'ig' => ['Igbo', 'Igbo', 'ltr'], 'zu' => ['Zulu', 'isiZulu', 'ltr'], 'xh' => ['Xhosa', 'isiXhosa', 'ltr'], 'af' => ['Afrikaans', 'Afrikaans', 'ltr'],
    'so' => ['Somali', 'Soomaali', 'ltr'], 'rw' => ['Kinyarwanda', 'Kinyarwanda', 'ltr'], 'mg' => ['Malagasy', 'Malagasy', 'ltr'],
];
defined('LANG_PACK_DIR') || define('LANG_PACK_DIR', APP_ROOT . '/lang/packs');
defined('LANG_AI_MODEL') || define('LANG_AI_MODEL', 'claude-haiku-5-5');   // the cheap model, like bill reading (owner's choice 2026-12-04)
const LANG_BATCH = 120;            // texts per AI call (one call ≈ 10 s)
const LANG_SERVER_DAILY = 4000;    // licence server: AI calls a day for other copies' packs, all together

/**
 * Texts that only customers see (bills, receipts, statements, WhatsApp) and are not a screen text of lang/ta.txt.
 * {placeholders} stay as they are in every language.
 */
const LANG_DOC_PHRASES = [
    'Hello {name}, thank you for your purchase at {company}. Bill {no} dated {date}, amount Rs.{total}. Balance due Rs.{due}.',
    'Pay by UPI: {upi} ({payee}).',
    'Hello {name}, this is a reminder from {company}. Your pending amount is Rs.{amount}. Please pay at the earliest. Thank you!',
    'Customer', 'All transactions up to {date}', '{from} to {to}', 'Start', 'Rupees {words} Only', 'Receipt picture', 'Up to {date}',
    'Pending before {date}', 'Sales ({days} days)', 'Today', 'Credit', 'Cash', 'Card', 'Cheque', 'Bank Transfer', 'Rate', 'per', 'Total',
    'Value', 'Amount', 'No.', 'UPI',
    // payment receipts on WhatsApp (customer_payment_slip_text, supplier_payment_slip_text)
    'Dear {name},', '{shop} — payment receipt {no}', '{shop} — receipt {no}', 'Balance due: {amount}', 'Advance with us: {amount}', 'Account settled ✓',
    'Balance payable to you: {amount}', 'Balance you owe us: {amount}', 'Before: {balance}', 'Now: {balance}', 'Received: {amount} ({mode})',
    'Refunded: {amount} ({mode})', 'Paid: {amount} ({mode})', 'against bill {no}', 'Thank you!',
    // the app's bill message (admin/api/mobile.php bill_share)
    'Dear Customer,', 'Thank you for shopping at {company}.', 'Receipt {no} · {date}', 'Bill {no} · {date}', 'Bill total: {amount}',
    'Total paid: {amount}', 'This bill due: {amount}', 'Previous advance: {amount}', 'Previous balance: {amount}', 'Balance amount (all bills): {amount}',
    'Old balance: {amount}', 'Old advance: {amount}', "Today's bill: {amount}", 'This bill: {amount}', 'Subtotal: {amount}', 'Collection: {amount}', 'Balance: {amount}',
    'Balance today (all bills): {amount}', 'Old balance', 'Payment receipt', 'Old advance', "Today's bill", 'This bill', 'Subtotal', 'Collection', 'Balance', 'Balance today (all bills)',
    'Account update from {shop} ({period}):',
    // the website's due-reminder picture and message (admin/customers/view.php)
    'Yesterday', 'Ph:', 'Account update', 'Opening balance', 'Pending amount', 'No sales or payments in this period', 'SALE', 'RECEIVED', 'Advance',
    'Due', "Today's sales", 'Sales', 'Total sales', 'New sales', 'Received', 'Balance Due', 'Balance due', 'Advance with us', 'No balance due',
    'Pay by UPI:', 'Scan & pay', 'Kindly pay the balance at the earliest.', 'Thank you for your business!', 'Generated on', 'No balance due. Thank you!',
];

/** Is this a language code we know? */
function lang_known(string $code): bool { return isset(WORLD_LANGS[$code]); }
function lang_name(string $code): string { return WORLD_LANGS[$code][1] ?? $code; }
function lang_name_en(string $code): string { return WORLD_LANGS[$code][0] ?? $code; }
function lang_dir(string $code): string { return WORLD_LANGS[$code][2] ?? 'ltr'; }

/** The languages this shop uses besides English (Settings → Languages). Shops from before languages could be chosen keep
 *  Tamil until they choose; new shops start with English only (config/schema.sql sets langs_on = []). */
function langs_on(): array
{
    $c = &$GLOBALS['__langs_on'];   // per request (and company); langs_on_save() empties it
    $t = function_exists('tenant') ? tenant() : '';
    if (isset($c[$t])) return $c[$t];
    $raw = '';
    try { $raw = function_exists('setting') ? (string) setting('langs_on', '') : ''; } catch (Throwable $e) {}
    $l = $raw === '' ? ['ta'] : (array) json_decode($raw, true);
    return $c[$t] = array_values(array_filter(array_unique(array_map('strval', $l)), fn($x) => $x !== 'en' && lang_known($x)));
}

function langs_on_save(array $codes): void
{
    $codes = array_values(array_filter(array_unique(array_map('strval', $codes)), fn($x) => $x !== 'en' && lang_known($x)));
    save_setting('langs_on', json_encode($codes));
    $GLOBALS['__langs_on'] = [];
    // the shop's default languages must stay among them
    if (!in_array((string) setting('default_lang', 'en'), array_merge(['en'], $codes), true)) save_setting('default_lang', 'en');
    if (!in_array((string) setting('bill_lang', 'en'), array_merge(['en'], $codes), true)) save_setting('bill_lang', 'en');
}

/**
 * The shop's main languages (Settings → Languages, up to two): shown as buttons wherever a language is picked (language
 * switch, Send, receipts); the shop's other languages are in a searchable list next to them. None chosen = only the list.
 */
function langs_main(): array
{
    $menu = langs_menu();
    $l = (array) json_decode((string) setting('langs_main', '[]'), true);
    return array_slice(array_values(array_filter(array_unique(array_map('strval', $l)), fn($x) => isset($menu[$x]))), 0, 2);
}

function langs_main_save(array $codes): void
{
    $menu = langs_menu_fresh();
    save_setting('langs_main', json_encode(array_slice(array_values(array_filter(array_unique(array_map('strval', $codes)), fn($x) => isset($menu[$x]))), 0, 2)));
}

/** [main => [code => name], more => [code => name]]: the buttons and the searchable list of a language picker. */
function lang_pick_split(): array
{
    $menu = langs_menu(); $main = [];
    foreach (langs_main() as $c) $main[$c] = $menu[$c];
    return ['main' => $main, 'more' => array_diff_key($menu, $main)];
}

/** code => own name: English + the shop's languages (the language switch, the language lists). */
function langs_menu(): array
{
    $out = ['en' => 'English'];
    foreach (langs_on() as $c) $out[$c] = lang_name($c);
    return $out;
}

/** langs_on() is kept per request: after saving, read it again. */
function langs_menu_fresh(): array
{
    $out = ['en' => 'English'];
    $l = (array) json_decode((string) setting('langs_on', '["ta"]'), true);
    foreach ($l as $c) if (is_string($c) && $c !== 'en' && lang_known($c)) $out[$c] = lang_name($c);
    return $out;
}

/** For the app: the shop's languages (the app's screens follow the phone's pick, else the shop's default). */
function lang_session_info(): array
{
    $menu = langs_menu_fresh();
    $def = (string) setting('default_lang', 'en');
    $list = [];
    foreach ($menu as $c => $n) $list[] = ['code' => $c, 'name' => $n, 'en' => lang_name_en($c), 'dir' => lang_dir($c), 'v' => $c === 'en' ? 'en' : lang_dict_version($c)];
    return ['list' => $list, 'def' => isset($menu[$def]) ? $def : 'en', 'main' => langs_main()];
}

/** Changes whenever the words of a language change (pack file, ta.txt, the shop's own words): the app downloads them again. */
function lang_dict_version(string $code): string
{
    $f = lang_pack_file($code);
    return substr(md5($code . '|' . (is_file($f) ? filemtime($f) . filesize($f) : 0) . '|' . ($code === 'ta' ? @filemtime(APP_ROOT . '/lang/ta.txt') : '')
        . '|' . md5((string) setting(lang_custom_key($code), '')) . '|' . @filemtime(APP_ROOT . '/lang/app.txt')), 0, 12);
}

/** Languages for what is sent to customers: [{code, name}] (English first). */
function lang_customer_choices(): array
{
    return array_map(fn($c, $n) => ['code' => $c, 'name' => $n, 'en' => lang_name_en($c)], array_keys(langs_menu()), langs_menu());
}

/** The app's "language for customers" block: default, ask every time, main languages (buttons) and every language (search list). */
function send_lang_info(bool $canEdit): array
{
    return ['def' => send_lang_default(), 'ask' => send_lang_ask(), 'can_edit' => $canEdit, 'main' => langs_main(), 'langs' => lang_customer_choices()];
}
/** A language for customers, or English when the shop does not use it. */
function lang_customer_ok(string $code): string { return isset(langs_menu()[$code]) ? $code : 'en'; }

/** Payment-due WhatsApp text per language (Settings → WhatsApp messages): setting => [label, default shown in grey]. */
function lang_due_msg_keys(): array
{
    $out = [];
    foreach (langs_on() as $c) {
        $def = $c === 'ta' ? DUE_MSG_TA : lang_doc_tr($c, 'Hello {name}, this is a reminder from {company}. Your pending amount is Rs.{amount}. Please pay at the earliest. Thank you!');
        $out['due_msg_' . str_replace('-', '_', $c)] = ['Payment due reminder — ' . lang_name($c), $def];
    }
    return $out;
}

// ------------------------------------------------------------------ packs

function lang_pack_file(string $code): string { return LANG_PACK_DIR . '/' . preg_replace('/[^A-Za-z-]/', '', $code) . '.json'; }

/** The AI-made words of a language: English => translation. */
function lang_pack(string $code): array
{
    $cache = &$GLOBALS['__lang_pack'];   // per request; lang_pack_save() refreshes it
    if (isset($cache[$code])) return $cache[$code];
    $f = lang_pack_file($code);
    $j = is_file($f) ? json_decode((string) @file_get_contents($f), true) : null;
    return $cache[$code] = is_array($j['d'] ?? null) ? $j['d'] : [];
}

function lang_pack_save(string $code, array $d): bool
{
    if (!is_dir(LANG_PACK_DIR) && !@mkdir(LANG_PACK_DIR, 0775, true)) return false;
    ksort($d);
    $ok = @file_put_contents(lang_pack_file($code) . '.tmp', json_encode(['code' => $code, 'at' => date('c'), 'd' => $d], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX) !== false
        && @rename(lang_pack_file($code) . '.tmp', lang_pack_file($code));
    if ($ok) { $GLOBALS['__lang_pack'][$code] = $d; $GLOBALS['__lang_dict'] = []; }   // the words are new for the rest of this request too
    return $ok;
}

/** Every English text a language pack should have: the screens (ta.txt keys), the app (lang/app.txt), the customer papers. */
function lang_source_phrases(): array
{
    static $all = null;
    if ($all !== null) return $all;
    $set = [];
    foreach (array_keys(lang_file_phrases()) as $k) $set[$k] = true;
    $app = APP_ROOT . '/lang/app.txt';
    if (is_file($app)) foreach (file($app, FILE_IGNORE_NEW_LINES) as $l) { $l = lang_key($l); if ($l !== '' && $l[0] !== '#') $set[$l] = true; }
    foreach (LANG_DOC_PHRASES as $k) $set[lang_key($k)] = true;
    return $all = array_keys($set);
}

/** Texts of the language that still need words: not in the pack (nor in ta.txt for Tamil). */
function lang_missing(string $code): array
{
    $have = lang_pack($code) + ($code === 'ta' ? lang_file_phrases() : []);
    return array_values(array_filter(lang_source_phrases(), fn($k) => !isset($have[$k])));
}

/** ['total' => n, 'done' => n, 'ready' => bool] of a language's pack. */
function lang_pack_status(string $code): array
{
    $total = count(lang_source_phrases());
    $done = $total - count(lang_missing($code));
    return ['code' => $code, 'name' => lang_name($code), 'total' => $total, 'done' => $done, 'ready' => $done >= $total, 'pct' => $total ? (int) floor($done * 100 / $total) : 100];
}

/** Can this copy run the AI itself? */
function lang_ai_here(): bool { return defined('ANTHROPIC_API_KEY') && ANTHROPIC_API_KEY !== ''; }

/**
 * One step of making a pack: the next LANG_BATCH missing texts. Returns the status (+ 'error' when the step failed).
 * Here with this copy's AI key, else on the software provider's server (which keeps its own pack and sends it).
 */
function lang_pack_step(string $code): array
{
    if (!lang_known($code) || $code === 'en') return ['ready' => true, 'error' => 'Unknown language.'];
    $miss = lang_missing($code);
    if (!$miss) return lang_pack_status($code);
    try {
        if (lang_ai_here()) {
            $got = lang_ai_translate($code, array_slice($miss, 0, LANG_BATCH));
            if (!$got) throw new RuntimeException('The AI did not translate anything — try again.');
            $d = lang_pack($code);
            foreach ($got as $en => $t) $d[$en] = $t;
            // texts the AI handed back empty are kept as English, so the pack can finish
            foreach (array_slice($miss, 0, LANG_BATCH) as $en) if (!isset($d[$en])) $d[$en] = $en;
            if (!lang_pack_save($code, $d)) throw new RuntimeException('The language could not be saved on the server (lang/packs is not writable).');
        } else {
            $u = support_api_url();
            if ($u === '') throw new RuntimeException('This copy has no AI key and no software provider server to make the language.');
            $r = licence_server_call($u, ['action' => 'lang_build', 'code' => $code, 'have' => count(lang_pack($code))] + support_auth_fields(), 60);
            if (empty($r['ok'])) throw new RuntimeException((string) ($r['error'] ?? 'The software provider\'s server did not answer.'));
            if (!empty($r['ready']) || ($r['done'] ?? 0) >= ($r['total'] ?? 1)) {   // the server's pack is done: take it
                $p = licence_server_call($u, ['action' => 'lang_pack', 'code' => $code] + support_auth_fields(), 60);
                if (empty($p['ok']) || !is_array($p['d'] ?? null)) throw new RuntimeException('The language could not be downloaded — try again.');
                $d = lang_pack($code);
                foreach ($p['d'] as $en => $t) if (is_string($en) && is_string($t)) $d[lang_key($en)] = $t;
                foreach (lang_missing_from($code, $d) as $en) $d[$en] = $en;   // texts only this copy has: English until the server learns them
                if (!lang_pack_save($code, $d)) throw new RuntimeException('The language could not be saved on the server (lang/packs is not writable).');
            } else {
                // still working on the provider's server: show its progress
                return ['code' => $code, 'name' => lang_name($code), 'total' => (int) $r['total'], 'done' => (int) $r['done'], 'ready' => false,
                        'pct' => $r['total'] ? (int) floor($r['done'] * 100 / $r['total']) : 0];
            }
        }
    } catch (Throwable $e) {
        return lang_pack_status($code) + ['error' => $e->getMessage()];
    }
    return lang_pack_static_reset($code);
}

function lang_missing_from(string $code, array $d): array
{
    $have = $d + ($code === 'ta' ? lang_file_phrases() : []);
    return array_values(array_filter(lang_source_phrases(), fn($k) => !isset($have[$k])));
}

/** lang_pack() keeps a copy per request: read the file again after saving. */
function lang_pack_static_reset(string $code): array
{
    $f = lang_pack_file($code);
    $j = is_file($f) ? json_decode((string) @file_get_contents($f), true) : null;
    $d = is_array($j['d'] ?? null) ? $j['d'] : [];
    $have = $d + ($code === 'ta' ? lang_file_phrases() : []);
    $total = count(lang_source_phrases());
    $done = count(array_filter(lang_source_phrases(), fn($k) => isset($have[$k])));
    return ['code' => $code, 'name' => lang_name($code), 'total' => $total, 'done' => $done, 'ready' => $done >= $total, 'pct' => $total ? (int) floor($done * 100 / $total) : 100];
}

/** English texts → the language, by the AI. Returns English => translation (texts that come back wrong are left out). */
function lang_ai_translate(string $code, array $texts): array
{
    if (!lang_ai_here()) throw new RuntimeException('AI is not set up on this server.');
    $autoload = APP_ROOT . '/vendor/autoload.php';
    if (!is_file($autoload)) throw new RuntimeException('The AI library is not installed on the server (composer install).');
    require_once $autoload;
    require_once APP_ROOT . '/includes/ai.php';
    $client = new Anthropic\Client(apiKey: ANTHROPIC_API_KEY, requestOptions: ['timeout' => 90, 'maxRetries' => 2]);
    $lines = [];
    foreach (array_values($texts) as $i => $t) $lines[] = ['i' => $i, 'en' => $t];
    $schema = ['type' => 'object', 'additionalProperties' => false, 'required' => ['items'],
               'properties' => ['items' => ['type' => 'array', 'items' => ['type' => 'object', 'additionalProperties' => false, 'required' => ['i', 't'],
                                                                         'properties' => ['i' => ['type' => 'integer'], 't' => ['type' => 'string']]]]]];
    $lang = lang_name_en($code) . ' (' . lang_name($code) . ')';
    $system = "You translate the screens of a billing, stock and accounts app used by small shops (bills, GST, customers, suppliers, payments, stock) "
        . "and the bills and WhatsApp messages it sends to customers. Translate every English text into $lang.\n"
        . "Rules:\n- Keep every {placeholder} exactly as written, untranslated (e.g. {name}, {no}).\n"
        . "- Keep codes, abbreviations and brand names as they are: GST, GSTIN, HSN, SAC, UPI, PDF, CSV, Excel, WhatsApp, SMS, OTP, PIN, QR, IGST, CGST, SGST, Rs., ₹, Billora, Tally, Google.\n"
        . "- Short button and menu labels stay short. Use the plain everyday words a shopkeeper uses, natural for $lang speakers.\n"
        . "- Keep the punctuation, symbols and arrows (→, ·, …) of the English.\n"
        . "- Return one item per input with the same i. Only the translation — no notes.";
    try {
        $msg = $client->beta->messages->create(
            // a safety fallback model exists only for the larger models (not Haiku), as in bill reading
            ...(str_contains(LANG_AI_MODEL, 'haiku') ? [] : ['fallbacks' => 'default', 'betas' => ['server-side-fallback-2026-07-01']]),
            model: LANG_AI_MODEL,
            maxTokens: 16000,
            outputConfig: ['effort' => 'low', 'format' => ['type' => 'json_schema', 'schema' => $schema]],
            system: $system,
            messages: [['role' => 'user', 'content' => json_encode($lines, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]],
        );
    } catch (Anthropic\Core\Exceptions\RateLimitException | Anthropic\Core\Exceptions\OverloadedException $e) {
        throw new RuntimeException('The AI is busy right now — it goes on in a moment.');
    } catch (Anthropic\Core\Exceptions\APIStatusException $e) {
        error_log('lang: AI status error ' . get_class($e) . ' ' . $e->getCode() . ' ' . substr($e->getMessage(), 0, 300));
        throw new RuntimeException(stripos($e->getMessage(), 'credit balance') !== false ? 'The AI account has no credit left. Ask the software provider.' : 'The AI could not translate. Try again.');
    } catch (Anthropic\Core\Exceptions\APIException $e) {
        error_log('lang: AI connection error ' . get_class($e));
        throw new RuntimeException('Could not reach the AI (network). Try again.');
    }
    ai_log_use('lang', LANG_AI_MODEL, $msg->usage ?? null);
    $j = null;
    foreach ($msg->content as $block) if ($block->type === 'text') $j = json_decode($block->text, true);
    if (!is_array($j['items'] ?? null)) throw new RuntimeException('The AI gave an unreadable answer. Try again.');
    $out = [];
    $texts = array_values($texts);
    foreach ($j['items'] as $it) {
        $i = (int) ($it['i'] ?? -1); $t = trim((string) ($it['t'] ?? ''));
        if (!isset($texts[$i]) || $t === '') continue;
        $en = $texts[$i];
        // the same {placeholders} or nothing
        preg_match_all('/\{\w+\}/', $en, $a); preg_match_all('/\{\w+\}/', $t, $b);
        $pa = $a[0]; $pb = $b[0]; sort($pa); sort($pb);
        if ($pa !== $pb) continue;
        $out[$en] = mb_substr($t, 0, 2000);
    }
    return $out;
}

// ------------------------------------------------------------------ licence server: packs for copies without an AI key

/** licence_api.php action=lang_build: one step of the server's own pack, for any copy (packs are the same for all). */
function lang_server_build(array $req): array
{
    $code = (string) ($req['code'] ?? '');
    if (!lang_known($code) || $code === 'en') return ['ok' => false, 'error' => 'Unknown language.'];
    if (empty($req['install_id'])) return ['ok' => false, 'error' => 'Not allowed.'];
    if (!lang_missing($code)) return ['ok' => true] + lang_pack_status($code);
    try {
        q("INSERT INTO ai_usage (key_id, day, calls) VALUES (-1, ?, 1) ON DUPLICATE KEY UPDATE calls = calls + 1", [today()]);
        if ((int) scalar("SELECT calls FROM ai_usage WHERE key_id = -1 AND day = ?", [today()]) > LANG_SERVER_DAILY)
            return ['ok' => false, 'error' => 'Making languages is paused for today — try again tomorrow.'];
    } catch (PDOException $e) { /* no ai_usage table yet: go on */ }
    $r = lang_pack_step($code);
    if (!empty($r['error'])) return ['ok' => false, 'error' => $r['error']];
    return ['ok' => true] + $r;
}

/** licence_api.php action=lang_pack: the server's pack. */
function lang_server_pack(array $req): array
{
    $code = (string) ($req['code'] ?? '');
    if (!lang_known($code) || empty($req['install_id'])) return ['ok' => false, 'error' => 'Unknown language.'];
    return ['ok' => true, 'code' => $code, 'd' => lang_pack($code) + ($code === 'ta' ? lang_file_phrases() : [])];
}

// ------------------------------------------------------------------ customer papers

/** A text of a bill / message in a language (the language's words; English when there are none). */
function lang_doc_tr(string $code, string $en, array $vars = []): string
{
    $out = $en;
    if ($code !== 'en') {
        $t = lang_lookup_in($code, lang_key($en));
        if ($t !== null) $out = $t;
    }
    if ($vars) { $rep = []; foreach ($vars as $n => $v) $rep['{' . $n . '}'] = (string) $v; $out = strtr($out, $rep); }
    return $out;
}

/** Amount in words in a language: "Rupees … Only" with the number spelt by the language (PHP intl), English when it can't. */
function amount_words_lang(string $code, $n): string
{
    $n = (int) round((float) $n);
    $words = null;
    if (class_exists('NumberFormatter')) {
        try {
            $f = new NumberFormatter(str_replace('-', '_', $code === 'zh' ? 'zh_Hans' : ($code === 'zh-TW' ? 'zh_Hant' : $code)), NumberFormatter::SPELLOUT);
            $w = $f->format($n);
            if (is_string($w) && $w !== '' && !preg_match('/^[\d\s.,]+$/', $w)) $words = $w;
        } catch (Throwable $e) {}
    }
    if ($words === null) return 'Rupees ' . preg_replace('/\s*Rupees Only$/', '', amount_words($n)) . ' Only';
    return lang_doc_tr($code, 'Rupees {words} Only', ['words' => $words]);
}

/** Does this text need to be drawn as a picture on a PDF? (dompdf joins only Latin, Greek and Cyrillic letters itself) */
function pdf_needs_picture(?string $s): bool
{
    return (bool) preg_match('/[^\p{Latin}\p{Greek}\p{Cyrillic}\p{Common}\p{Inherited}]/u', (string) $s);
}
