<?php
/**
 * Database backups: gzipped mysqldump files under BACKUP_DIR (outside the web root, never in git).
 *
 *   BACKUP_DIR/daily/vendhan_2026-11-13_2300.sql.gz      every night (tools/backup.php from cron), kept BACKUP_KEEP_DAYS
 *   BACKUP_DIR/monthly/vendhan_2026-11.sql.gz            first backup of each month, kept BACKUP_KEEP_MONTHS
 *   BACKUP_DIR/manual/vendhan_<label>_<date>.sql.gz      before migrations / on request, never pruned automatically
 *
 * Restore:  gunzip -c <file> | mysql -u <user> -p <database>
 */
require_once __DIR__ . '/../config/config.php';

/**
 * Dump the whole database to a .sql.gz file and verify it. Returns the file path; throws on any failure
 * (a half-written file is never left behind).
 */
function backup_database(string $kind = 'daily', ?string $label = null): string
{
    $kind = in_array($kind, ['daily', 'manual'], true) ? $kind : 'daily';
    $dir = rtrim(BACKUP_DIR, '/') . '/' . $kind;
    if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) throw new RuntimeException("Cannot create backup folder $dir");

    $label = $label !== null ? trim(preg_replace('/[^A-Za-z0-9_-]+/', '_', $label), '_') : '';
    $name = DB_NAME . ($label !== '' ? '_' . $label : '') . '_' . date('Y-m-d_Hi');
    $file = "$dir/$name.sql.gz";
    for ($n = 2; file_exists($file); $n++) $file = "$dir/{$name}_$n.sql.gz";
    $tmp = $file . '.part';

    if (!backup_can_exec()) {   // shared hosting (Hostinger …): exec() is switched off — dump through PHP instead
        try {
            backup_dump_php($tmp);
            if (!str_contains(backup_gz_tail($tmp), 'Dump completed')) throw new RuntimeException('Backup file is incomplete');
            chmod($tmp, 0600);
            rename($tmp, $file);
        } finally {
            if (is_file($tmp)) @unlink($tmp);
        }
        return $file;
    }

    // password goes through a private options file, never on the command line (visible in `ps`)
    $cnf = tempnam(sys_get_temp_dir(), 'vbk');
    chmod($cnf, 0600);
    file_put_contents($cnf, sprintf("[client]\nuser=%s\npassword=\"%s\"\nhost=%s\nport=%d\n",
        DB_USER, addcslashes(DB_PASS, "\\\""), DB_HOST, DB_PORT));
    try {
        $cmd = sprintf('set -o pipefail; mysqldump --defaults-extra-file=%s --single-transaction --quick --routines --triggers --events '
            . '--hex-blob --default-character-set=utf8mb4 --no-tablespaces %s | gzip -6 > %s',
            escapeshellarg($cnf), escapeshellarg(DB_NAME), escapeshellarg($tmp));
        exec('bash -c ' . escapeshellarg($cmd) . ' 2>&1', $out, $rc);
        if ($rc !== 0) throw new RuntimeException('mysqldump failed: ' . trim(implode(' ', $out)));
        // complete dump? mysqldump writes "-- Dump completed" as its last line
        $tail = shell_exec('gzip -dc ' . escapeshellarg($tmp) . ' | tail -c 200');
        if (!is_string($tail) || !str_contains($tail, 'Dump completed')) throw new RuntimeException('Backup file is incomplete');
        chmod($tmp, 0600);
        rename($tmp, $file);
    } finally {
        @unlink($cnf);
        if (is_file($tmp)) @unlink($tmp);
    }
    return $file;
}

/**
 * Keep the first backup of each month in monthly/, then delete daily dumps older than BACKUP_KEEP_DAYS
 * and monthly dumps older than BACKUP_KEEP_MONTHS. Returns the deleted file names.
 */
function backup_rotate(?string $latest = null): array
{
    $base = rtrim(BACKUP_DIR, '/');
    if ($latest && is_file($latest)) {
        $monthly = "$base/monthly/" . DB_NAME . '_' . date('Y-m') . '.sql.gz';
        if (!is_file($monthly)) {
            if (!is_dir("$base/monthly")) @mkdir("$base/monthly", 0700, true);
            @copy($latest, $monthly) && @chmod($monthly, 0600);
        }
    }
    $deleted = [];
    $prune = function (string $glob, int $maxAge) use (&$deleted) {
        foreach (glob($glob) ?: [] as $f) {
            if (filemtime($f) < time() - $maxAge && @unlink($f)) $deleted[] = basename($f);
        }
    };
    $prune("$base/daily/*.sql.gz", max(1, (int) BACKUP_KEEP_DAYS) * 86400);
    $prune("$base/monthly/*.sql.gz", max(1, (int) BACKUP_KEEP_MONTHS) * 31 * 86400);
    return $deleted;
}

/** Can this PHP run mysqldump (exec / shell_exec allowed and mysqldump + gzip installed)? */
function backup_can_exec(): bool
{
    static $ok = null;
    if ($ok !== null) return $ok;
    $off = array_map('trim', explode(',', strtolower((string) ini_get('disable_functions'))));
    if (!function_exists('exec') || !function_exists('shell_exec') || in_array('exec', $off, true) || in_array('shell_exec', $off, true)) return $ok = false;
    @exec('command -v mysqldump && command -v gzip', $o, $rc);
    return $ok = $rc === 0 && count($o) === 2;
}

/** The last bytes of a .gz file, uncompressed (to check "-- Dump completed"). */
function backup_gz_tail(string $file, int $bytes = 300): string
{
    $gz = gzopen($file, 'rb');
    if (!$gz) return '';
    $tail = '';
    while (!gzeof($gz)) { $tail = substr($tail . gzread($gz, 1 << 16), -$bytes); }
    gzclose($gz);
    return $tail;
}

/**
 * Dump the database with PHP only (no mysqldump): tables (structure + rows) and views, in one consistent snapshot,
 * as a gzipped .sql file that restores like a mysqldump file:  gunzip -c <file> | mysql -u <user> -p <database>
 * Binary columns are written as hex; rows are read unbuffered, so big tables do not fill the memory.
 */
function backup_dump_php(string $gzFile, ?array $db = null, string $prefix = '', string $tail = ''): void
{
    // $db = ['host', 'port', 'name', 'user', 'pass'] of another database (default: this copy's);
    // $prefix: only tables whose name starts with it (one company of a multi-company copy); $tail: SQL added at the end
    $db ??= ['host' => DB_HOST, 'port' => DB_PORT, 'name' => DB_NAME, 'user' => DB_USER, 'pass' => DB_PASS];
    $pdo = new PDO(sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $db['host'], (int) ($db['port'] ?? 3306), $db['name']), $db['user'], $db['pass'],
                   [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::MYSQL_ATTR_USE_BUFFERED_QUERY => false]);
    $pdo->exec("SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ");
    $pdo->exec("START TRANSACTION WITH CONSISTENT SNAPSHOT");
    $gz = gzopen($gzFile, 'wb6');
    if (!$gz) throw new RuntimeException("Cannot write $gzFile");
    $w = function (string $s) use ($gz) { if (gzwrite($gz, $s) === false) throw new RuntimeException('Cannot write the backup file'); };
    $q = fn(string $sql) => $pdo->query($sql)->fetchAll(PDO::FETCH_NUM);
    $id = fn(string $n) => '`' . str_replace('`', '``', $n) . '`';
    try {
        $w("-- Database backup made by PHP (" . $db['name'] . ($prefix !== '' ? ", tables $prefix*" : '') . ") on " . date('Y-m-d H:i:s') . "\n-- Restore: gunzip -c <file> | mysql -u <user> -p <database>\n\n"
         . "/*!40101 SET NAMES utf8mb4 */;\n/*!40014 SET @OLD_FOREIGN_KEY_CHECKS=@@FOREIGN_KEY_CHECKS, FOREIGN_KEY_CHECKS=0 */;\n"
         . "/*!40101 SET @OLD_SQL_MODE=@@SQL_MODE, SQL_MODE='NO_AUTO_VALUE_ON_ZERO' */;\n/*!40103 SET @OLD_TIME_ZONE=@@TIME_ZONE, TIME_ZONE='+00:00' */;\n\n");
        $pdo->exec("SET time_zone = '+00:00'");   // TIMESTAMP values written as stored
        $tables = $views = [];
        foreach ($q("SHOW FULL TABLES") as [$name, $type]) {
            if ($prefix !== '' && !str_starts_with($name, $prefix)) continue;
            if ($type === 'VIEW') $views[] = $name; else $tables[] = $name;
        }
        foreach ($tables as $t) {
            $create = $q("SHOW CREATE TABLE " . $id($t))[0][1];
            $w("--\n-- Table " . $t . "\n--\nDROP TABLE IF EXISTS " . $id($t) . ";\n" . $create . ";\n");
            // which columns are binary (written as hex) / numeric (written bare)
            $cols = [];
            foreach ($q("SHOW COLUMNS FROM " . $id($t)) as $c) {
                $type = strtolower($c[1]);
                $cols[] = preg_match('/blob|binary/', $type) ? 'bin' : (preg_match('/^(tinyint|smallint|mediumint|int|bigint|decimal|float|double|bit)/', $type) ? 'num' : 'str');   // BIT comes back as a number
            }
            $st = $pdo->query("SELECT * FROM " . $id($t));
            $batch = []; $size = 0; $head = "INSERT INTO " . $id($t) . " VALUES\n";
            while (($row = $st->fetch(PDO::FETCH_NUM)) !== false) {
                $vals = [];
                foreach ($row as $i => $v) {
                    $vals[] = $v === null ? 'NULL' : match ($cols[$i] ?? 'str') {
                        'bin' => $v === '' ? "''" : '0x' . bin2hex($v),
                        'num' => is_numeric($v) ? (string) $v : $pdo->quote((string) $v),
                        default => $pdo->quote((string) $v),
                    };
                }
                $line = '(' . implode(',', $vals) . ')';
                $batch[] = $line; $size += strlen($line);
                if ($size > 1000000 || count($batch) >= 500) { $w($head . implode(",\n", $batch) . ";\n"); $batch = []; $size = 0; }
            }
            $st->closeCursor();
            if ($batch) $w($head . implode(",\n", $batch) . ";\n");
            $w("\n");
        }
        foreach ($views as $v) {
            $create = preg_replace('/\sDEFINER=`[^`]*`@`[^`]*`/', '', $q("SHOW CREATE VIEW " . $id($v))[0][1]);
            $w("DROP VIEW IF EXISTS " . $id($v) . ";\n" . $create . ";\n\n");
        }
        if ($tail !== '') $w($tail . "\n\n");
        $w("/*!40103 SET TIME_ZONE=@OLD_TIME_ZONE */;\n/*!40101 SET SQL_MODE=@OLD_SQL_MODE */;\n/*!40014 SET FOREIGN_KEY_CHECKS=@OLD_FOREIGN_KEY_CHECKS */;\n\n"
         . "-- Dump completed on " . date('Y-m-d H:i:s') . "\n");
        $pdo->exec("COMMIT");
    } finally {
        gzclose($gz);
    }
}

