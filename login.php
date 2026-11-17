<?php
// Old address. Sign-in moved to admin/login.php together with the rest of the billing software.
require_once __DIR__ . '/config/config.php';
$qs = (string) ($_SERVER['QUERY_STRING'] ?? '');
header('Location: ' . BASE_URL . 'admin/login.php' . ($qs !== '' ? '?' . $qs : ''), true, 301);
