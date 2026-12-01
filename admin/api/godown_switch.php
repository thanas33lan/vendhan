<?php
// Top-bar switch: the godown this user works in (their bills, purchases, returns move that godown's stock).
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/godowns.php';
require_login();
check_csrf();
$g = (int) ($_POST['godown'] ?? 0);
if (godowns_ready() && isset(godown_list()[$g])) $_SESSION['godown'] = $g;
$back = (string) ($_POST['back'] ?? '');
header('Location: ' . (preg_match('#^/[^/]#', $back) ? $back : url('admin/index.php')));
