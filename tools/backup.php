<?php
/**
 * Database backup (see includes/backup.php for the folder layout and how to restore).
 *
 *   php tools/backup.php                  daily backup + clean-up of old ones (what cron runs every night)
 *   php tools/backup.php --label=NAME     one-off backup into manual/ (kept until you delete it)
 *   php tools/backup.php --list           show existing backups
 *
 * Cron (crontab -e), every night at 11 PM:
 *   0 23 * * * /usr/bin/php /var/www/vendhan/tools/backup.php >> /home/<user>/vendhan-backups/backup.log 2>&1
 * Shared hosting (Hostinger …): add the same command in the control panel (hPanel → Advanced → Cron Jobs). There
 * PHP may not run mysqldump (exec() switched off) — the backup is then made through PHP, same .sql.gz file.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/../includes/backup.php';

$opt = [];
foreach (array_slice($argv, 1) as $a) if (preg_match('/^--([a-z-]+)(?:=(.*))?$/', $a, $m)) $opt[$m[1]] = $m[2] ?? true;
$stamp = fn() => '[' . date('Y-m-d H:i:s') . '] ';

try {
    if (!empty($opt['list'])) {
        foreach (['daily', 'monthly', 'manual'] as $k) {
            $files = glob(rtrim(BACKUP_DIR, '/') . "/$k/*.sql.gz") ?: [];
            echo "$k (" . count($files) . "):\n";
            foreach ($files as $f) printf("  %-55s %7.2f MB  %s\n", basename($f), filesize($f) / 1048576, date('Y-m-d H:i', filemtime($f)));
        }
        exit(0);
    }
    $label = isset($opt['label']) && $opt['label'] !== true ? (string) $opt['label'] : null;
    $file = backup_database($label !== null ? 'manual' : 'daily', $label);
    echo $stamp() . 'OK ' . $file . sprintf(' (%.2f MB)', filesize($file) / 1048576) . "\n";
    if ($label === null) {
        foreach (backup_rotate($file) as $d) echo $stamp() . "removed old backup $d\n";
    }
} catch (Throwable $e) {
    fwrite(STDERR, $stamp() . 'BACKUP FAILED: ' . $e->getMessage() . "\n");
    exit(1);
}
