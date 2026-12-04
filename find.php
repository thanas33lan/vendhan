<?php
/**
 * Sign in with an email (includes/login_directory.php).
 *   Every copy / company:   ?a=has&email=…            {has, shop}   — asked by the directory only
 *   The directory (billora): ?a=find&email=…           {ok, shops: [{base, name}]}   — the app's first sign-in step
 *                            POST a=sync email, site    a shop's email changed: the directory checks it at that site
 *                            ?a=taken&email=…&site=…    {taken, shop}  — before a shop saves a user's email
 * JSON, any origin (the app calls it). No passwords here: the shop checks those itself.
 */
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/login_directory.php';
if (login_dir_is_here()) require_once __DIR__ . '/includes/companies.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('Access-Control-Allow-Origin: *');
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') { header('Access-Control-Allow-Headers: Content-Type'); exit; }

$a = (string) ($_POST['a'] ?? $_GET['a'] ?? '');
$email = login_email_norm((string) ($_POST['email'] ?? $_GET['email'] ?? ''));
$say = function (array $d, int $code = 200): never { http_response_code($code); echo json_encode($d, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE); exit; };

try {
    if ($a === 'has') {
        $shop = login_dir_has_here($email);
        $say(['ok' => true, 'has' => $shop !== null, 'shop' => $shop]);
    }
    if (!login_dir_is_here() || (function_exists('tenant') && tenant() !== '')) $say(['ok' => false, 'error' => 'Not here.'], 404);

    if ($a === 'find') {
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) $say(['ok' => false, 'error' => 'Enter your email address.'], 400);
        login_dir_table();
        $ip = substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45);
        q("DELETE FROM login_find_hits WHERE at < NOW() - INTERVAL 1 DAY");
        if ((int) scalar("SELECT COUNT(*) FROM login_find_hits WHERE ip = ? AND at > NOW() - INTERVAL 15 MINUTE", [$ip]) >= 20) {
            $say(['ok' => false, 'error' => 'Too many tries. Wait 15 minutes, or sign in with your shop address.'], 429);
        }
        q("INSERT INTO login_find_hits (ip) VALUES (?)", [$ip]);
        $shops = login_dir_find($email);
        if (!$shops) $say(['ok' => false, 'error' => 'No shop signs in with this email. Check it, or sign in with your shop address.'], 404);
        $say(['ok' => true, 'shops' => $shops]);
    }
    if ($a === 'sync' && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
        $say(login_dir_check($email, (string) ($_POST['site'] ?? '')));
    }
    if ($a === 'taken') {
        $other = filter_var($email, FILTER_VALIDATE_EMAIL) ? login_dir_taken_here($email, (string) ($_GET['site'] ?? '')) : null;
        $say(['ok' => true, 'taken' => $other !== null, 'shop' => $other]);
    }
    $say(['ok' => false, 'error' => 'Unknown request.'], 400);
} catch (Throwable $e) {
    error_log('find.php: ' . $e->getMessage());
    $say(['ok' => false, 'error' => 'Something went wrong. Sign in with your shop address.'], 500);
}
