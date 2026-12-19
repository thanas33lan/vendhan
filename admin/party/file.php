<?php
// A photo or PDF of old records (opening balance) of a customer / supplier — only for signed-in users who may see that party.
//   ?id=<party_files id>   (&thumb=1 → small preview)
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/bill_files.php';
require_login();

$f = party_files_ready() ? one("SELECT * FROM party_files WHERE id = ?", [(int) get('id')]) : null;
if (!$f) error_page(404, 'Photo not found', 'It may have been removed.', [['Go back', 'back', true], ['Dashboard', url('admin/')]]);
need($f['party_type'] === 'customer' ? 'customers.view' : 'suppliers.view');
party_guard($f['party_type'], (int) $f['party_id']);   // a limited login: only its own customers / suppliers

file_photo_or_pdf_out($f['data'], pathinfo((string) $f['title'], PATHINFO_FILENAME) ?: 'photo', (bool) get('thumb'));
