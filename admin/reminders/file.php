<?php
// A photo or PDF with a reminder (the cheque …), only for signed-in users who may see that reminder.
//   ?id=<reminder_files id>   (&thumb=1 → small preview)
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/reminder_files.php';
require_login();
need('reminders.view');

$f = reminder_files_ready() ? one("SELECT * FROM reminder_files WHERE id = ?", [(int) get('id')]) : null;
$r = $f ? one("SELECT * FROM task_reminders WHERE id = ?", [$f['reminder_id']]) : null;
if (!$f || !$r || !task_reminder_visible($r)) error_page(404, 'Photo not found', 'It may have been removed.', [['Go back', 'back', true], ['Dashboard', url('admin/')]]);
file_photo_or_pdf_out($f['data'], 'reminder-' . $r['id'] . '-' . $f['id'], (bool) get('thumb'));
