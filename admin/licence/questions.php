<?php
/**
 * Website Questions — licence server, licence manager only. Visitors of the Billora landing page
 * (billora.codewemedia.com/#faq) ask questions there (site_ask.php); here they are answered, edited, hidden or deleted.
 * Answered questions show in that page's FAQ, marked "Asked by a customer". Read from the billora database
 * (BILLORA_DB_* in config/local.php — includes/billora_db.php); see includes/site_questions.php.
 */
$PAGE_TITLE = 'Website Questions';
$NAV = 'site_questions';
require_once __DIR__ . '/../../includes/header.php';
require_once APP_ROOT . '/includes/billora_db.php';
require_once APP_ROOT . '/includes/site_questions.php';

if (!licence_manager_allowed()) {
    http_response_code(403);
    echo '<div class="no-access card mx-auto my-4"><div class="card-body text-center p-4 p-md-5"><div class="na-ico"><i class="bi bi-shield-lock"></i></div>'
       . '<h4 class="mt-3 mb-1">Website Questions</h4><p class="text-muted mb-0">Only the <strong>' . e(LICENCE_ADMIN_USER) . '</strong> login on the licence server can open this page.</p></div></div>';
    require __DIR__ . '/../../includes/footer.php';
    exit;
}

$tabs = ['new' => ['Waiting', 'bi-hourglass-split'], 'answered' => ['On the website', 'bi-globe'], 'hidden' => ['Hidden', 'bi-eye-slash']];
$tab = isset($tabs[get('tab')]) ? get('tab') : 'new';
$err = null;
$bdb = billora_pdo($err);
if ($bdb) { try { site_questions_ready($bdb); } catch (Throwable $e) { $err = 'Could not make the questions table: ' . $e->getMessage(); $bdb = null; } }

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $bdb) {
    $id = (int) post('id');
    $act = (string) post('action');
    $back = in_array(post('tab'), array_keys($tabs), true) ? post('tab') : 'new';
    try {
        $row = $bdb->prepare("SELECT * FROM site_questions WHERE id = ?"); $row->execute([$id]); $row = $row->fetch();
        if (!$row) throw new RuntimeException('That question is gone.');
        if ($act === 'answer') {
            $q = site_question_clean((string) post('question'));
            $a = trim(str_replace("\r\n", "\n", (string) post('answer')));
            if (mb_strlen($q) < 3) throw new RuntimeException('The question is empty.');
            if ($a === '') throw new RuntimeException('Type the answer first.');
            $bdb->prepare("UPDATE site_questions SET question = ?, answer = ?, status = 'answered', answered_at = COALESCE(answered_at, NOW()) WHERE id = ?")
                ->execute([$q, mb_substr($a, 0, 3000), $id]);
            flash($row['status'] === 'answered' ? 'Answer updated on the website.' : 'Answered — it now shows on the website FAQ.');
            $back = 'answered';
        } elseif ($act === 'hide' || $act === 'show') {
            $to = $act === 'hide' ? 'hidden' : ($row['answer'] !== null && trim($row['answer']) !== '' ? 'answered' : 'new');
            $bdb->prepare("UPDATE site_questions SET status = ? WHERE id = ?")->execute([$to, $id]);
            flash($act === 'hide' ? 'Hidden — not on the website.' : ($to === 'answered' ? 'Shown on the website again.' : 'Back in Waiting.'));
        } elseif ($act === 'delete') {
            $bdb->prepare("DELETE FROM site_questions WHERE id = ?")->execute([$id]);
            flash('Question deleted.');
        }
    } catch (Throwable $e) { flash(e($e->getMessage()), 'danger'); }
    redirect('admin/licence/questions.php?tab=' . $back);
}

$counts = ['new' => 0, 'answered' => 0, 'hidden' => 0];
$rows = [];
if ($bdb) {
    foreach ($bdb->query("SELECT status, COUNT(*) n FROM site_questions GROUP BY status") as $c) $counts[$c['status']] = (int) $c['n'];
    $st = $bdb->prepare("SELECT * FROM site_questions WHERE status = ? ORDER BY " . ($tab === 'answered' ? 'answered_at DESC, id DESC' : 'id DESC') . " LIMIT 300");
    $st->execute([$tab]);
    $rows = $st->fetchAll();
}
$site = defined('BILLORA_URL') && BILLORA_URL !== '' ? rtrim(BILLORA_URL, '/') . '/' : 'https://billora.codewemedia.com/';
?>
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
  <div><h4 class="mb-0"><i class="bi bi-patch-question"></i> Website Questions</h4>
    <div class="small text-muted">Asked by visitors in the FAQ of the Billora website. Answer one and it shows there, marked “Asked by a customer”.</div></div>
  <a class="btn btn-light" href="<?= e($site) ?>#faq" target="_blank" rel="noopener"><i class="bi bi-box-arrow-up-right"></i> Open the FAQ</a>
</div>

<?php if ($err): ?><div class="alert alert-warning"><?= e($err) ?></div><?php endif; ?>

<ul class="nav nav-tabs mb-0">
  <?php foreach ($tabs as $k => [$l, $icn]): ?>
    <li class="nav-item"><a class="nav-link <?= $tab === $k ? 'active' : '' ?>" href="<?= url('admin/licence/questions.php?tab=' . $k) ?>"><i class="bi <?= $icn ?>"></i> <?= $l ?>
      <span class="badge rounded-pill <?= $k === 'new' && $counts[$k] ? 'bg-danger' : 'bg-secondary' ?> ms-1"><?= $counts[$k] ?></span></a></li>
  <?php endforeach; ?>
</ul>
<div class="card" style="border-top-left-radius:0"><div class="card-body">
<?php if (!$rows): ?>
  <div class="text-center text-muted py-5"><i class="bi bi-inbox fs-2"></i><br><?= $tab === 'new' ? 'No questions waiting.' : ($tab === 'answered' ? 'Nothing answered yet.' : 'Nothing hidden.') ?></div>
<?php endif; ?>
<?php foreach ($rows as $r): ?>
  <form method="post" class="border rounded-3 p-3 mb-3">
    <?= csrf_field() ?><input type="hidden" name="id" value="<?= (int) $r['id'] ?>"><input type="hidden" name="tab" value="<?= e($tab) ?>">
    <div class="d-flex flex-wrap justify-content-between gap-2 small text-muted mb-2">
      <span>#<?= (int) $r['id'] ?> · asked <?= date('d-M-Y H:i', strtotime($r['created_at'])) ?><?= $r['ip'] ? ' · ' . e($r['ip']) : '' ?></span>
      <?php if ($r['answered_at']): ?><span><i class="bi bi-check2-circle text-success"></i> answered <?= date('d-M-Y H:i', strtotime($r['answered_at'])) ?></span><?php endif; ?>
    </div>
    <label class="form-label small fw-semibold mb-1">Question <span class="text-muted fw-normal">(correct the spelling if needed — this is what the website shows)</span></label>
    <input class="form-control fw-semibold mb-2" name="question" maxlength="<?= SITE_Q_MAX_LEN ?>" value="<?= e($r['question']) ?>" required>
    <label class="form-label small fw-semibold mb-1">Answer</label>
    <textarea class="form-control mb-2" name="answer" rows="3" maxlength="3000" placeholder="Type the answer the website will show"><?= e((string) $r['answer']) ?></textarea>
    <div class="d-flex flex-wrap gap-2">
      <button class="btn btn-primary btn-sm" name="action" value="answer"><i class="bi bi-globe"></i> <?= $tab === 'answered' ? 'Save answer' : 'Answer & show on website' ?></button>
      <?php if ($tab !== 'hidden'): ?>
        <button class="btn btn-outline-secondary btn-sm" name="action" value="hide" formnovalidate title="Not on the website (spam, or answered privately)"><i class="bi bi-eye-slash"></i> Hide</button>
      <?php else: ?>
        <button class="btn btn-outline-secondary btn-sm" name="action" value="show" formnovalidate><i class="bi bi-eye"></i> <?= trim((string) $r['answer']) !== '' ? 'Show on website' : 'Back to Waiting' ?></button>
      <?php endif; ?>
      <button class="btn btn-outline-danger btn-sm ms-auto" name="action" value="delete" formnovalidate onclick="return confirm('Delete this question for good?')"><i class="bi bi-trash"></i> Delete</button>
    </div>
  </form>
<?php endforeach; ?>
</div></div>
<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
