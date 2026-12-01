<?php
/**
 * Background exports (the top-bar "Exports" panel): a big file is built a few parts per request, so the page can show
 * "12 of 18" and the user can keep working, even on other pages. Each job lives in a private temporary folder
 * (0700, outside the web root) and belongs to the user who started it. The finished file is kept only until the user
 * clears it, and at most EXPORT_KEEP_SECONDS; the parts are deleted the moment the file is put together.
 *
 * Kinds:  gst_bills — the auditor PDF of a month's sales GST bills (register cover + bill copies)
 *         gst_zip   — every GST file of a month in one ZIP (Excel registers, GST report, GSTR-1/3B, the auditor PDF)
 *
 * Shared links: a finished export can be shared with the auditor as a secret link (share.php?t=…), copied into
 * bills/shared (the bills folder is closed to the web), valid EXPORT_SHARE_DAYS days or until the user stops it.
 */
require_once APP_ROOT . '/includes/gst_report.php';

const EXPORT_KEEP_SECONDS = 3600;      // finished / stuck jobs are deleted after an hour
const EXPORT_STEP_SECONDS = 3.0;       // work per request before reporting progress
const EXPORT_SHARE_DAYS = 7;

function export_base(): string
{
    $dir = sys_get_temp_dir() . '/vendhan_exports_' . substr(sha1(APP_ROOT), 0, 12);   // one folder per site
    if (!is_dir($dir) && !@mkdir($dir, 0700) && !is_dir($dir)) throw new RuntimeException('Cannot create the export folder.');
    return $dir;
}

function export_dir(string $id): string
{
    if (!preg_match('/^[a-f0-9]{16}$/', $id)) throw new RuntimeException('Unknown export.');
    return export_base() . '/' . $id;
}

/** The job, if it exists and belongs to this user. */
function export_get(string $id, int $uid): ?array
{
    $f = export_dir($id) . '/job.json';
    $j = is_file($f) ? json_decode((string) file_get_contents($f), true) : null;
    return is_array($j) && (int) ($j['user'] ?? 0) === $uid ? $j : null;
}

function export_save(array $j): void
{
    $f = export_dir($j['id']) . '/job.json';
    file_put_contents("$f.tmp", json_encode($j));
    rename("$f.tmp", $f);
}

/** This user's jobs, newest first (old ones are removed on the way). */
function export_list(int $uid): array
{
    export_prune();
    $out = [];
    foreach (glob(export_base() . '/*/job.json') ?: [] as $f) {
        $j = json_decode((string) file_get_contents($f), true);
        if (is_array($j) && (int) ($j['user'] ?? 0) === $uid) $out[] = $j;
    }
    usort($out, fn($a, $b) => $b['created'] <=> $a['created']);
    return $out;
}

function export_delete(string $id): void
{
    $dir = export_dir($id);
    foreach (glob("$dir/*") ?: [] as $f) @unlink($f);
    @rmdir($dir);
}

function export_prune(): void
{
    foreach (glob(export_base() . '/*', GLOB_ONLYDIR) ?: [] as $d) {
        $f = "$d/job.json";
        if ((is_file($f) ? filemtime($f) : filemtime($d)) < time() - EXPORT_KEEP_SECONDS) export_delete(basename($d));
    }
}

function export_new(int $uid, array $fields): array
{
    $id = bin2hex(random_bytes(8));
    if (!@mkdir(export_dir($id), 0700)) throw new RuntimeException('Cannot create the export folder.');
    $j = $fields + ['id' => $id, 'user' => $uid, 'created' => time(), 'done' => 0, 'status' => 'running', 'error' => '', 'downloaded' => false];
    $j['total'] = count($j['tasks']);
    export_save($j);
    return $j;
}

/** Start the auditor PDF of a month. Checks everything first, so a bad request never leaves a job behind. */
function export_start_gst_bills(int $uid, array $M, array $skip): array
{
    $plan = gst_auditor_plan($M, $skip);
    return export_new($uid, ['kind' => 'gst_bills', 'month' => $M['ym'], 'unit' => 'bills',
        'title' => 'GST bills · ' . date('M Y', strtotime($M['from'])),
        'name' => pdf_slug(company_name()) . '_sales_gst_bills_' . gst_file_tag($M) . '.pdf',
        'left' => $plan['left'], 'tasks' => array_merge([['t' => 'cover']], array_map(fn($k) => ['t' => 'bill', 'k' => $k], $plan['keys']))]);
}

/**
 * Start the "all GST files" ZIP of a month: the Excel registers, the GST report, GSTR-1 / GSTR-3B when $gstr, and the
 * auditor bills PDF (ticked bills) when the month has GST sales and no open day bill.
 */
function export_start_gst_zip(int $uid, array $M, array $skip, bool $gstr): array
{
    require_once APP_ROOT . '/includes/invoice_pdf.php';
    $tasks = array_map(fn($w) => ['t' => 'file', 'w' => $w], ['sales_csv', 'purchase_csv', 'hsn_csv', 'report_pdf']);
    if ($gstr) { $tasks[] = ['t' => 'file', 'w' => 'gstr1']; $tasks[] = ['t' => 'file', 'w' => 'gstr3b']; }
    $left = [];
    try {
        $plan = gst_auditor_plan($M, $skip);
        $left = $plan['left'];
        $tasks[] = ['t' => 'cover'];
        foreach ($plan['keys'] as $k) $tasks[] = ['t' => 'bill', 'k' => $k];
    } catch (RuntimeException $e) {
        $note = $e->getMessage();   // no bills PDF this month (none, none ticked, or a day bill still open) — the rest still goes
    }
    $co = pdf_slug(company_name());
    return export_new($uid, ['kind' => 'gst_zip', 'month' => $M['ym'], 'unit' => 'files',
        'title' => 'All GST files · ' . date('M Y', strtotime($M['from'])),
        'name' => "{$co}_gst_files_" . gst_file_tag($M) . '.zip',
        'bills_name' => "{$co}_sales_gst_bills_" . gst_file_tag($M) . '.pdf',
        'note' => $note ?? '', 'left' => $left, 'tasks' => $tasks]);
}

/** Make one part: [file name inside the ZIP (or '' for a bills-PDF part), bytes]. */
function export_part(array $j, array $task): array
{
    $M = gst_month($j['month']);
    switch ($task['t']) {
        case 'cover': return ['', gst_auditor_cover($M, $j['left'])];
        case 'bill':  return ['', gst_auditor_bill($task['k'])];
        case 'file':
            if ($task['w'] === 'gstr1' || $task['w'] === 'gstr3b') {
                require_once APP_ROOT . '/includes/gstr.php';
                $co = preg_replace('/[^A-Za-z0-9]+/', '_', company_name());
                return $task['w'] === 'gstr1'
                    ? ["GSTR1_{$co}_{$M['ym']}.zip", gstr1_zip(gstr1_data($M))]
                    : ["GSTR3B_{$co}_{$M['ym']}.csv", gst_csv_string(GSTR3B_CSV_HEAD, gstr3b_csv_rows(gstr3b_data($M)))];
            }
            [$name, $bytes] = gst_file($task['w'], $M);
            return [$name, $bytes];
    }
    throw new RuntimeException('Unknown export step.');
}

/** Put the finished parts together into $dir/result (PDF or ZIP). */
function export_finish(array $j, string $dir): void
{
    $parts = glob("$dir/part_*") ?: [];
    sort($parts);
    $names = $j['names'] ?? [];
    $pdfs = []; $files = [];
    foreach ($parts as $p) {
        $n = (int) substr(basename($p), 5, 4);
        if (($names[$n] ?? '') === '') $pdfs[] = file_get_contents($p); else $files[$names[$n]] = $p;
    }
    if ($j['kind'] === 'gst_bills') {
        file_put_contents("$dir/result", gst_join_pdfs($pdfs));
    } else {
        $z = new ZipArchive();
        if ($z->open("$dir/result", ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) throw new RuntimeException('Cannot make the ZIP file.');
        foreach ($files as $name => $p) $z->addFile($p, $name);
        if ($pdfs) $z->addFromString($j['bills_name'], gst_join_pdfs($pdfs));
        if ($j['note'] !== '') $z->addFromString('README.txt', "Sales bills PDF not included: {$j['note']}\r\n");
        if (!$z->close()) throw new RuntimeException('Cannot make the ZIP file.');
    }
    foreach ($parts as $p) @unlink($p);
}

/**
 * Do up to EXPORT_STEP_SECONDS of work on a job and return it. Only one request works on a job at a time (two open
 * tabs both poll); the other just gets the current progress.
 */
function export_step(string $id, int $uid): ?array
{
    $j = export_get($id, $uid);
    if (!$j || $j['status'] !== 'running') return $j;
    $dir = export_dir($id);
    $lock = fopen("$dir/lock", 'c');
    if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) return $j;
    try {
        $j = export_get($id, $uid);   // re-read under the lock
        if (!$j || $j['status'] !== 'running') return $j;
        $t0 = microtime(true);
        try {
            while ($j['done'] < $j['total'] && microtime(true) - $t0 < EXPORT_STEP_SECONDS) {
                $n = $j['done'];
                [$name, $bytes] = export_part($j, $j['tasks'][$n]);
                file_put_contents(sprintf('%s/part_%04d', $dir, $n), $bytes);
                $j['names'][$n] = $name;
                $j['done']++;
                export_save($j);
            }
            if ($j['done'] >= $j['total']) {
                export_finish($j, $dir);
                $j['status'] = 'ready';
                $j['size'] = filesize("$dir/result");
                export_save($j);
            }
        } catch (Throwable $e) {
            error_log('Export ' . $id . ' failed: ' . $e->getMessage());
            foreach (glob("$dir/part_*") ?: [] as $p) @unlink($p);
            $j['status'] = 'error';
            $j['error'] = $e instanceof RuntimeException ? $e->getMessage() : 'Could not make the file.';
            export_save($j);
        }
        return $j;
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

function export_mime(string $name): string
{
    return str_ends_with($name, '.zip') ? 'application/zip' : 'application/pdf';
}

/** What the browser sees of a job (no bill keys). */
function export_public(array $j): array
{
    $next = $j['tasks'][$j['done']] ?? null;
    $what = ['sales_csv' => 'Sales Excel', 'purchase_csv' => 'Purchase Excel', 'hsn_csv' => 'HSN Excel', 'report_pdf' => 'GST report',
             'gstr1' => 'GSTR-1', 'gstr3b' => 'GSTR-3B'];
    $bills = count(array_filter($j['tasks'], fn($t) => $t['t'] === 'bill'));
    $billsDone = count(array_filter(array_slice($j['tasks'], 0, $j['done']), fn($t) => $t['t'] === 'bill'));
    $doing = !$next ? 'Putting it together…'
        : ($next['t'] === 'cover' ? 'Register page…'
        : ($next['t'] === 'bill' ? 'Bill ' . ($billsDone + 1) . ' of ' . $bills . '…' : ($what[$next['w']] ?? 'File') . '…'));
    return ['id' => $j['id'], 'title' => $j['title'], 'kind' => $j['kind'], 'status' => $j['status'], 'done' => $j['done'], 'total' => $j['total'],
            'bills' => $bills, 'bills_done' => $billsDone, 'doing' => $doing,
            'error' => $j['error'], 'downloaded' => $j['downloaded'], 'size' => $j['size'] ?? 0, 'created' => $j['created']];
}

/* ------------------------------------------------------------------ shared links (for the auditor) */

function export_share_dir(): string
{
    $dir = (defined('INVOICE_PDF_DIR') ? INVOICE_PDF_DIR : APP_ROOT . '/bills') . '/shared';
    if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) throw new RuntimeException('Cannot create the shared-files folder.');
    return $dir;
}

/** Copy a finished export into the shared folder; returns the share (with its secret token). */
function export_share(string $id, int $uid): array
{
    $j = export_get($id, $uid);
    if (!$j || $j['status'] !== 'ready') throw new RuntimeException('Only a finished export can be shared.');
    $token = bin2hex(random_bytes(24));
    $h = hash('sha256', $token);
    $dir = export_share_dir();
    if (!copy(export_dir($id) . '/result', "$dir/$h.bin")) throw new RuntimeException('Cannot save the shared file.');
    $s = ['hash' => $h, 'token' => $token, 'user' => $uid, 'title' => $j['title'], 'name' => $j['name'], 'size' => $j['size'],
          'created' => time(), 'expires' => time() + EXPORT_SHARE_DAYS * 86400, 'downloads' => 0, 'last' => 0];
    file_put_contents("$dir/$h.json", json_encode($s));
    return $s;
}

/** The share for a token from a link (null when unknown or expired). */
function export_share_find(string $token): ?array
{
    if (!preg_match('/^[a-f0-9]{48}$/', $token)) return null;
    $h = hash('sha256', $token);
    $f = export_share_dir() . "/$h.json";
    $s = is_file($f) ? json_decode((string) file_get_contents($f), true) : null;
    if (!is_array($s) || !hash_equals($s['token'], $token)) return null;
    if ($s['expires'] < time()) { export_unshare($h); return null; }
    return $s;
}

function export_share_file(array $s): string
{
    return export_share_dir() . '/' . $s['hash'] . '.bin';
}

function export_share_count(array $s): void
{
    $s['downloads']++;
    $s['last'] = time();
    file_put_contents(export_share_dir() . '/' . $s['hash'] . '.json', json_encode($s));
}

function export_unshare(string $hash): void
{
    if (!preg_match('/^[a-f0-9]{64}$/', $hash)) return;
    @unlink(export_share_dir() . "/$hash.bin");
    @unlink(export_share_dir() . "/$hash.json");
}

/** This user's shared links, newest first (expired ones are removed on the way). */
function export_shares(int $uid): array
{
    $out = [];
    foreach (glob(export_share_dir() . '/*.json') ?: [] as $f) {
        $s = json_decode((string) file_get_contents($f), true);
        if (!is_array($s)) continue;
        if ($s['expires'] < time()) { export_unshare($s['hash']); continue; }
        if ((int) $s['user'] === $uid) $out[] = $s;
    }
    usort($out, fn($a, $b) => $b['created'] <=> $a['created']);
    return $out;
}

function export_share_url(array $s): string
{
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
    return ($https ? 'https' : 'http') . '://' . (string) ($_SERVER['HTTP_HOST'] ?? 'localhost') . BASE_URL . 'share.php?t=' . $s['token'];
}

function export_share_public(array $s): array
{
    return ['hash' => $s['hash'], 'title' => $s['title'], 'url' => export_share_url($s), 'size' => $s['size'],
            'expires' => date('d M Y', $s['expires']), 'downloads' => $s['downloads']];
}
