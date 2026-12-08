<?php
/**
 * Language switch: lang.php?to=<code>&back=<this page> (any language of the shop). Remembers the choice in a cookie for a year
 * (this browser, website and admin alike) and goes back to the page. See includes/lang.php.
 */
require_once __DIR__ . '/includes/functions.php';

$to = (string) ($_GET['to'] ?? '');
if (isset(langs_menu()[$to])) {
    setcookie(LANG_COOKIE, $to, ['expires' => time() + 365 * 86400, 'path' => BASE_URL, 'samesite' => 'Lax', 'httponly' => false]);
}
// only come back to a page of this app (no open redirect)
$back = (string) ($_GET['back'] ?? '');
if ($back === '' || !str_starts_with($back, BASE_URL) || str_starts_with($back, '//') || preg_match('/[\r\n]/', $back)) $back = BASE_URL;
header('Location: ' . $back);
exit;
