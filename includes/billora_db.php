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

/** Days a Billora trial runs from its start (trial_days() on the Billora copy). */
function billora_trial_days(): int { return max(1, (int) (defined('BILLORA_TRIAL_DAYS') ? BILLORA_TRIAL_DAYS : 14)); }

/**
 * More trial days for one Billora company: counted from the end of its trial, or from now when the trial is over already.
 * The trial has no end date of its own, so its start (setting demo_started_at) is moved. Returns the new end (timestamp).
 */
function billora_trial_extend(PDO $bdb, string $code, int $days): int
{
    if (!preg_match('/^[a-z0-9]{3,20}$/', $code)) throw new RuntimeException('Bad company code.');
    if ($days < 1 || $days > 90) throw new RuntimeException('Give 1 to 90 days.');
    $st = $bdb->prepare("SELECT created_at FROM companies WHERE code = ?"); $st->execute([$code]);
    $made = $st->fetchColumn();
    if (!$made) throw new RuntimeException("No company with the code \"$code\".");
    $s = [];
    foreach ($bdb->query("SELECT k, v FROM `c_{$code}_settings` WHERE k IN ('demo_started_at','licence_token')")->fetchAll(PDO::FETCH_ASSOC) as $r) $s[$r['k']] = (string) $r['v'];
    if (($s['licence_token'] ?? '') !== '') throw new RuntimeException('This company has a licence key, so it has no trial to extend.');
    $len = billora_trial_days() * 86400;
    $end = max(time(), (strtotime($s['demo_started_at'] ?? '') ?: strtotime((string) $made)) + $len) + $days * 86400;
    $bdb->prepare("INSERT INTO `c_{$code}_settings` (k, v) VALUES ('demo_started_at', ?) ON DUPLICATE KEY UPDATE v = VALUES(v)")->execute([date('Y-m-d H:i:s', $end - $len)]);
    return $end;
}
