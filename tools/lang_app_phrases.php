<?php
/**
 * Makes lang/app.txt: every text the Billora app shows (mobile/www/app.js) and the messages of its API
 * (admin/api/mobile.php, includes/mobile_settings.php), one per line. The language packs translate these
 * (includes/lang_world.php lang_source_phrases). Run after changing the app:  php tools/lang_app_phrases.php
 *
 * The app's texts are found in its strings and templates: the text between HTML tags, placeholder / title /
 * aria-label values, and plain strings that read like a sentence or a label. A ${…} inside a text becomes {x}
 * (the app matches it to any value). Code-like strings (keys, CSS, URLs) are left out.
 */
if (PHP_SAPI !== 'cli') exit("Run from the command line.\n");
$root = dirname(__DIR__);

/** All string / template literals of a JS source: [text with \0 where ${…} was, kind] — templates also give their ${…} insides. */
function js_literals(string $src): array
{
    $out = [];
    $n = strlen($src); $i = 0; $prev = '';   // prev = last significant char (regex or divide?)
    while ($i < $n) {
        $c = $src[$i];
        if ($c === '/' && ($src[$i + 1] ?? '') === '/') { $e = strpos($src, "\n", $i); $i = $e === false ? $n : $e; continue; }
        if ($c === '/' && ($src[$i + 1] ?? '') === '*') { $e = strpos($src, '*/', $i + 2); $i = $e === false ? $n : $e + 2; continue; }
        if ($c === '/' && ($prev === '' || strpos('(,=:[!&|?{};+-*%<>~^', $prev) !== false || preg_match('/(return|typeof|case|in|of)\s*$/', substr($src, max(0, $i - 8), 8)))) {
            // a regex literal: skip it (with its [classes])
            $j = $i + 1; $cls = false;
            while ($j < $n) { $d = $src[$j]; if ($d === '\\') { $j += 2; continue; } if ($d === '[') $cls = true; elseif ($d === ']') $cls = false; elseif ($d === '/' && !$cls) break; elseif ($d === "\n") break; $j++; }
            $i = $j + 1; while ($i < $n && ctype_alpha($src[$i])) $i++; $prev = 'x'; continue;
        }
        if ($c === '"' || $c === "'") {
            $j = $i + 1; $s = '';
            while ($j < $n && $src[$j] !== $c) { if ($src[$j] === '\\') { $s .= $src[$j + 1] ?? ''; $j += 2; continue; } if ($src[$j] === "\n") break; $s .= $src[$j]; $j++; }
            $out[] = [$s, 'str']; $i = $j + 1; $prev = 'x'; continue;
        }
        if ($c === '`') { [$s, $i, $inner] = js_template($src, $i + 1); $out[] = [$s, 'tpl']; foreach ($inner as $x) $out[] = $x; $prev = 'x'; continue; }
        if (!ctype_space($c)) $prev = $c;
        $i++;
    }
    return $out;
}

/** A template from $i (after the backtick): [text with \0 for each ${…}, index after the closing backtick, literals inside ${…}]. */
function js_template(string $src, int $i): array
{
    $n = strlen($src); $s = ''; $inner = [];
    while ($i < $n) {
        $c = $src[$i];
        if ($c === '\\') { $s .= $src[$i + 1] ?? ''; $i += 2; continue; }
        if ($c === '`') return [$s, $i + 1, $inner];
        if ($c === '$' && ($src[$i + 1] ?? '') === '{') {
            // the expression up to its closing brace (strings and templates inside it are skipped over, and collected)
            $j = $i + 2; $depth = 1; $start = $j;
            while ($j < $n && $depth > 0) {
                $d = $src[$j];
                if ($d === '`') { [$t, $j, $in2] = js_template($src, $j + 1); $inner[] = [$t, 'tpl']; foreach ($in2 as $x) $inner[] = $x; continue; }
                if ($d === '"' || $d === "'") { $k = $j + 1; $t = ''; while ($k < $n && $src[$k] !== $d) { if ($src[$k] === '\\') { $t .= $src[$k + 1] ?? ''; $k += 2; continue; } $t .= $src[$k]; $k++; } $inner[] = [$t, 'str']; $j = $k + 1; continue; }
                if ($d === '{') $depth++; elseif ($d === '}') $depth--;
                $j++;
            }
            $s .= "\0"; $i = $j; continue;
        }
        $s .= $c; $i++;
    }
    return [$s, $n, $inner];
}

/** Does this read like words a person sees (not a key, CSS, a URL or code)? */
function looks_like_text(string $t): bool
{
    $t = trim($t);
    if ($t === '' || mb_strlen($t) > 400 || !preg_match('/[A-Za-z]{2}/', $t)) return false;
    if (preg_match('~(://|#/|=>|\(\)|;\s|^\.|\.(png|jpe?g|svg|js|css|php|pdf)\b|rgba?\(|\bvar\(--|px\b|^[\w-]+:\s*[\w#(-]|data:image|&&|\|\||===|\bfunction\b|\$\{)~', $t)) return false;
    if (preg_match('/^[a-z0-9_.\-\/]+$/', $t)) return false;            // keys, ids, css classes, paths
    if (preg_match('/[=<>&`]|\)\}|\$\(|\.join|^[,)\]?;:]|\(\{|\}\)/', $t)) return false;   // pieces of code
    if (preg_match('/^[#\[.]/', $t) || preg_match('/^[\w-]+\[/', $t)) return false;   // CSS selectors, colours (#fff, [data-x], .cls)
    if (preg_match('/^[A-Z0-9_]+$/', $t) && strlen($t) > 4) return false; // CONSTANTS
    if (preg_match('/^[a-z][a-zA-Z]+$/', $t)) return false;                // camelCase identifiers
    if (preg_match('/^[\w-]+(\s+[\w-]+)*$/', $t) && !preg_match('/[A-Z]/', $t) && str_contains($t, '-')) return false;   // "btn light sm"
    if (preg_match('/^(?:[a-z-]+\s){1,}[a-z-]+$/', $t) && preg_match('/\b(btn|card|row|grow|light|sm|muted|small|field|chip|icon|sheet|pic|wrap|list)\b/', $t)) return false;
    return true;
}

$set = [];
$add = function (string $t) use (&$set) {
    $t = trim(preg_replace('/\s+/u', ' ', $t));
    $t = trim($t, " \t·|");
    if (preg_match('/\)\}([A-Z][^`]*)$/', $t, $m)) $t = $m[1];   // "${ic('bell')}Morning …" read from the wrong side: keep the words
    if (!looks_like_text($t)) return;
    // ${…} → {x}; a text that is only placeholders is no text
    $k = 0;
    $t = preg_replace_callback('/\x00/', function () use (&$k) { return '{x' . (++$k) . '}'; }, $t);
    if (!preg_match('/[A-Za-z]{2}/', preg_replace('/\{x\d+\}/', '', $t))) return;
    $set[$t] = true;
};

$js = file_get_contents("$root/mobile/www/app.js") . "\n" . file_get_contents("$root/mobile/www/crop.js") . "\n" . file_get_contents("$root/mobile/www/scan.js") . "\n" . file_get_contents("$root/mobile/www/ui.js") . "\n" . file_get_contents("$root/mobile/www/learn.js") . "\n" . file_get_contents("$root/mobile/www/payin.js")
    . "\n" . file_get_contents("$root/mobile/www/menu.js") . "\n" . file_get_contents("$root/mobile/www/designs.js") . "\n" . file_get_contents("$root/mobile/www/poster.js") . "\n" . file_get_contents("$root/mobile/www/dialog.js")
    . "\n" . file_get_contents("$root/mobile/www/pick.js") . "\n" . file_get_contents("$root/mobile/www/bank.js") . "\n" . file_get_contents("$root/mobile/www/money_acc.js");
foreach (js_literals($js) as [$s, $kind]) {
    $hasTag = (bool) preg_match('/<[a-zA-Z\/!]/', $s);
    if ($hasTag || $kind === 'tpl') {
        // attribute values people see
        if (preg_match_all('/\b(?:placeholder|title|aria-label|alt)="([^"]*)"/', $s, $m)) foreach ($m[1] as $v) $add($v);
        // the text between tags
        foreach (preg_split('/<[^>]*>/', $s) as $chunk) $add($chunk);
    } else {
        $add($s);
    }
}
// messages of the app's API
foreach (["$root/admin/api/mobile.php", "$root/includes/mobile_settings.php", "$root/includes/mobile_orders.php", "$root/includes/mobile_home.php"] as $f) {
    $php = (string) file_get_contents($f);
    if (preg_match_all("/(?:fail|toast)\\(\\s*'((?:[^'\\\\]|\\\\.)*)'/", $php, $m)) foreach ($m[1] as $v) $add(stripslashes($v));
    if (preg_match_all("/'(?:message|error|label|warn|hint)'\\s*=>\\s*'((?:[^'\\\\]|\\\\.)*)'/", $php, $m)) foreach ($m[1] as $v) $add(stripslashes($v));
}
$list = array_keys($set);
sort($list, SORT_STRING | SORT_FLAG_CASE);
file_put_contents("$root/lang/app.txt", "# Texts of the Billora app — made by tools/lang_app_phrases.php (do not edit by hand)\n" . implode("\n", $list) . "\n");
echo count($list) . " texts → lang/app.txt\n";
