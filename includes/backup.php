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
