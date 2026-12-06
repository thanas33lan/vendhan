<?php
/**
 * After a deploy, on the licence server (vendhan): make the notice for every company as a DRAFT. Nothing is sent —
 * the owner reads it on App Messages (admin/licence/app_messages.php), edits it if needed and presses Approve & send.
 *
 *   php tools/release_notice.php --app 1.28.0 [--notes-file whatsnew.txt]   new app: "Billora 1.28.0 is ready" + What's new
 *                                                                           (no notes file: read from the download place)
 *   php tools/release_notice.php --web 2026-12-06 --notes-file notes.txt    website deploy: "New in Billora" + the notes
 *
 * One draft per app version / per --web label: running it twice makes no second draft.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('LICENCE_NO_GUARD', true);
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/owner_messages.php';

$opt = getopt('', ['app:', 'web:', 'notes-file:']);
$notes = isset($opt['notes-file']) ? (string) @file_get_contents((string) $opt['notes-file']) : '';
if (!licence_is_server()) { fwrite(STDERR, "Not the licence server: drafts are made only there.\n"); exit(1); }
if (!owner_ready()) { fwrite(STDERR, "Needs the database update V054.\n"); exit(1); }

if (isset($opt['app'])) {
    $v = (string) $opt['app'];
    if ($notes === '') {   // the What's new published with the APK (downloads/Billora-<v>.txt → latest.php ?info=1)
        $c = curl_init(defined('APP_LATEST_INFO_URL') ? APP_LATEST_INFO_URL : 'https://codewemedia.com/downloads/billora?info=1');
        curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_TIMEOUT => 10]);
        $j = json_decode((string) curl_exec($c), true);
        curl_close($c);
        if (is_array($j) && ($j['version'] ?? '') === $v) $notes = owner_notes_text($j['notes'] ?? '');
    }
    $id = owner_release_draft($v, $notes);
    echo $id ? "Draft #$id made: Billora $v is ready — approve it on App Messages.\n" : "A draft for $v is already there (or the version is not x.y.z).\n";
} elseif (isset($opt['web'])) {
    $id = owner_deploy_draft((string) $opt['web'], $notes);
    echo $id ? "Draft #$id made: New in Billora — approve it on App Messages.\n" : "No draft: no notes given, or one for this label is already there.\n";
} else {
    fwrite(STDERR, "Use --app <version> or --web <label> --notes-file <file>.\n");
    exit(1);
}
