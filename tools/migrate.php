<?php
/**
 * Database migrations (see includes/migrate.php).
 *
 *   php tools/migrate.php                 apply pending migrations (takes a backup first)
 *   php tools/migrate.php status          list migrations: applied / pending
 *   php tools/migrate.php new <name>      create the next file, e.g. config/migrations/V011__add_vehicle_model.sql
 *   php tools/migrate.php baseline [N]    mark pending migrations (up to version N) as applied WITHOUT running them —
 *                                         only for a database that already has those changes
 *
 *   --no-backup   skip the backup before applying      --db=NAME   use another database (e.g. a copy to rehearse on)
 *   Multi-company copy (includes/tenant.php):  --company=CODE  one company      --all-companies  every company, one after another
 *   (one backup of the whole database first)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$args = []; $opt = [];
foreach (array_slice($argv, 1) as $a) {
    if (preg_match('/^--([a-z-]+)(?:=(.*))?$/', $a, $m)) $opt[$m[1]] = $m[2] ?? true; else $args[] = $a;
}
if (!empty($opt['db'])) define('DB_NAME', $opt['db']);
require __DIR__ . '/../includes/migrate.php';
require __DIR__ . '/../includes/backup.php';

$cmd = $args[0] ?? 'up';
if (!empty($opt['all-companies'])) {
    if (!multi_company()) { fwrite(STDERR, "ERROR: --all-companies needs MULTI_COMPANY in config/local.php\n"); exit(1); }
    require_once __DIR__ . '/../includes/companies.php';
    companies_ready();
    $codes = array_column(all("SELECT code FROM companies ORDER BY id"), 'code');
    if ($cmd === 'up' && empty($opt['no-backup']) && $codes) { echo "Backing up " . DB_NAME . " … " . backup_database('manual', 'before_migrate_all') . "\n"; }
    $fail = 0;
    foreach ($codes as $code) {
        tenant_use($code);
        echo "== $code\n";
        try {
            if ($cmd === 'status') { echo '  ' . count(migrations_pending()) . " pending\n"; continue; }
            if ($cmd !== 'up') throw new RuntimeException('Only status / up work with --all-companies');
            foreach (migrations_pending() as $v => $m) { printf("  Applying V%03d %s … ", $v, $m['name']); migration_apply($m); echo "done\n"; }
        } catch (Throwable $e) { $fail++; fwrite(STDERR, "  ERROR ($code): " . $e->getMessage() . "\n"); }
    }
    echo count($codes) . " compan" . (count($codes) === 1 ? 'y' : 'ies') . ($fail ? ", $fail failed" : '') . ".\n";
    exit($fail ? 1 : 0);
}
if (multi_company() && tenant() === '') { fwrite(STDERR, "ERROR: many companies here — add --company=CODE or --all-companies\n"); exit(1); }
try {
    switch ($cmd) {
        case 'status':
            $applied = migrations_applied();
            echo "Database: " . DB_NAME . (tenant() !== '' ? ' · company ' . tenant() : '') . "\n";
            foreach (migrations_available() as $v => $m) {
                $r = $applied[$v] ?? null;
                printf("  %s  V%03d  %-34s %s\n", $r ? '✔' : '·', $v, $m['name'],
                    $r ? ($r['baseline'] ? 'baseline ' : 'applied  ') . $r['applied_at'] : 'PENDING');
            }
            foreach (array_diff_key($applied, migrations_available()) as $v => $r) printf("  ?  V%03d  %-34s applied, but the file is missing\n", $v, $r['name']);
            if ($bad = migrations_modified()) echo "\nWARNING: changed after being applied: " . implode(', ', $bad) . "\n";
            echo "\n" . count(migrations_pending()) . " pending.\n";
            break;

        case 'up':
            if ($bad = migrations_modified()) fwrite(STDERR, "WARNING: changed after being applied (not re-run): " . implode(', ', $bad) . "\n");
            $pending = migrations_pending();
            if (!$pending) { echo "Database " . DB_NAME . " is up to date.\n"; break; }
            if (empty($opt['no-backup'])) {
                $first = reset($pending);
                echo "Backing up " . DB_NAME . " … ";
                echo backup_database('manual', sprintf('before_V%03d', $first['version'])) . "\n";
            }
            foreach ($pending as $v => $m) {
                printf("Applying V%03d %s … ", $v, $m['name']);
                migration_apply($m);
                echo "done\n";
            }
            echo count($pending) . " migration(s) applied.\n";
            break;

        case 'new':
            $name = strtolower(trim(preg_replace('/[^A-Za-z0-9]+/', '_', implode(' ', array_slice($args, 1))), '_'));
            if ($name === '') throw new RuntimeException('Usage: php tools/migrate.php new <short description>');
            $avail = migrations_available();
            $v = ($avail ? max(array_keys($avail)) : 0) + 1;
            $file = sprintf('%s/V%03d__%s.sql', MIGRATIONS_DIR, $v, $name);
            file_put_contents($file, "-- V" . sprintf('%03d', $v) . ": " . str_replace('_', ' ', $name) . "\n"
                . "-- Write the change here. Also make the same change in config/schema.sql (fresh installs start from it).\n"
                . "-- Never edit this file after it has been applied anywhere — add a new version instead.\n\n");
            echo "Created " . substr($file, strlen(APP_ROOT) + 1) . "\n";
            break;

        case 'baseline':
            $n = migrations_baseline(isset($args[1]) ? (int) $args[1] : null);
            echo "$n migration(s) marked as applied (not run).\n";
            break;

        default:
            throw new RuntimeException("Unknown command '$cmd'. Use: status | up | new <name> | baseline [version]");
    }
} catch (Throwable $e) {
    fwrite(STDERR, "ERROR: " . $e->getMessage() . "\n");
    if ($cmd === 'up') fwrite(STDERR, "Fix the problem and run again (applied migrations are not repeated). The backup taken above can restore the database.\n");
    exit(1);
}
