<?php
/**
 * App Reviews — the owner approves what customers wrote in the app ("Rate Billora") before it shows on the product
 * website (testimonials.php → codewemedia.com). Pending first; Approve / Hide / back to pending.
 */
$PAGE_TITLE = 'App Reviews';
$NAV = 'app_reviews';
require_once __DIR__ . '/../../includes/header.php';
require_once APP_ROOT . '/includes/owner_messages.php';

if (!licence_manager_allowed()) {
    http_response_code(403);
    echo '<div class="no-access card mx-auto my-4"><div class="card-body text-center p-4 p-md-5"><div class="na-ico"><i class="bi bi-shield-lock"></i></div>'
       . '<h4 class="mt-3 mb-1">App Reviews</h4><p class="text-muted mb-0">Only the <strong>' . e(LICENCE_ADMIN_USER) . '</strong> login on the licence server can open this page.</p></div></div>';
    require __DIR__ . '/../../includes/footer.php';
    exit;
}
if (!owner_ready()) { echo '<div class="alert alert-warning">This page needs the database update (V054).</div>'; require __DIR__ . '/../../includes/footer.php'; exit; }

if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array(post('to'), ['approved', 'hidden', 'pending'], true)) {
    // "pending" is checked here, not in SQL: comparing two bound strings there failed on the live MariaDB (collation mix, error 1267)
    q("UPDATE app_reviews SET status = ?, decided_at = " . (post('to') === 'pending' ? 'NULL' : 'NOW()') . " WHERE id = ?", [post('to'), (int) post('id')]);
    flash(['approved' => 'Approved — it shows on the website now.', 'hidden' => 'Hidden.', 'pending' => 'Back to waiting.'][post('to')]);
    redirect('admin/licence/reviews.php' . (get('show') ? '?show=' . urlencode(get('show')) : ''));
}
$show = in_array(get('show'), ['pending', 'approved', 'hidden'], true) ? get('show') : 'pending';
$count = fn($s) => (int) scalar("SELECT COUNT(*) FROM app_reviews WHERE status = ?", [$s]);
$rows = all("SELECT r.*, t.app_url FROM app_reviews r LEFT JOIN support_threads t ON t.id = r.thread_id WHERE r.status = ? ORDER BY r.id DESC LIMIT 200", [$show]);
$avg = one("SELECT COUNT(*) n, AVG(rating) a FROM app_reviews");
?>
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
  <h4 class="mb-0"><i class="bi bi-star-half"></i> App Reviews <span class="text-muted fs-6">· <?= (int) $avg['n'] ?> in all<?= $avg['n'] ? ' · average ' . number_format((float) $avg['a'], 1) . ' ★' : '' ?></span></h4>
  <a class="btn btn-outline-secondary btn-sm" href="https://codewemedia.com/billora/#reviews" target="_blank"><i class="bi bi-box-arrow-up-right"></i> See on the website</a>
</div>
<ul class="nav nav-tabs mb-3">
  <?php foreach (['pending' => 'Waiting', 'approved' => 'On the website', 'hidden' => 'Hidden'] as $k => $l): ?>
  <li class="nav-item"><a class="nav-link <?= $show === $k ? 'active' : '' ?>" href="?show=<?= $k ?>"><?= $l ?> <span class="badge bg-<?= $k === 'pending' ? 'danger' : 'secondary' ?> rounded-pill"><?= $count($k) ?></span></a></li>
  <?php endforeach; ?>
</ul>
<?php if (!$rows): ?><div class="text-center text-muted p-5">Nothing here.</div><?php endif; ?>
<div class="row g-3">
<?php foreach ($rows as $r): ?>
  <div class="col-md-6 col-xl-4"><div class="card h-100"><div class="card-body d-flex flex-column">
    <div class="fs-5 text-warning"><?= str_repeat('★', (int) $r['rating']) ?><span class="text-muted"><?= str_repeat('☆', 5 - (int) $r['rating']) ?></span></div>
    <p class="flex-grow-1 my-2"><?= $r['comment'] !== null ? nl2br(e($r['comment'])) : '<span class="text-muted">(stars only — not shown on the website)</span>' ?></p>
    <div class="small text-muted mb-2"><b><?= e($r['user_name'] ?: '—') ?></b> · <?= e($r['shop'] ?: '') ?><?= $r['city'] ? ', ' . e($r['city']) : '' ?><br><?= date('d-M-y h:i A', strtotime($r['created_at'])) ?><?= $r['app_version'] ? ' · app ' . e($r['app_version']) : '' ?></div>
    <form method="post" class="d-flex gap-2"><?= csrf_field() ?><input type="hidden" name="id" value="<?= $r['id'] ?>">
      <?php if ($show !== 'approved'): ?><button name="to" value="approved" class="btn btn-sm btn-success"><i class="bi bi-check-lg"></i> Approve</button><?php endif; ?>
      <?php if ($show !== 'hidden'): ?><button name="to" value="hidden" class="btn btn-sm btn-outline-danger">Hide</button><?php endif; ?>
      <?php if ($show !== 'pending'): ?><button name="to" value="pending" class="btn btn-sm btn-outline-secondary">Back to waiting</button><?php endif; ?>
    </form>
  </div></div></div>
<?php endforeach; ?>
</div>
<?php require __DIR__ . '/../../includes/footer.php'; ?>
