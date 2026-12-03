<?php
/**
 * The licence server reading the multi-company copy's database (billora.codewemedia.com):
 * BILLORA_DB_NAME, BILLORA_DB_USER, BILLORA_DB_PASS (BILLORA_DB_HOST) in config/local.php.
 * Used by Licence Customers (admin/licence/customers.php) and Website Questions (admin/licence/questions.php).
 */

/** The billora copy's database (null + $err when not set up / not reachable). */
function billora_pdo(?string &$err = null): ?PDO
{
    static $pdo = null;
    if ($pdo) return $pdo;
    if (!defined('BILLORA_DB_NAME') || BILLORA_DB_NAME === '') { $err = 'Add BILLORA_DB_NAME, BILLORA_DB_USER and BILLORA_DB_PASS (the billora copy\'s database) to config/local.php of this site.'; return null; }
    try {
        $pdo = new PDO(sprintf('mysql:host=%s;dbname=%s;charset=utf8mb4', billora_db_cfg()['host'], BILLORA_DB_NAME), billora_db_cfg()['user'], billora_db_cfg()['pass'],
                       [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
        $pdo->exec("SET time_zone = " . $pdo->quote(date('P')));   // same clock as the billora copy (includes/db.php): NOW() agrees
        return $pdo;
    } catch (Throwable $e) { $err = 'Could not read the billora database: ' . $e->getMessage(); return null; }
}
function billora_db_cfg(): array
{
    return ['host' => defined('BILLORA_DB_HOST') ? BILLORA_DB_HOST : 'localhost', 'port' => 3306, 'name' => BILLORA_DB_NAME,
            'user' => defined('BILLORA_DB_USER') ? BILLORA_DB_USER : '', 'pass' => defined('BILLORA_DB_PASS') ? BILLORA_DB_PASS : ''];
}
