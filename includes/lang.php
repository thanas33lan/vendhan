<?php
/**
 * Language: English / Tamil for the website and the admin.
 *
 * How it works — one dictionary, English phrase => Tamil phrase (lang/ta.txt, plus the shop's own
 * additions saved in Settings → Language, setting `lang_custom_ta`):
 *  - lang_output(): output-buffer filter. When Tamil is on, every finished HTML page is parsed (PHP 8.4
 *    HTML5 parser) and each text / placeholder / title whose whole text is a dictionary phrase is swapped.
 *    English pages are sent untouched.
 *  - assets/js/lang.js: the same dictionary in the browser, for text that scripts add later (popups,
 *    search lists, alert / confirm messages).
 *  - __('Phrase') in PHP for text that does not go through a page (or to translate before inserting numbers).
 * Phrases may hold {placeholders}: "Bill {no} saved." matches "Bill VEN/12 saved." and keeps the number.
 * Mark anything that must never be translated (customer / product names…) with translate="no".
 * PDFs (bills, statements) stay English: they are legal / accounts documents.
 */

const LANGS = ['en' => 'English', 'ta' => 'தமிழ்'];
const LANG_COOKIE = 'vlang';

/** Current language: the visitor's choice (cookie), else the shop default (Settings), else English. */
function lang(): string
{
    static $l = null;
    if ($l !== null) return $l;
    $c = $_COOKIE[LANG_COOKIE] ?? '';
    if (isset(LANGS[$c])) return $l = $c;
    $d = '';
    try { $d = function_exists('setting') ? (string) setting('default_lang', 'en') : ''; } catch (Throwable $e) {}
    return $l = isset(LANGS[$d]) ? $d : 'en';
}

function is_tamil(): bool
{
    return lang() === 'ta';
}

/** Normalised dictionary key: trimmed, single spaces. */
function lang_key(string $s): string
{
    return trim(preg_replace('/\s+/u', ' ', $s));
}

/** The shop's own phrases (Settings → Language), English => Tamil. */
function lang_custom(): array
{
    try {
        $c = json_decode((string) setting('lang_custom_ta', ''), true);
    } catch (Throwable $e) { $c = null; }
    return is_array($c) ? $c : [];
}

/** Phrases of lang/ta.txt (English<TAB>Tamil per line, # = note). */
function lang_file_phrases(): array
{
    $out = [];
    $f = APP_ROOT . '/lang/ta.txt';
    if (!is_file($f)) return $out;
    foreach (file($f, FILE_IGNORE_NEW_LINES) as $line) {
        if ($line === '' || $line[0] === '#' || !str_contains($line, "\t")) continue;
        [$en, $ta] = explode("\t", $line, 2);
        $en = lang_key($en); $ta = trim($ta);
        if ($en !== '' && $ta !== '') $out[$en] = $ta;
    }
    return $out;
}

/**
 * ['d' => exact phrases, 'p' => [[regex, tamil template, [names]], ...]] for Tamil, cached per request.
 */
function lang_dict(): array
{
    static $D = null;
    if ($D !== null) return $D;
    $all = lang_file_phrases();
    foreach (lang_custom() as $k => $v) if (trim((string) $v) !== '') $all[lang_key((string) $k)] = trim((string) $v);
    $d = []; $p = [];
    foreach ($all as $k => $v) {
        if ($k === '' || $v === '') continue;
        if (preg_match('/\{\w+\}/', $k)) {
            $names = [];
            $rx = preg_replace_callback('/\\\\\{(\w+)\\\\\}|(\s+)/', function ($m) use (&$names) {
                if (($m[2] ?? '') !== '') return '\s+';
                $names[] = $m[1];
                return '(.+?)';
            }, preg_quote($k, '/'));
            $p[] = ['/^' . $rx . '$/u', $v, $names, $k];
        } else {
            $d[$k] = $v;
        }
    }
    // longer patterns first so "Bill {no} saved and printed." wins over "Bill {no} saved{x}"
    usort($p, fn($a, $b) => strlen($b[0]) <=> strlen($a[0]));
    return $D = ['d' => $d, 'p' => $p];
}

/** Look up one phrase (already trimmed). Null when there is no translation. */
function lang_lookup(string $k): ?string
{
    $D = lang_dict();
    if (isset($D['d'][$k])) return $D['d'][$k];
    // "Name:" / "Name *" / "Name…" / "(optional)" — translate the words, keep the punctuation
    if (preg_match('/^(.*?[^\s:*…])(\s*(?::|\*|…|\.\.\.|\s→|\s›|:\s*\*)\s*)$/u', $k, $m) && isset($D['d'][$m[1]])) return $D['d'][$m[1]] . $m[2];
    if (preg_match('/^(\(|\[)(.+)(\)|\])$/u', $k, $m) && isset($D['d'][$m[2]])) return $m[1] . $D['d'][$m[2]] . $m[3];
    if (strlen($k) > 400 || !preg_match('/[A-Za-z]/', $k)) return null;
    foreach ($D['p'] as [$rx, $ta, $names, ]) {
        if (!preg_match($rx, $k, $m)) continue;
        $rep = [];
        foreach ($names as $i => $n) { $v = $m[$i + 1]; $rep['{' . $n . '}'] = lang_lookup(lang_key($v)) ?? $v; }
        return strtr($ta, $rep);
    }
    return null;
}

/**
 * Translate a phrase for the current language. $vars fill {placeholders} after translating:
 * __('Bill {no} saved.', ['no' => $no]).
 */
function __(string $s, array $vars = []): string
{
    $out = $s;
    if (is_tamil()) {
        $k = lang_key($s);
        $t = $k === '' ? null : lang_lookup($k);
        if ($t !== null) $out = $t;
    }
    if ($vars) {
        $rep = [];
        foreach ($vars as $n => $v) $rep['{' . $n . '}'] = (string) $v;
        $out = strtr($out, $rep);
    }
    return $out;
}

/** Translate a text keeping its outer white space. */
function lang_text(string $s): ?string
{
    $k = lang_key($s);
    if ($k === '' || !preg_match('/\pL/u', $k)) return null;
    $t = lang_lookup($k);
    if ($t === null) return null;
    preg_match('/^\s*/u', $s, $a); preg_match('/\s*$/u', $s, $b);
    return $a[0] . $t . $b[0];
}

const LANG_SKIP_TAGS = ['script', 'style', 'textarea', 'code', 'pre', 'kbd', 'svg', 'math', 'noscript'];
const LANG_ATTRS = ['placeholder', 'title', 'aria-label', 'alt', 'data-hint', 'data-bs-title', 'data-confirm', 'label', 'data-title'];

/** Walk a DOM subtree and translate texts and attributes in place. */
function lang_walk($node): void
{
    for ($c = $node->firstChild; $c !== null; $c = $c->nextSibling) {
        if ($c instanceof Dom\Text) {
            $t = lang_text($c->data);
            if ($t !== null) $c->data = $t;
            continue;
        }
        if (!$c instanceof Dom\Element) continue;
        $tag = strtolower($c->localName);
        if (in_array($tag, LANG_SKIP_TAGS, true)) continue;
        if ($c->getAttribute('translate') === 'no' || $c->hasAttribute('data-no-tr')) continue;
        foreach (LANG_ATTRS as $a) {
            if (!$c->hasAttribute($a)) continue;
            $t = lang_text((string) $c->getAttribute($a));
            if ($t !== null) $c->setAttribute($a, $t);
        }
        if ($tag === 'input' && in_array(strtolower((string) $c->getAttribute('type')), ['submit', 'button', 'reset'], true)) {
            $t = lang_text((string) $c->getAttribute('value'));
            if ($t !== null) $c->setAttribute('value', $t);
        }
        if ($tag === 'template' && $c instanceof Dom\HTMLTemplateElement) lang_walk($c->content);
        lang_walk($c);
    }
}

/**
 * Output-buffer callback: translate a whole HTML page when Tamil is on.
 * Anything that is not a complete HTML page (JSON, files, PDF, partial flushes) is passed through.
 */
function lang_output(string $buf, int $phase = PHP_OUTPUT_HANDLER_FINAL): string
{
    if (!is_tamil() || $buf === '' || !($phase & PHP_OUTPUT_HANDLER_FINAL)) return $buf;
    foreach (headers_list() as $h) {
        if (stripos($h, 'content-type:') === 0 && stripos($h, 'text/html') === false) return $buf;
        if (stripos($h, 'location:') === 0) return $buf;
    }
    if (stripos(substr(ltrim($buf), 0, 200), '<!doctype html') !== 0) return $buf;
    try {
        $doc = Dom\HTMLDocument::createFromString($buf, LIBXML_NOERROR, 'UTF-8');
        $html = $doc->documentElement;
        if ($html) $html->setAttribute('lang', 'ta');
        if ($doc->body) lang_walk($doc->body);
        if ($doc->head) {
            foreach ($doc->head->getElementsByTagName('title') as $t) { $tt = lang_title($t->textContent); if ($tt !== null) $t->textContent = $tt; }
            foreach ($doc->head->getElementsByTagName('meta') as $m) {
                if (in_array($m->getAttribute('name'), ['description'], true) || in_array($m->getAttribute('property'), ['og:title', 'og:description'], true)) {
                    $t = lang_text((string) $m->getAttribute('content'));
                    if ($t !== null) $m->setAttribute('content', $t);
                }
            }
        }
        return $doc->saveHtml();
    } catch (Throwable $e) {
        error_log('lang_output: ' . $e->getMessage());
        return $buf;
    }
}

/** "Page · Shop name" titles: translate each part. */
function lang_title(string $s): ?string
{
    $parts = preg_split('/(\s[·|—-]\s)/u', $s, -1, PREG_SPLIT_DELIM_CAPTURE);
    $hit = false;
    foreach ($parts as $i => $p) {
        if ($i % 2) continue;
        $t = lang_text($p);
        if ($t !== null) { $parts[$i] = $t; $hit = true; }
    }
    return $hit ? implode('', $parts) : null;
}

/** Start translating this page's output (call before any HTML is printed). */
function lang_start(): void
{
    ob_start('lang_output');
}

/** URL that switches the language and comes back to the current page. */
function lang_switch_url(string $to): string
{
    return url('lang.php') . '?to=' . rawurlencode($to) . '&back=' . rawurlencode((string) ($_SERVER['REQUEST_URI'] ?? ''));
}

/**
 * The switch: "த | EN" pill. $class adds the place's own styling (admin top bar / website menu / login).
 * translate="no" so the labels themselves stay in their own language.
 */
function lang_switch_html(string $class = ''): string
{
    $cur = lang();
    $o = '<div class="lang-switch ' . e($class) . '" translate="no" role="group" aria-label="Language / மொழி">';
    foreach (['ta' => 'தமிழ்', 'en' => 'EN'] as $k => $label) {
        $o .= '<a href="' . e(lang_switch_url($k)) . '" class="' . ($k === $cur ? 'on' : '') . '" hreflang="' . $k . '" lang="' . $k . '"'
            . ($k === $cur ? ' aria-current="true"' : '') . ' title="' . e(LANGS[$k]) . '">' . $label . '</a>';
    }
    return $o . '</div>';
}

/** <head> tags for the browser side: Tamil font + dictionary + lang.js. Nothing in English. */
function lang_head(): string
{
    if (!is_tamil()) return '';
    $D = lang_dict();
    // JS regex source (PHP's preg_quote escapes are not all valid in a JS /u regex, so build it again)
    $p = array_map(fn($x) => [preg_replace_callback('~\{(\w+)\}|(\s+)|([.*+?^$()|\[\]\\/{}])~', fn($m) => ($m[1] ?? '') !== '' ? '(.+?)' : ((($m[2] ?? '') !== '') ? '\s+' : '\\' . $m[3]), $x[3]), $x[1], $x[2]], $D['p']);
    $v = @filemtime(APP_ROOT . '/assets/js/lang.js');
    return '<link rel="preconnect" href="https://fonts.googleapis.com"><link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>'
        . '<link href="https://fonts.googleapis.com/css2?family=Noto+Sans+Tamil:wght@400;500;600;700&display=swap" rel="stylesheet">'
        // Latin letters keep the page's own font; Tamil letters fall through to Noto Sans Tamil
        . '<style>html[lang="ta"]{--bs-font-sans-serif:"Inter","Noto Sans Tamil","Lohit Tamil",sans-serif;'
        . '--font:var(--site-font,"Poppins"),"Noto Sans Tamil","Lohit Tamil",system-ui,sans-serif}</style>'
        . '<script>window.VLANG = ' . json_encode(['lang' => 'ta', 'd' => $D['d'], 'p' => $p], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP) . ';</script>'
        . '<script src="' . url('assets/js/lang.js') . '?v=' . $v . '"></script>';
}
