<?php
/** The receipt photo of an expense (V057, taken in the app) — for logins that may see expenses. */
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/functions.php';
$U = require_login();
need('expenses.view');
$b = null;
try { $b = scalar("SELECT photo FROM expenses WHERE id = ?" . (party_scoped() ? ' AND created_by = ' . (int) $U['id'] : ''), [(int) ($_GET['id'] ?? 0)]); } catch (Throwable $e) { }
if (!$b) { http_response_code(404); exit('Photo not found.'); }
header('Content-Type: image/jpeg');
header('Cache-Control: private, max-age=86400');
echo $b;
