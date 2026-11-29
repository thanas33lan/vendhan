<?php
/**
 * Top-bar scrolling strip: today's and overdue service reminders (oil / battery / tyre),
 * each linking to the customer's ledger plus a WhatsApp click-to-send link.
 */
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
    // licence server: new messages from shops scroll first (kept up to date by assets/js/support.js)
    $sup = licence_manager_allowed() && support_ready();
    $msgs = $sup ? support_ticker_items() : [];
    $msgHtml = fn(array $m, bool $copy) => '<a class="rem-item sup-tick-item" href="' . e(url('admin/licence/messages.php?thread=' . $m['thread'])) . '"' . ($copy ? ' tabindex="-1"' : '') . '>'
        . '<span class="rem-type"><i class="bi bi-chat-dots-fill"></i> New message' . ($m['n'] > 1 ? ' (' . $m['n'] . ')' : '') . '</span> <strong>' . e($m['company']) . '</strong>: ' . e($m['preview']) . '</a>';
    ob_start(); ?>
    <div class="rem-ticker d-none d-md-flex<?= $msgs ? ' has-news' : '' ?>" role="region" aria-label="Today's reminders">
      <?php if (is_demo()): /* Demo copies: the label says so (and how long is left) instead of "Today" */ ?>
      <a class="rem-ticker-label rem-ticker-demo" href="<?= url('activate.php') ?>" title="Demo version — enter a licence key for the full version"><i class="bi bi-rocket-takeoff-fill"></i> <?= e(demo_badge_text()) ?><?= $total ? ' <span class="badge">' . $total . '</span>' : '' ?></a>
      <?php else: ?>
      <a class="rem-ticker-label" href="<?= url('admin/reminders/index.php') ?>"><i class="bi bi-bell-fill"></i> Today<?= $total ? ' <span class="badge">' . $total . '</span>' : '' ?></a>
      <?php endif; ?>
      <div class="rem-ticker-viewport">
        <?php if (!$items): ?>
          <span class="rem-ticker-empty<?= $msgs ? ' d-none' : '' ?>"><i class="bi bi-check2-circle"></i> No service reminders due today</span>
        <?php endif; ?>
        <?php if ($items || $sup): ?>
        <div class="rem-ticker-track<?= !$items && !$msgs ? ' d-none' : '' ?>">
          <?php for ($copy = 0; $copy < 2; $copy++): /* two copies = seamless loop */ ?>
          <div class="rem-ticker-run" <?= $copy ? 'aria-hidden="true"' : '' ?>>
            <?php if ($sup): ?><span class="sup-tick" data-sup-ticker><?php foreach ($msgs as $m) echo $msgHtml($m, (bool) $copy); ?></span><?php endif; ?>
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
            <?php if ($items): ?><a class="rem-item rem-all" href="<?= url('admin/reminders/index.php') ?>" <?= $copy ? 'tabindex="-1"' : '' ?>>All reminders →</a><?php endif; ?>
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
