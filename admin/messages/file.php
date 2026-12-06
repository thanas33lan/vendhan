<?php
// The photo / file of a message (includes/app_messages.php) — only for someone who got it, or its sender.
//   ?id=<app_messages id>   (&dl=1 → download instead of opening)
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/app_messages.php';
require_once __DIR__ . '/../../includes/error_page.php';
$u = require_login();
$f = appmsg_ready() ? appmsg_file((int) get('id'), (int) $u['id']) : null;
if (!$f) error_page(404, 'File not found', 'It may have been removed, or the message was not sent to you.', [['Go back', 'back', true], ['Dashboard', url('admin/')]]);
appmsg_file_out($f, (bool) get('dl'));
