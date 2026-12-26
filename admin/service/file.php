<?php
/** A photo or the video of a phone for service: ?id=<job>&f=<file>[&t=1 small]. Private: only for a login that may see the job. */
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/service_jobs.php';
require_login();
need('service.view');
$j = service_on() ? service_job((int) get('id'), current_user()) : null;
if (!$j) { http_response_code(404); exit('Not found'); }
session_write_close();   // a long video does not hold the login's other pages
service_file_out((int) $j['id'], (int) get('f'), (bool) get('t'));
