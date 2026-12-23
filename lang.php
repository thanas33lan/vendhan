<?php
/** The language switch was taken off the website and the admin (2026-12-23). An old link only forgets the choice it saved and goes to the home page. */
require_once __DIR__ . '/includes/functions.php';

setcookie(LANG_COOKIE, '', ['expires' => 1, 'path' => BASE_URL, 'samesite' => 'Lax']);
header('Location: ' . BASE_URL);
exit;
