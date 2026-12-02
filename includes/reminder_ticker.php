<?php
/**
 * Top-bar scrolling strip: own reminders that are due (cheques, payments, to-dos — includes/task_reminders.php)
 * first, then today's and overdue service reminders (oil / battery / tyre), each linking to the customer's ledger
 * plus a WhatsApp click-to-send link.
 */
require_once __DIR__ . '/task_reminders.php';

function reminder_ticker_items(int $limit = 25): array
{
    $rows = all("SELECT sr.id, sr.customer_id, sr.service_type, sr.vehicle_no, sr.due_date, c.name cname, c.phone, c.whatsapp
                 FROM service_reminders sr JOIN customers c ON c.id = sr.customer_id
                 WHERE sr.status = 'pending' AND sr.due_date <= ? ORDER BY sr.due_date, sr.id LIMIT " . (int) $limit, [today()]);
    foreach ($rows as &$r) {
        $r['ph'] = $r['whatsapp'] ?: $r['phone'];
        $r['msg'] = strtr(setting('service_msg_' . $r['service_type'], setting('service_msg_general', '')), [
            '{name}' => $r['cname'], '{vehicle}' => $r['vehicle_no'], '{due}' => date('d-M-Y', strtotime($r['due_date'])),
            '{company}' => company_name(), '{phone}' => setting('company_phone', ''),
        ]);
        $r['overdue'] = $r['due_date'] < today();
    }
    return $rows;
}

function reminder_ticker_html(): string
{
    $items = reminder_ticker_items();
    $total = $items ? (int) scalar("SELECT COUNT(*) FROM service_reminders WHERE status = 'pending' AND due_date <= ?", [today()]) : 0;
    $tasks = can('reminders.view') ? task_reminders_open(true, 25) : [];
    $total += count($tasks);
    $remUrl = url('admin/reminders/index.php' . ($tasks ? '?tab=todo' : ''));
    // licence server: new messages from shops — one notice right after the label, shops shown one at a time
    // (kept up to date and rotated by assets/js/support.js)
    $sup = licence_manager_allowed() && support_ready();
    $msgs = $sup ? support_ticker_items() : [];
    $m0 = $msgs[0] ?? null;
    ob_start(); ?>
    <div class="rem-ticker d-none d-md-flex" role="region" aria-label="Today's reminders">
      <?php if (is_demo()): /* Demo copies: the label says so (and how long is left) instead of "Today" */ ?>
      <a class="rem-ticker-label rem-ticker-demo" href="<?= url('activate.php') ?>" title="Demo version — enter a licence key for the full version"><i class="bi bi-rocket-takeoff-fill"></i> <?= e(demo_badge_text()) ?><?= $total ? ' <span class="badge">' . $total . '</span>' : '' ?></a>
      <?php else: ?>
      <a class="rem-ticker-label" href="<?= $remUrl ?>"><i class="bi bi-bell-fill"></i> Today<?= $total ? ' <span class="badge">' . $total . '</span>' : '' ?></a>
      <?php endif; ?>
      <?php if ($sup): ?>
      <a class="sup-news<?= $m0 ? '' : ' d-none' ?>" data-sup-news data-items="<?= e(json_encode($msgs, JSON_UNESCAPED_UNICODE)) ?>"
         href="<?= e(url('admin/licence/messages.php' . ($m0 ? '?thread=' . $m0['thread'] : ''))) ?>" title="Open the conversation" aria-live="polite">
        <span class="sup-news-badge"><i class="bi bi-chat-dots-fill"></i><span data-n><?= $m0 ? (int) $m0['n'] : '' ?></span></span>
        <span class="sup-news-txt"><strong data-co><?= e($m0['company'] ?? '') ?></strong><span data-pv><?= e($m0['preview'] ?? '') ?></span></span>
        <span class="sup-news-more<?= count($msgs) > 1 ? '' : ' d-none' ?>" data-more><?= count($msgs) > 1 ? '+' . (count($msgs) - 1) : '' ?></span>
      </a>
      <?php endif; ?>
      <div class="rem-ticker-viewport">
        <?php if (!$items && !$tasks): ?>
          <span class="rem-ticker-empty<?= $msgs ? ' d-none' : '' ?>"><i class="bi bi-check2-circle"></i> Nothing due today</span>
        <?php else: ?>
        <div class="rem-ticker-track">
          <?php for ($copy = 0; $copy < 2; $copy++): /* two copies = seamless loop */ ?>
          <div class="rem-ticker-run" <?= $copy ? 'aria-hidden="true"' : '' ?>>
            <?php foreach ($tasks as $t): ?>
            <a class="rem-item rem-task<?= $t['days'] < 0 ? ' overdue' : '' ?>" href="<?= e(url('admin/reminders/index.php?tab=todo')) ?>" <?= $copy ? 'tabindex="-1"' : '' ?> title="<?= e($t['note'] ?? '') ?>">
              <span class="rem-type"><?= e(TASK_KINDS[$t['kind']]) ?></span>
              <span><?= e(task_reminder_text($t)) ?></span>
              <span class="rem-due"><?= e($t['when']) ?></span>
            </a>
            <?php endforeach; ?>
            <?php foreach ($items as $r): ?>
            <span class="rem-item<?= $r['overdue'] ? ' overdue' : '' ?>">
              <span class="rem-type"><?= e(ucfirst($r['service_type'])) ?></span>
              <a href="<?= url('admin/customers/view.php?id=' . $r['customer_id']) ?>" <?= $copy ? 'tabindex="-1"' : '' ?>><?= e($r['cname']) ?></a>
              <?php if ($r['vehicle_no']): ?><span class="rem-veh"><?= e($r['vehicle_no']) ?></span><?php endif; ?>
              <span class="rem-due"><?= $r['overdue'] ? 'overdue ' . date('d-M', strtotime($r['due_date'])) : 'due today' ?></span>
              <?php if ($r['ph']): ?><a class="rem-wa" target="_blank" title="Send on WhatsApp" <?= $copy ? 'tabindex="-1"' : '' ?>
                href="<?= e(wa_link($r['ph'], $r['msg'])) ?>"
                data-mark="<?= e(url('admin/reminders/mark_sent.php?id=' . $r['id'] . '&phone=' . urlencode($r['ph']))) ?>"><i class="bi bi-whatsapp"></i></a><?php endif; ?>
            </span>
            <?php endforeach; ?>
            <a class="rem-item rem-all" href="<?= $remUrl ?>" <?= $copy ? 'tabindex="-1"' : '' ?>>All reminders →</a>
          </div>
          <?php endfor; ?>
        </div>
        <?php endif; ?>
      </div>
    </div>
    <script>
    document.querySelectorAll('.rem-ticker .rem-wa[data-mark]').forEach(a => a.addEventListener('click', () => {
      fetch(a.dataset.mark).catch(() => {});
      document.querySelectorAll('.rem-wa[data-mark="' + CSS.escape(a.dataset.mark) + '"]').forEach(x => x.closest('.rem-item').classList.add('sent'));
    }));
    (t => { if (!t) return; const run = t.querySelector('.rem-ticker-run');   // speed ≈ 60px per second whatever the length
      t.style.animationDuration = Math.max(20, run.scrollWidth / 60) + 's'; })(document.querySelector('.rem-ticker-track'));
    </script>
    <?php return ob_get_clean();
}
