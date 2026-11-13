<?php
/**
 * Versioned database migrations.
 *
 * Files: config/migrations/V<NNN>__<name>.sql  (V001, V002 …). Each runs once, in version order, and is recorded in
 * the `schema_migrations` table with a checksum (an applied file must never be edited — add a new version instead).
 *
 * config/schema.sql is always kept as the FULL current schema (= every migration applied). A fresh install loads
 * schema.sql and marks all migrations as applied ("baseline"); existing databases run `php tools/migrate.php`.
 *
 * MySQL commits every ALTER / CREATE at once, so a migration that fails half-way cannot be rolled back —
 * that is why tools/migrate.php takes a backup first.
 */
require_once __DIR__ . '/db.php';

const MIGRATIONS_DIR = APP_ROOT . '/config/migrations';

function migrations_table(): void
{
    db()->exec("CREATE TABLE IF NOT EXISTS schema_migrations (
        version     INT PRIMARY KEY,
        name        VARCHAR(150) NOT NULL,
        checksum    CHAR(64) NOT NULL,
        applied_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        baseline    TINYINT(1) NOT NULL DEFAULT 0          -- 1 = marked as applied without running (schema.sql already had it)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

/** All migration files, by version: [version => ['version', 'name', 'file', 'checksum']]. */
function migrations_available(): array
{
    $list = [];
    foreach (glob(MIGRATIONS_DIR . '/V*__*.sql') ?: [] as $f) {
        if (!preg_match('/^V(\d+)__([A-Za-z0-9_]+)\.sql$/', basename($f), $m)) continue;
        $v = (int) $m[1];
        if (isset($list[$v])) throw new RuntimeException("Two migrations have version $v: " . basename($list[$v]['file']) . ' and ' . basename($f));
        $list[$v] = ['version' => $v, 'name' => $m[2], 'file' => $f, 'checksum' => hash_file('sha256', $f)];
    }
    ksort($list);
    return $list;
}

/** Applied migrations from the database: [version => row]. */
function migrations_applied(): array
{
    migrations_table();
    $rows = [];
    foreach (all("SELECT * FROM schema_migrations ORDER BY version") as $r) $rows[(int) $r['version']] = $r;
    return $rows;
}

/** Pending migrations (not yet applied), in order. */
function migrations_pending(): array
{
    return array_diff_key(migrations_available(), migrations_applied());
}

/** Applied files whose content changed afterwards (should never happen). */
function migrations_modified(): array
{
    $bad = [];
    $avail = migrations_available();
    foreach (migrations_applied() as $v => $r) {
        if (isset($avail[$v]) && !$r['baseline'] && $avail[$v]['checksum'] !== $r['checksum']) $bad[] = basename($avail[$v]['file']);
    }
    return $bad;
}

/** Split a .sql file into statements: on ";" at the end of a statement, outside quotes and comments. */
function sql_statements(string $sql): array
{
    $out = []; $cur = ''; $n = strlen($sql); $q = null;
    for ($i = 0; $i < $n; $i++) {
        $c = $sql[$i];
        if ($q !== null) {                                   // inside '…', "…" or `…`
            $cur .= $c;
            if ($c === '\\' && $q !== '`' && $i + 1 < $n) { $cur .= $sql[++$i]; continue; }
            if ($c === $q) $q = null;
            continue;
        }
        if ($c === '-' && substr($sql, $i, 2) === '--' && ($i + 2 >= $n || ctype_space($sql[$i + 2]))) {   // -- comment
            $e = strpos($sql, "\n", $i); $i = $e === false ? $n : $e; $cur .= "\n"; continue;
        }
        if ($c === '#') { $e = strpos($sql, "\n", $i); $i = $e === false ? $n : $e; $cur .= "\n"; continue; }
        if ($c === '/' && substr($sql, $i, 2) === '/*') { $e = strpos($sql, '*/', $i + 2); $i = $e === false ? $n : $e + 1; $cur .= ' '; continue; }
        if ($c === "'" || $c === '"' || $c === '`') { $q = $c; $cur .= $c; continue; }
        if ($c === ';') { if (trim($cur) !== '') $out[] = trim($cur); $cur = ''; continue; }
        $cur .= $c;
    }
    if (trim($cur) !== '') $out[] = trim($cur);
    return $out;
}

/** Run one migration and record it. Throws with the failing statement on error. */
function migration_apply(array $m): void
{
    foreach (sql_statements(file_get_contents($m['file'])) as $i => $stmt) {
        try {
            db()->exec($stmt);
        } catch (PDOException $e) {
            throw new RuntimeException(sprintf("%s, statement %d failed: %s\n  %s", basename($m['file']), $i + 1, $e->getMessage(),
                mb_strimwidth(preg_replace('/\s+/', ' ', $stmt), 0, 300, '…')));
        }
    }
    q("INSERT INTO schema_migrations (version, name, checksum) VALUES (?, ?, ?)", [$m['version'], $m['name'], $m['checksum']]);
}

/** Mark migrations as applied without running them (database already has them — e.g. fresh install from schema.sql). */
function migrations_baseline(?int $upTo = null): int
{
    $n = 0;
    foreach (migrations_pending() as $v => $m) {
        if ($upTo !== null && $v > $upTo) break;
        q("INSERT INTO schema_migrations (version, name, checksum, baseline) VALUES (?, ?, ?, 1)", [$v, $m['name'], $m['checksum']]);
        $n++;
    }
    return $n;
}
