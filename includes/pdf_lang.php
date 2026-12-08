<?php
/**
 * Tamil PDF bills (GST invoice — both designs — day bill and 80 mm receipt).
 *
 * Setting `bill_lang` (Settings → Company → Bill design): 'en' (default) or 'ta'. With 'ta', the finished bill HTML goes
 * through pdf_lang_html(): every label found in the Tamil dictionary (lang/ta.txt + the shop's own phrases, with a few
 * bill-only words below) is swapped for Tamil, and every text holding Tamil letters is drawn as a small picture by
 * pango — dompdf cannot join Tamil letters (vowel signs) itself. The picture is sized in `em`, so it follows the
 * text size of the place it sits in; its colour and boldness come from the bill's own CSS (a small cascade below).
 * Customer and product names are never translated (only drawn as pictures when they hold Tamil).
 * Customer statements go through the same (customer_statement_pdf_bytes). GST reports and other PDFs are not touched.
 * A single send can pick the other language: ?lang=ta|en on the PDF links → bill_lang_force().
 */

/** 'ta' or 'en' — language of the printed bills: the one picked for this send (bill_lang_force), else the shop's. */
function bill_lang(): string
{
    return $GLOBALS['BILL_LANG_FORCE'] ?? bill_lang_setting();
}

/** The shop's bill language (Settings → Company → Bill language): also the language offered first when sending. */
function bill_lang_setting(): string
{
    return lang_customer_ok((string) setting('bill_lang', 'en'));   // any language the shop uses (includes/lang_world.php)
}

/** Language of the PDFs made during this request (Send → English / தமிழ்); null = the shop's. Returns true when it differs
 *  from the shop's, i.e. the PDF is a one-off copy and must not replace the saved file. */
function bill_lang_force(?string $lang): bool
{
    if ($lang !== null && $lang !== '' && isset(langs_menu()[$lang])) $GLOBALS['BILL_LANG_FORCE'] = $lang; else unset($GLOBALS['BILL_LANG_FORCE']);
    return isset($GLOBALS['BILL_LANG_FORCE']) && $GLOBALS['BILL_LANG_FORCE'] !== bill_lang_setting();
}

/** Bill-only words: same English means something else on a bill than on screen (ledger "Credit" = வரவு, bill "Credit" = கடன்). */
const PDF_LANG_WORDS = [
    'Credit' => 'கடன்', 'Cash' => 'ரொக்கம்', 'UPI' => 'UPI', 'Card' => 'கார்டு', 'Cheque' => 'காசோலை', 'Bank Transfer' => 'வங்கி பரிமாற்றம்',
    'For' => '', 'for' => '',   // "for <shop>" above the signature: Tamil puts it after the name, so the shop name alone is printed
    'Rate' => 'விலை', 'per' => 'அலகு', 'Total' => 'மொத்தம்', 'Value' => 'மதிப்பு', 'Amount' => 'தொகை', 'Sl' => 'வ.', 'No.' => 'எண்',
];

/** Tamil for one bill text, or null. */
function pdf_lang_lookup(string $k): ?string
{
    if (preg_match('/^(:\s*)(.+)$/u', $k, $m)) { $t = pdf_lang_lookup($m[2]); return $t === null ? null : $m[1] . $t; }   // ": Unregistered"
    $L = bill_lang();
    $W = $L === 'ta' ? PDF_LANG_WORDS : ['For' => null, 'for' => null];
    if (isset($W[$k])) return $W[$k];
    // "Cash / Credit", "Cash / UPI"
    if (str_contains($k, ' / ')) {
        $parts = explode(' / ', $k); $out = [];
        foreach ($parts as $p) { $t = $W[$p] ?? lang_lookup_in($L, $p); if ($t === null) { $out = null; break; } $out[] = $t; }
        if ($out) return implode(' / ', $out);
    }
    return lang_lookup_in($L, $k);
}

/** Tamil amount in words: "ரூபாய் பத்தாயிரத்து இருநூற்று ஐம்பது மட்டும்" (rounded to the rupee, like the English). */
function amount_words_ta($n): string
{
    $n = (int) round((float) $n);
    if ($n === 0) return 'ரூபாய் பூஜ்ஜியம் மட்டும்';
    return 'ரூபாய் ' . tamil_number_words($n) . ' மட்டும்';
}

/** Whole number in Tamil words (Indian grouping: கோடி, லட்சம், ஆயிரம்). */
function tamil_number_words(int $n): string
{
    $one = ['', 'ஒன்று', 'இரண்டு', 'மூன்று', 'நான்கு', 'ஐந்து', 'ஆறு', 'ஏழு', 'எட்டு', 'ஒன்பது', 'பத்து', 'பதினொன்று', 'பன்னிரண்டு',
            'பதின்மூன்று', 'பதினான்கு', 'பதினைந்து', 'பதினாறு', 'பதினேழு', 'பதினெட்டு', 'பத்தொன்பது'];
    $ten = ['', '', 'இருபது', 'முப்பது', 'நாற்பது', 'ஐம்பது', 'அறுபது', 'எழுபது', 'எண்பது', 'தொண்ணூறு'];
    $tenJ = ['', '', 'இருபத்து', 'முப்பத்து', 'நாற்பத்து', 'ஐம்பத்து', 'அறுபத்து', 'எழுபத்து', 'எண்பத்து', 'தொண்ணூற்று'];
    $hun = ['', 'நூறு', 'இருநூறு', 'முந்நூறு', 'நானூறு', 'ஐந்நூறு', 'அறுநூறு', 'எழுநூறு', 'எண்ணூறு', 'தொள்ளாயிரம்'];
    $hunJ = ['', 'நூற்று', 'இருநூற்று', 'முந்நூற்று', 'நானூற்று', 'ஐந்நூற்று', 'அறுநூற்று', 'எழுநூற்று', 'எண்ணூற்று', 'தொள்ளாயிரத்து'];
    $two = fn(int $x): string => $x < 20 ? $one[$x] : ($x % 10 ? $tenJ[intdiv($x, 10)] . ' ' . $one[$x % 10] : $ten[intdiv($x, 10)]);
    $three = function (int $x) use ($hun, $hunJ, $two): string {
        $h = intdiv($x, 100); $r = $x % 100;
        if (!$h) return $two($r);
        return $r ? $hunJ[$h] . ' ' . $two($r) : $hun[$h];
    };
    // [size, word, joining word when more follows]
    $groups = [[10000000, 'கோடி', 'கோடியே'], [100000, 'லட்சம்', 'லட்சத்து'], [1000, 'ஆயிரம்', 'ஆயிரத்து']];
    $parts = [];
    foreach ($groups as [$size, $w, $wJ]) {
        $q = intdiv($n, $size);
        if (!$q) continue;
        $n %= $size;
        $count = $q === 1 ? ($size === 1000 ? '' : 'ஒரு') : ($q >= 1000 ? tamil_number_words($q) : $three($q));
        $parts[] = trim($count . ' ' . ($n ? $wJ : $w));
    }
    if ($n) $parts[] = $three($n);
    return implode(' ', $parts);
}

/** Fonts pango draws with: the bill language's own first, then Tamil and the rest (fontconfig finds any other letters). */
function pdf_pango_fonts(): string
{
    $f = function_exists('lang_font') ? lang_font(bill_lang()) : '';
    return implode(', ', array_unique(array_filter([$f, 'Lohit Tamil', 'Noto Sans Tamil', 'Noto Sans', 'DejaVu Sans'])));
}

/** Text in letters dompdf can't join (Tamil, Hindi, Arabic, Chinese …) drawn as a picture that scales with the text around it (height in em). */
function pdf_tamil_img(string $s, bool $bold, string $color): string
{
    static $cache = [];
    $key = md5("v4|" . pdf_pango_fonts() . "|$s|$bold|$color");
    if (isset($cache[$key])) return $cache[$key];
    $ref = 10.0;   // drawn at 10 pt, then sized in em
    $px = 2.5;     // pixels per pt at 10 pt (labels print at 6-9 pt: about 200-300 dpi, sharp on paper, small files)
    // drawn words are kept on disk: the same labels come back on every bill
    $dir = sys_get_temp_dir() . '/vendhan-pdf-ta';
    $file = "$dir/$key.json";
    $hit = is_file($file) ? json_decode((string) @file_get_contents($file), true) : null;
    try {
        if (!is_array($hit)) {
            if (!class_exists('Imagick')) throw new RuntimeException('no Imagick');
            $im = new Imagick();
            $im->setResolution($px * 72, $px * 72);
            $im->setBackgroundColor(new ImagickPixel('transparent'));
            $im->readImage('pango:<span font="' . pdf_pango_fonts() . ' ' . $ref . '"' . ($bold ? ' weight="bold"' : '')
                . ' foreground="' . preg_replace('/[^#0-9a-fA-F]/', '', $color) . '">' . htmlspecialchars($s, ENT_XML1 | ENT_QUOTES, 'UTF-8') . '</span>');
            // crop only left / right: every word keeps the same height, so words line up on one baseline
            $H = $im->getImageHeight();
            $t = clone $im; $t->trimImage(0); $g = $t->getImagePage(); $tw = $t->getImageWidth(); $t->clear();
            $im->cropImage($tw, $H, max(0, (int) $g['x']), 0);
            $im->setImagePage(0, 0, 0, 0);
            $im->quantizeImage(16, Imagick::COLORSPACE_SRGB, 0, false, false);   // 16 colours + alpha: small, quick for dompdf
            $im->setImageFormat('png8');
            $hit = ['png' => base64_encode($im->getImageBlob()), 'w' => $im->getImageWidth() / $px / $ref, 'h' => $H / $px / $ref];   // size in em
            $im->clear();
            if (is_dir($dir) || @mkdir($dir, 0777, true)) @file_put_contents($file, json_encode($hit), LOCK_EX);
        }
        $out = '<img src="data:image/png;base64,' . $hit['png'] . '" style="width:' . round($hit['w'], 3) . 'em; height:' . round($hit['h'], 3)
             . 'em; vertical-align:-' . round($hit['h'] * 0.28, 3) . 'em; margin:0 0.08em" alt="">';
    } catch (Throwable $e) {
        $out = e($s);
    }
    return $cache[$key] = $out;
}

/** Simple selectors of the bill CSS: [[parts], specificity, order, decl] — only colour and weight are needed. */
function pdf_lang_css_rules(string $css): array
{
    $rules = [];
    $css = preg_replace('~/\*.*?\*/~s', '', $css);
    $css = preg_replace('/@(page|media)[^{]*\{(?:[^{}]|\{[^}]*\})*\}/', '', $css);
    if (!preg_match_all('/([^{}]+)\{([^}]*)\}/', $css, $m, PREG_SET_ORDER)) return [];
    foreach ($m as $order => [, $sels, $body]) {
        $decl = [];
        if (preg_match('/(?:^|;)\s*color\s*:\s*([^;]+)/i', $body, $c)) $decl['color'] = trim($c[1]);
        if (preg_match('/font-weight\s*:\s*([^;]+)/i', $body, $w)) $decl['bold'] = in_array(trim($w[1]), ['bold', '600', '700', '800', '900'], true);
        if (!$decl) continue;
        foreach (explode(',', $sels) as $sel) {
            $sel = trim(preg_replace('/:[a-z-]+(\([^)]*\))?/', '', $sel));
            if ($sel === '' || preg_match('/[>+~\[]/', $sel)) continue;
            $parts = []; $spec = 0;
            foreach (preg_split('/\s+/', $sel) as $p) {
                if (!preg_match('/^([a-z0-9]*)((?:\.[\w-]+)*)$/i', $p, $pm)) continue 2;
                $cls = array_values(array_filter(explode('.', $pm[2])));
                $parts[] = [strtolower($pm[1]), $cls];
                $spec += count($cls) * 10 + ($pm[1] !== '' ? 1 : 0);
            }
            $rules[] = [$parts, $spec, $order, $decl];
        }
    }
    usort($rules, fn($a, $b) => [$a[1], $a[2]] <=> [$b[1], $b[2]]);
    return $rules;
}

function pdf_lang_match_simple($el, array $p): bool
{
    [$tag, $cls] = $p;
    if ($tag !== '' && strtolower($el->localName) !== $tag) return false;
    if ($cls) {
        $have = preg_split('/\s+/', trim((string) $el->getAttribute('class')));
        foreach ($cls as $c) if (!in_array($c, $have, true)) return false;
    }
    return true;
}

/** Does $el match the descendant selector $parts? */
function pdf_lang_match($el, array $parts): bool
{
    $i = count($parts) - 1;
    if (!pdf_lang_match_simple($el, $parts[$i])) return false;
    $i--;
    for ($a = $el->parentElement; $a !== null && $i >= 0; $a = $a->parentElement) {
        if (pdf_lang_match_simple($a, $parts[$i])) $i--;
    }
    return $i < 0;
}

/** Translate and draw Tamil in a subtree. $st = inherited ['color' => …, 'bold' => bool]. */
function pdf_lang_walk($node, array $st, array $rules): void
{
    $kids = [];
    for ($c = $node->firstChild; $c !== null; $c = $c->nextSibling) $kids[] = $c;
    foreach ($kids as $c) {
        if ($c instanceof Dom\Element) {
            $tag = strtolower($c->localName);
            if (in_array($tag, ['style', 'script', 'img', 'svg', 'head', 'title'], true)) continue;
            $s = $st;
            if (in_array($tag, ['b', 'strong', 'th', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6'], true)) $s['bold'] = true;
            foreach ($rules as [$parts, , , $decl]) if (pdf_lang_match($c, $parts)) $s = array_merge($s, $decl);
            $inline = (string) $c->getAttribute('style');
            if (preg_match('/(?:^|;)\s*color\s*:\s*([^;]+)/i', $inline, $m)) $s['color'] = trim($m[1]);
            if (preg_match('/font-weight\s*:\s*([^;]+)/i', $inline, $m)) $s['bold'] = in_array(trim($m[1]), ['bold', '600', '700', '800', '900'], true);
            $s['no'] = $st['no'] || $c->getAttribute('translate') === 'no';
            pdf_lang_walk($c, $s, $rules);
            continue;
        }
        if (!$c instanceof Dom\Text) continue;
        $raw = $c->data;
        $k = lang_key($raw);
        if ($k === '' || !preg_match('/\pL/u', $k)) continue;
        $ta = $st['no'] ? null : pdf_lang_lookup($k);
        if ($ta === '') { $c->parentNode->removeChild($c); continue; }
        $text = $ta ?? $k;
        if (!pdf_needs_picture($text)) continue;
        // keep the outer spaces as text; the words become a picture
        preg_match('/^\s*/u', $raw, $lead); preg_match('/\s*$/u', $raw, $trail);
        $color = preg_match('/^#[0-9a-f]{3,6}$/i', $st['color']) ? $st['color'] : (strtolower($st['color']) === 'white' ? '#ffffff' : '#111111');
        $frag = $c->ownerDocument->createDocumentFragment();
        if ($lead[0] !== '') $frag->appendChild($c->ownerDocument->createTextNode($lead[0]));
        $tmp = $c->ownerDocument->createElement('span');
        // a picture cannot wrap: long texts are drawn word by word so dompdf can break the line between them
        $words = mb_strlen($text) > 28 ? preg_split('/\s+/u', $text) : [$text];
        $tmp->innerHTML = implode(' ', array_map(fn($w) => pdf_tamil_img($w, (bool) $st['bold'], $color), $words));
        while ($tmp->firstChild) $frag->appendChild($tmp->firstChild);
        if ($trail[0] !== '') $frag->appendChild($c->ownerDocument->createTextNode($trail[0]));
        $c->parentNode->replaceChild($frag, $c);
    }
}

/** The bill HTML in the bill language (unchanged in English). */
function pdf_lang_html(string $html): string
{
    if (bill_lang() === 'en' || $html === '') return $html;
    try {
        $doc = Dom\HTMLDocument::createFromString($html, LIBXML_NOERROR, 'UTF-8');
        $css = '';
        foreach ($doc->getElementsByTagName('style') as $st) $css .= $st->textContent . "\n";
        $rules = pdf_lang_css_rules($css);
        $base = ['color' => '#111111', 'bold' => false, 'no' => false];
        foreach ($rules as [$parts, , , $decl]) if (count($parts) === 1 && $parts[0][0] === 'body' && !$parts[0][1]) $base = array_merge($base, $decl);
        if ($doc->body) pdf_lang_walk($doc->body, $base, $rules);
        return $doc->saveHtml();
    } catch (Throwable $e) {
        error_log('pdf_lang_html: ' . $e->getMessage());
        return $html;
    }
}
