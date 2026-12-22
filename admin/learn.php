<?php
/** How to use: short lessons on the real pages (assets/js/learn.js draws the list; includes/learn.php says which). */
$PAGE_TITLE = 'How to use';
$NAV = 'learn';
require_once __DIR__ . '/../includes/header.php';
?>
<div class="d-flex align-items-center mb-3"><div><h4 class="mb-0">How to use</h4><div class="text-muted small">Short lessons for beginners, on the real pages</div></div></div>
<div id="learnPage"><div class="text-muted">Loading the lessons…</div></div>
<noscript><div class="alert alert-warning">The lessons need JavaScript switched on in this browser.</div></noscript>
<?php require_once __DIR__ . '/../includes/footer.php'; ?>
