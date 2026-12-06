<?php
/**
 * The illustrated side of the register / sign-in pages (register.php, signin.php): a drawn scene of the website and
 * the app (laptop dashboard, phone bill, GST receipt, WhatsApp, AI reading) with a few highlights. Pure SVG + CSS
 * (assets/css/company.css .scene), no images to load.
 */
function auth_scene_html(string $mode = 'register'): string
{
    $days = trial_days();
    [$kick, $head, $points] = $mode === 'signin'
        ? ['Welcome back', 'Your shop is waiting.', [['receipt', 'Bills, stock & dues — right where you left them'], ['phone', 'Same login on the website and the app'], ['shield-check', 'Your data backed up every night']]]
        : ["Free for $days days", 'Billing that works as fast as your counter.', [
            ['receipt', 'GST & cash bills in seconds, sent on WhatsApp'],
            ['stars', 'AI reads supplier bills from a photo'],
            ['mic', 'Speak a bill in Tamil or English'],
            ['phone', 'Website + Android app, one account']]];
    ob_start(); ?>
<aside class="scene" aria-hidden="false">
  <div class="scene-bg" aria-hidden="true"><i></i><i></i><i></i></div>
  <a class="scene-brand" href="<?= url('') ?>"><img src="<?= url('assets/img/logo-default.png') ?>" alt=""><b><?= e(APP_NAME) ?></b></a>
  <div class="scene-txt">
    <span class="scene-kick"><i class="bi bi-stars"></i> <?= e($kick) ?></span>
    <h2><?= e($head) ?></h2>
    <ul><?php foreach ($points as [$i, $t]): ?><li><span><i class="bi bi-<?= $i ?>"></i></span><?= e($t) ?></li><?php endforeach; ?></ul>
  </div>
  <svg class="scene-art" viewBox="0 0 540 380" role="img" aria-label="Billora on a laptop and a phone: a GST bill, a WhatsApp message and AI reading a supplier bill">
    <defs>
      <linearGradient id="sgScr" x1="0" y1="0" x2="1" y2="1"><stop offset="0" stop-color="#ffffff"/><stop offset="1" stop-color="#eef3ff"/></linearGradient>
      <linearGradient id="sgBar" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="#60a5fa"/><stop offset="1" stop-color="#2563eb"/></linearGradient>
      <linearGradient id="sgAi" x1="0" y1="0" x2="1" y2="0"><stop offset="0" stop-color="#8b5cf6"/><stop offset="1" stop-color="#06b6d4"/></linearGradient>
      <filter id="sgSh" x="-20%" y="-20%" width="140%" height="160%"><feDropShadow dx="0" dy="14" stdDeviation="14" flood-color="#0b1d51" flood-opacity=".35"/></filter>
    </defs>
    <!-- laptop -->
    <g filter="url(#sgSh)">
      <rect x="40" y="60" width="330" height="210" rx="14" fill="#0b1220"/>
      <rect x="50" y="70" width="310" height="190" rx="6" fill="url(#sgScr)"/>
      <rect x="50" y="70" width="62" height="190" fill="#0b1d51"/>
      <rect x="60" y="84" width="40" height="7" rx="3" fill="#fff" opacity=".9"/>
      <g fill="#94a3b8" opacity=".6"><rect x="60" y="104" width="34" height="5" rx="2"/><rect x="60" y="118" width="40" height="5" rx="2"/><rect x="60" y="132" width="30" height="5" rx="2"/><rect x="60" y="146" width="38" height="5" rx="2"/><rect x="60" y="160" width="32" height="5" rx="2"/></g>
      <rect x="56" y="100" width="50" height="13" rx="4" fill="#2563eb" opacity=".9"/>
      <g><rect x="124" y="82" width="70" height="38" rx="7" fill="#fff" stroke="#e2e8f5"/><rect x="132" y="90" width="34" height="5" rx="2" fill="#94a3b8"/><rect x="132" y="101" width="50" height="9" rx="3" fill="#0b1d51"/>
         <rect x="202" y="82" width="70" height="38" rx="7" fill="#fff" stroke="#e2e8f5"/><rect x="210" y="90" width="30" height="5" rx="2" fill="#94a3b8"/><rect x="210" y="101" width="44" height="9" rx="3" fill="#16a34a"/>
         <rect x="280" y="82" width="70" height="38" rx="7" fill="#fff" stroke="#e2e8f5"/><rect x="288" y="90" width="36" height="5" rx="2" fill="#94a3b8"/><rect x="288" y="101" width="40" height="9" rx="3" fill="#f59e0b"/></g>
      <rect x="124" y="128" width="226" height="80" rx="8" fill="#fff" stroke="#e2e8f5"/>
      <g fill="url(#sgBar)" class="scene-bars"><rect x="136" y="170" width="14" height="30" rx="3"/><rect x="158" y="158" width="14" height="42" rx="3"/><rect x="180" y="164" width="14" height="36" rx="3"/><rect x="202" y="148" width="14" height="52" rx="3"/><rect x="224" y="156" width="14" height="44" rx="3"/><rect x="246" y="140" width="14" height="60" rx="3"/><rect x="268" y="150" width="14" height="50" rx="3"/><rect x="290" y="136" width="14" height="64" rx="3"/><rect x="312" y="142" width="14" height="58" rx="3"/></g>
      <g fill="#e2e8f5"><rect x="124" y="216" width="226" height="10" rx="3"/><rect x="124" y="232" width="226" height="10" rx="3"/></g>
      <path d="M20 270h370l-14 18H34z" fill="#1e293b"/><rect x="170" y="270" width="70" height="5" rx="2" fill="#334155"/>
    </g>
    <!-- phone with the bill -->
    <g filter="url(#sgSh)" class="scene-phone">
      <rect x="372" y="92" width="128" height="250" rx="22" fill="#0b1220"/>
      <rect x="379" y="99" width="114" height="236" rx="16" fill="#fff"/>
      <rect x="379" y="99" width="114" height="34" rx="16" fill="#2563eb"/><rect x="379" y="117" width="114" height="16" fill="#2563eb"/>
      <rect x="390" y="111" width="50" height="7" rx="3" fill="#fff"/>
      <g fill="#e2e8f5"><rect x="390" y="145" width="92" height="20" rx="5"/><rect x="390" y="171" width="92" height="20" rx="5"/><rect x="390" y="197" width="92" height="20" rx="5"/></g>
      <g fill="#64748b"><rect x="396" y="152" width="40" height="5" rx="2"/><rect x="396" y="178" width="46" height="5" rx="2"/><rect x="396" y="204" width="36" height="5" rx="2"/></g>
      <g fill="#0b1d51"><rect x="456" y="152" width="20" height="5" rx="2"/><rect x="456" y="178" width="20" height="5" rx="2"/><rect x="456" y="204" width="20" height="5" rx="2"/></g>
      <rect x="390" y="228" width="92" height="30" rx="7" fill="#eef3ff"/><rect x="397" y="235" width="30" height="5" rx="2" fill="#64748b"/><rect x="397" y="245" width="52" height="8" rx="3" fill="#2563eb"/>
      <rect x="390" y="268" width="92" height="22" rx="8" fill="#16a34a"/><rect x="414" y="276" width="44" height="6" rx="3" fill="#fff"/>
      <rect x="416" y="318" width="40" height="4" rx="2" fill="#cbd5e1"/>
    </g>
    <!-- GST receipt -->
    <g class="scene-float f1" filter="url(#sgSh)">
      <path d="M300 10h100v86l-10-6-10 6-10-6-10 6-10-6-10 6-10-6-10 6-10-6-10 6z" fill="#fff"/>
      <rect x="312" y="22" width="56" height="7" rx="3" fill="#0b1d51"/><g fill="#cbd5e1"><rect x="312" y="38" width="76" height="4" rx="2"/><rect x="312" y="48" width="64" height="4" rx="2"/><rect x="312" y="58" width="70" height="4" rx="2"/></g>
      <rect x="312" y="70" width="44" height="7" rx="3" fill="#2563eb"/>
      <circle cx="398" cy="18" r="17" fill="#f5b301"/><text x="398" y="23" text-anchor="middle" font-family="system-ui,sans-serif" font-weight="800" font-size="12" fill="#0b1d51">GST</text>
    </g>
    <!-- WhatsApp -->
    <g class="scene-float f2" filter="url(#sgSh)">
      <rect x="0" y="300" width="196" height="46" rx="14" fill="#fff"/>
      <circle cx="24" cy="323" r="13" fill="#25d366"/><path d="M18 329l1.6-4.6a7 7 0 1 1 3 3z" fill="#fff"/>
      <text x="44" y="319" font-family="system-ui,sans-serif" font-weight="700" font-size="12" fill="#0b1d51">Bill sent on WhatsApp</text>
      <text x="44" y="335" font-family="system-ui,sans-serif" font-size="10.5" fill="#64748b">INV-1048 · ₹12,480 ✓✓</text>
    </g>
    <!-- AI read -->
    <g class="scene-float f3" filter="url(#sgSh)">
      <rect x="10" y="8" width="170" height="44" rx="14" fill="#fff"/>
      <rect x="20" y="18" width="24" height="24" rx="8" fill="url(#sgAi)"/><path d="M32 22l2 5 5 2-5 2-2 5-2-5-5-2 5-2z" fill="#fff"/>
      <text x="52" y="27" font-family="system-ui,sans-serif" font-weight="700" font-size="12" fill="#0b1d51">AI read 7 lines</text>
      <text x="52" y="42" font-family="system-ui,sans-serif" font-size="10.5" fill="#16a34a">Supplier bill ✓ matched</text>
    </g>
  </svg>
</aside>
<?php
    return (string) ob_get_clean();
}
