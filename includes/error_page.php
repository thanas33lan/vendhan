<?php
/**
 * One designed page for "not found", "not allowed", "session expired", "link expired" … on every site and company.
 * Needs no database (it also shows when the company or the database is the problem). JSON callers (the app, fetch)
 * get {ok:false, error} instead. Links: [label, href, primary?]; href 'back' = the browser's Back.
 *
 *   error_page(404, 'Page not found', 'The address may be mistyped …', [['Home', url('')], ['Go back', 'back']]);
 */
function error_page(int $code, string $title, string $text, array $links = [], string $icon = 'search'): never
{
    if (PHP_SAPI !== 'cli') while (ob_get_level() > 0) ob_end_clean();   // a page that already began (header.php buffers): show only this
    if (!headers_sent()) http_response_code($code);
    $json = str_contains($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json') || str_contains($_SERVER['SCRIPT_NAME'] ?? '', '/api/');
    if ($json) {
        if (!headers_sent()) header('Content-Type: application/json');
        exit(json_encode(['ok' => false, 'error' => $title . '. ' . $text], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }
    if (!headers_sent()) { header('Content-Type: text/html; charset=utf-8'); header('Cache-Control: no-store'); }
    $h = fn($s) => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
    $root = defined('BASE_URL') ? BASE_URL : '/';
    $site = defined('TENANT') && TENANT !== '' ? substr($root, 0, -strlen(TENANT) - 1) : $root;   // the copy's root (without /<code>/)
    $icons = [   // 24×24 outline icons
        'search' => '<circle cx="11" cy="11" r="7"/><path d="M21 21l-4.3-4.3M8.5 11h5"/>',
        'lock'   => '<rect x="4" y="10" width="16" height="11" rx="2"/><path d="M8 10V7a4 4 0 018 0v3M12 15v2"/>',
        'clock'  => '<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/>',
        'shop'   => '<path d="M3 9l1.5-5h15L21 9M4 9v11h16V9M3 9h18M9 20v-6h6v6"/>',
        'link'   => '<path d="M10 14a4 4 0 005.7 0l3-3a4 4 0 00-5.7-5.7l-1 1M14 10a4 4 0 00-5.7 0l-3 3a4 4 0 005.7 5.7l1-1"/><path d="M4 4l16 16"/>',
        'alert'  => '<path d="M12 3l9.5 17H2.5L12 3z"/><path d="M12 10v4M12 17h.01"/>',
    ];
    $btns = '';
    foreach ($links as $l) {
        [$label, $href] = $l;
        $cls = !empty($l[2]) ? 'btn pri' : 'btn';
        $btns .= $href === 'back'
            ? '<a class="' . $cls . '" href="' . $h($site) . '" onclick="if(history.length>1){history.back();return false}">' . $h($label) . '</a>'
            : '<a class="' . $cls . '" href="' . $h($href) . '">' . $h($label) . '</a>';
    }
    $logo = is_file(dirname(__DIR__) . '/assets/img/logo-default.png') ? '<img class="logo" src="' . $h($site) . 'assets/img/logo-default.png" alt="" width="22" height="22">' : '';
    exit('<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<meta name="robots" content="noindex"><title>' . $h($title) . '</title><link rel="icon" href="' . $h($site) . 'assets/img/favicon-32.png">'
        . '<style>
:root{--bg:#f3f6fc;--card:#fff;--txt:#14213d;--mut:#5b6785;--line:#e3e8f3;--pri:#1f3a8a;--pri-t:#fff;--soft:#e8eefc}
@media (prefers-color-scheme:dark){:root{--bg:#0d1424;--card:#141d31;--txt:#e7ecf7;--mut:#9aa6c2;--line:#26324d;--pri:#5b7cf0;--soft:#1c2a4a}}
*{box-sizing:border-box}html,body{margin:0;height:100%}
body{font:16px/1.55 system-ui,-apple-system,"Segoe UI",Roboto,sans-serif;color:var(--txt);background:var(--bg);
  background-image:radial-gradient(circle at 15% 10%,var(--soft),transparent 45%),radial-gradient(circle at 90% 90%,var(--soft),transparent 40%);
  display:flex;align-items:center;justify-content:center;padding:24px}
.card{width:100%;max-width:440px;background:var(--card);border:1px solid var(--line);border-radius:22px;padding:34px 30px 26px;text-align:center;
  box-shadow:0 20px 50px -24px rgba(20,33,61,.35)}
.ico{width:76px;height:76px;margin:0 auto 14px;border-radius:50%;background:var(--soft);display:flex;align-items:center;justify-content:center;color:var(--pri)}
.ico svg{width:36px;height:36px;fill:none;stroke:currentColor;stroke-width:1.8;stroke-linecap:round;stroke-linejoin:round}
.code{font-size:13px;font-weight:700;letter-spacing:.14em;color:var(--mut);margin-bottom:4px}
h1{font-size:23px;margin:0 0 8px;line-height:1.25}p{margin:0 0 22px;color:var(--mut)}
.btns{display:flex;flex-direction:column;gap:10px}
.btn{display:block;padding:12px 16px;border-radius:12px;border:1px solid var(--line);color:var(--txt);text-decoration:none;font-weight:600;background:var(--card)}
.btn:hover{border-color:var(--pri)}.btn.pri{background:var(--pri);border-color:var(--pri);color:var(--pri-t)}.btn.pri:hover{filter:brightness(1.08)}
.foot{margin-top:20px;font-size:12px;color:var(--mut);display:flex;align-items:center;justify-content:center;gap:8px}.logo{width:22px;height:22px;border-radius:6px}
</style></head><body><main class="card" role="main"><div class="ico"><svg viewBox="0 0 24 24" aria-hidden="true">' . ($icons[$icon] ?? $icons['alert']) . '</svg></div>'
        . '<div class="code">ERROR ' . $code . '</div><h1>' . $h($title) . '</h1><p>' . $h($text) . '</p>'
        . ($btns !== '' ? '<div class="btns">' . $btns . '</div>' : '')
        . '<div class="foot">' . $logo . '<span>' . $h(defined('APP_NAME') ? APP_NAME : 'Billora') . '</span></div>'
        . '</main></body></html>');
}

/** Standard links: the copy's home and sign-in (inside a company: its own). */
function error_links(bool $signIn = true): array
{
    $base = defined('BASE_URL') ? BASE_URL : '/';
    $out = [['Go to the home page', $base, true]];   // most visitors of a shop's website are its customers
    if ($signIn) $out[] = ['Sign in to billing', $base . 'admin/login'];
    $out[] = ['Go back', 'back'];
    return $out;
}
