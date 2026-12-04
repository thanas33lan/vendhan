<?php
// Group quotation PDF.  ?id=<id>&gst=1|0 (with / without GST)  (&dl=1 to download)
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/group_quote.php';
require_login();
need_feature('group_quotes', 'Group Quotations');   // Enterprise only
need('quotes.view');

$G = gq_ready() ? gq_load((int) get('id')) : null;
if (!$G) error_page(404, 'Group quotation not found', 'It may have been deleted, or the link is old.', [['Go back', 'back', true], ['Dashboard', url('admin/')]]);
$gst = get('gst', '1') !== '0';
$bytes = gq_pdf_bytes($G, $gst);
header('Content-Type: application/pdf');
header('Content-Length: ' . strlen($bytes));
header('Content-Disposition: ' . (get('dl') ? 'attachment' : 'inline') . '; filename="' . gq_pdf_name($G, $gst) . '"');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store');
echo $bytes;
