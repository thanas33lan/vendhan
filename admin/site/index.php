<?php
/**
 * Website manager: theme, colours, sections and all text / pictures of the public one-page site (index.php).
 * Saves into the `site_content` setting (includes/site.php). Privilege: site.manage.
 */
$PAGE_TITLE = 'Website';
$NAV = 'site';
require_once dirname(__DIR__, 2) . '/includes/header.php';
require_once APP_ROOT . '/includes/site.php';

const SITE_TABS = [
    'theme'        => ['Theme & colours',  'bi-palette'],
    'sections'     => ['Sections & order', 'bi-layout-three-columns'],
    'hero'         => ['Hero banner',      'bi-stars'],
    'stats'        => ['Numbers strip',    'bi-123'],
    'products'     => ['Products',         'bi-box-seam'],
    'services'     => ['Why choose us',    'bi-patch-check'],
    'brands'       => ['Brands',           'bi-award'],
    'about'        => ['About the shop',   'bi-shop'],
    'gallery'      => ['Gallery',          'bi-images'],
    'testimonials' => ['Customer reviews', 'bi-chat-quote'],
    'cta'          => ['Call-to-action',   'bi-megaphone'],
    'contact'      => ['Contact & footer', 'bi-geo-alt'],
    'seo'          => ['Google & sharing', 'bi-google'],
];
$tab = isset(SITE_TABS[get('tab')]) ? get('tab') : 'theme';

/* ------------------------------------------------------------------ save */
$str = fn($v, int $max = 300) => mb_substr(trim(str_replace("\r", '', (string) $v)), 0, $max);
$icon = fn($v) => preg_match('/^bi-[a-z0-9-]{1,40}$/', (string) $v) ? (string) $v : 'bi-star';
$errors = [];
/** Picture of a field: new upload wins, else the chosen / kept path if it is a valid site picture, else ''. */
$pic = function (string $key, $current) use (&$errors): string {
    $up = isset($_FILES['img']['name'][$key]) ? [
        'name' => $_FILES['img']['name'][$key], 'tmp_name' => $_FILES['img']['tmp_name'][$key],
        'error' => $_FILES['img']['error'][$key], 'size' => $_FILES['img']['size'][$key],
    ] : ['error' => UPLOAD_ERR_NO_FILE];
    [$rel, $err] = site_save_image($up);
    if ($err) $errors[] = e($err);
    if ($rel) return $rel;
    $current = (string) $current;
    return site_image_ok($current) ? $current : '';
};
/** Rows of a list editor in the order they were posted. */
$rows = function (string $field = 'items'): array {
    $r = $_POST[$field] ?? [];
    return is_array($r) ? $r : [];
};

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $part = (string) post('part');
    if (!isset(SITE_TABS[$part])) redirect('admin/site/index.php');
    if (post('action') === 'reset') {
        $keys = match ($part) { 'contact' => ['contact', 'footer'], 'sections' => ['sections', 'order'], default => [$part] };
        foreach ($keys as $k) site_reset($k);
        site_cleanup_uploads();
        flash(SITE_TABS[$part][0] . ' set back to the original.');
        redirect('admin/site/index.php?tab=' . $part);
    }
    $C = site_content();
    switch ($part) {
        case 'theme':
            $mode = in_array(post('mode'), ['light', 'dark', 'auto'], true) ? post('mode') : 'auto';
            site_save('theme', [
                'mode' => $mode, 'toggle' => post('toggle') ? 1 : 0,
                'primary' => site_color(post('primary'), '#ff6a00'), 'secondary' => site_color(post('secondary'), '#2563eb'),
                'font' => in_array(post('font'), SITE_FONTS, true) ? post('font') : 'Poppins',
                'radius' => max(0, min(32, (int) post('radius', 18))), 'animations' => post('animations') ? 1 : 0,
            ]);
            break;
        case 'sections':
            $order = array_values(array_filter((array) ($_POST['order'] ?? []), fn($k) => isset(SITE_SECTIONS[$k])));
            $on = (array) ($_POST['on'] ?? []);
            site_save('order', $order);
            $sections = [];
            foreach (array_keys(SITE_SECTIONS) as $k) $sections[$k] = ['on' => !empty($on[$k]) ? 1 : 0];
            site_save('sections', $sections);
            break;
        case 'hero':
            $h = $_POST['hero'] ?? [];
            site_save('hero', [
                'badge' => $str($h['badge'] ?? '', 80), 'title' => $str($h['title'] ?? '', 80), 'highlight' => $str($h['highlight'] ?? '', 80),
                'subtitle' => $str($h['subtitle'] ?? '', 400), 'btn1' => $str($h['btn1'] ?? '', 30), 'btn2' => $str($h['btn2'] ?? '', 30),
                'chips' => $str($h['chips'] ?? '', 300), 'image' => $pic('hero', $h['image'] ?? ''),
            ]);
            break;
        case 'stats':
            $items = [];
            foreach ($rows() as $r) {
                if (trim((string) ($r['value'] ?? '')) === '' && trim((string) ($r['label'] ?? '')) === '') continue;
                $items[] = ['value' => $str($r['value'] ?? '', 20), 'label' => $str($r['label'] ?? '', 40), 'icon' => $icon($r['icon'] ?? '')];
            }
            site_save('stats', ['items' => array_slice($items, 0, 4)]);
            break;
        case 'products':
        case 'services':
        case 'gallery':
        case 'testimonials':
            $items = [];
            foreach ($rows() as $i => $r) {
                $row = match ($part) {
                    'products' => ['title' => $str($r['title'] ?? '', 60), 'tag' => $str($r['tag'] ?? '', 40), 'text' => $str($r['text'] ?? '', 240), 'image' => $pic((string) $i, $r['image'] ?? '')],
                    'services' => ['icon' => $icon($r['icon'] ?? ''), 'title' => $str($r['title'] ?? '', 60), 'text' => $str($r['text'] ?? '', 240)],
                    'gallery' => ['image' => $pic((string) $i, $r['image'] ?? ''), 'caption' => $str($r['caption'] ?? '', 60)],
                    'testimonials' => ['name' => $str($r['name'] ?? '', 60), 'place' => $str($r['place'] ?? '', 60), 'rating' => max(1, min(5, (int) ($r['rating'] ?? 5))), 'text' => $str($r['text'] ?? '', 400)],
                };
                $empty = $part === 'gallery' ? $row['image'] === '' : trim($row[$part === 'testimonials' ? 'text' : 'title']) === '';
                if (!$empty) $items[] = $row;
            }
            $head = $_POST['head'] ?? [];
            $val = ['kicker' => $str($head['kicker'] ?? '', 40), 'title' => $str($head['title'] ?? '', 100), 'items' => $items];
            if ($part !== 'testimonials') $val['subtitle'] = $str($head['subtitle'] ?? '', 240);
            site_save($part, $val);
            break;
        case 'brands':
            $b = $_POST['brands'] ?? [];
            site_save('brands', ['kicker' => $str($b['kicker'] ?? '', 40), 'title' => $str($b['title'] ?? '', 100), 'list' => $str($b['list'] ?? '', 2000)]);
            break;
        case 'about':
            $a = $_POST['about'] ?? [];
            site_save('about', [
                'kicker' => $str($a['kicker'] ?? '', 40), 'title' => $str($a['title'] ?? '', 100), 'text' => $str($a['text'] ?? '', 3000),
                'points' => $str($a['points'] ?? '', 1000), 'image' => $pic('about', $a['image'] ?? ''),
                'badge_value' => $str($a['badge_value'] ?? '', 20), 'badge_label' => $str($a['badge_label'] ?? '', 40),
            ]);
            break;
        case 'cta':
            $c = $_POST['cta'] ?? [];
            site_save('cta', ['title' => $str($c['title'] ?? '', 100), 'text' => $str($c['text'] ?? '', 300), 'button' => $str($c['button'] ?? '', 30)]);
            break;
        case 'contact':
            $c = $_POST['contact'] ?? [];
            site_save('contact', [
                'kicker' => $str($c['kicker'] ?? '', 40), 'title' => $str($c['title'] ?? '', 100), 'hours' => $str($c['hours'] ?? '', 300),
                'whatsapp' => preg_replace('/[^\d+ ]/', '', $str($c['whatsapp'] ?? '', 20)), 'map' => !empty($c['map']) ? 1 : 0,
                'map_query' => $str($c['map_query'] ?? '', 200), 'show_gstin' => !empty($c['show_gstin']) ? 1 : 0, 'form' => !empty($c['form']) ? 1 : 0,
            ]);
            $f = $_POST['footer'] ?? [];
            site_save('footer', ['about' => $str($f['about'] ?? '', 300), 'login_link' => !empty($f['login_link']) ? 1 : 0]);
            break;
        case 'seo':
            $s = $_POST['seo'] ?? [];
            site_save('seo', ['title' => $str($s['title'] ?? '', 70), 'description' => $str($s['description'] ?? '', 300)]);
            break;
    }
    site_cleanup_uploads();
    if ($errors) flash('Saved, but some pictures were not used: ' . implode('; ', array_unique($errors)), 'warning');
    else flash(SITE_TABS[$part][0] . ' saved. <a href="' . e(url('')) . '" target="_blank" rel="noopener">See the website →</a>');
    redirect('admin/site/index.php?tab=' . $part);
}

/* ------------------------------------------------------------------ view helpers */
$C = site_content();
$tokens = site_tokens();
$builtins = site_builtin_images();

/** Picture chooser: preview + upload + pick built-in artwork + remove. $key = the img[...] upload key. */
function pic_field(string $name, string $key, string $value, array $builtins, string $hint = ''): string
{
    $src = site_img($value);
    $id = 'pf' . substr(md5($name . $key), 0, 8);
    $o = '<div class="site-pic" id="' . $id . '">'
       . '<div class="site-pic-prev">' . ($src ? '<img src="' . e($src) . '" alt="">' : '<span><i class="bi bi-image"></i><br>No picture</span>') . '</div>'
       . '<div class="site-pic-ctl">'
       . '<input type="hidden" name="' . e($name) . '" value="' . e($value) . '" data-pic-value>'
       . '<input type="file" class="form-control form-control-sm" name="img[' . e($key) . ']" accept="image/jpeg,image/png,image/webp,image/gif" data-pic-file>'
       . '<div class="d-flex gap-2 mt-2 flex-wrap">'
       . '<div class="dropdown"><button class="btn btn-sm btn-outline-secondary dropdown-toggle" type="button" data-bs-toggle="dropdown"><i class="bi bi-grid-3x3-gap"></i> Ready-made art</button>'
       . '<div class="dropdown-menu site-art-menu p-2">';
    foreach ($builtins as $b) {
        $o .= '<button type="button" class="site-art" data-art="' . e($b) . '" data-src="' . e(site_img($b)) . '" title="' . e(ucfirst(pathinfo($b, PATHINFO_FILENAME))) . '"><img src="' . e(site_img($b)) . '" alt="" loading="lazy"></button>';
    }
    $o .= '</div></div>'
       . '<button type="button" class="btn btn-sm btn-outline-danger" data-pic-clear><i class="bi bi-x-lg"></i> Remove</button>'
       . '</div>'
       . ($hint ? '<div class="form-text">' . $hint . '</div>' : '')
       . '</div></div>';
    return $o;
}
function icon_select(string $name, string $value): string
{
    $o = '<div class="input-group input-group-sm site-icon"><span class="input-group-text"><i class="bi ' . e($value) . '"></i></span><select class="form-select form-select-sm" name="' . e($name) . '">';
    foreach (SITE_ICONS as $i) $o .= '<option value="' . $i . '"' . ($i === $value ? ' selected' : '') . '>' . e(ucwords(str_replace(['bi-', '-'], ['', ' '], $i))) . '</option>';
    return $o . '</select></div>';
}
function head_fields(array $sec, bool $subtitle = true): string
{
    $o = '<div class="row g-3 mb-4">'
       . '<div class="col-md-4"><label class="form-label">Small heading</label><input class="form-control" name="head[kicker]" value="' . e($sec['kicker'] ?? '') . '"></div>'
       . '<div class="col-md-8"><label class="form-label">Title</label><input class="form-control" name="head[title]" value="' . e($sec['title'] ?? '') . '"></div>';
    if ($subtitle) $o .= '<div class="col-12"><label class="form-label">Sub-title</label><input class="form-control" name="head[subtitle]" value="' . e($sec['subtitle'] ?? '') . '"></div>';
    return $o . '</div>';
}
function row_tools(): string
{
    return '<div class="site-row-tools"><button type="button" class="btn btn-sm btn-light" data-row-up title="Move up"><i class="bi bi-arrow-up"></i></button>'
         . '<button type="button" class="btn btn-sm btn-light" data-row-down title="Move down"><i class="bi bi-arrow-down"></i></button>'
         . '<button type="button" class="btn btn-sm btn-light text-danger" data-row-del title="Delete"><i class="bi bi-trash"></i></button></div>';
}
/** One row of a list editor. $i is the row key ('__i__' in the template). */
function list_row(string $part, string $i, array $r, array $builtins): string
{
    $n = fn($f) => 'items[' . $i . '][' . $f . ']';
    $v = fn($f, $d = '') => e($r[$f] ?? $d);
    $body = match ($part) {
        'stats' => '<div class="row g-2"><div class="col-md-3"><label class="form-label small">Number</label><input class="form-control" name="' . $n('value') . '" value="' . $v('value') . '" placeholder="e.g. {parts}+"></div>'
                 . '<div class="col-md-5"><label class="form-label small">Label</label><input class="form-control" name="' . $n('label') . '" value="' . $v('label') . '"></div>'
                 . '<div class="col-md-4"><label class="form-label small">Icon</label>' . icon_select($n('icon'), (string) ($r['icon'] ?? 'bi-star')) . '</div></div>',
        'products' => '<div class="row g-3"><div class="col-md-5">' . pic_field($n('image'), $i, (string) ($r['image'] ?? ''), $builtins) . '</div>'
                 . '<div class="col-md-7"><div class="row g-2"><div class="col-sm-7"><label class="form-label small">Name</label><input class="form-control" name="' . $n('title') . '" value="' . $v('title') . '"></div>'
                 . '<div class="col-sm-5"><label class="form-label small">Tag on picture</label><input class="form-control" name="' . $n('tag') . '" value="' . $v('tag') . '"></div>'
                 . '<div class="col-12"><label class="form-label small">Short description</label><textarea class="form-control" rows="3" name="' . $n('text') . '">' . $v('text') . '</textarea></div></div></div></div>',
        'services' => '<div class="row g-2"><div class="col-md-4"><label class="form-label small">Icon</label>' . icon_select($n('icon'), (string) ($r['icon'] ?? 'bi-star')) . '</div>'
                 . '<div class="col-md-8"><label class="form-label small">Title</label><input class="form-control" name="' . $n('title') . '" value="' . $v('title') . '"></div>'
                 . '<div class="col-12"><label class="form-label small">Text</label><input class="form-control" name="' . $n('text') . '" value="' . $v('text') . '"></div></div>',
        'gallery' => '<div class="row g-3 align-items-start"><div class="col-md-7">' . pic_field($n('image'), $i, (string) ($r['image'] ?? ''), $builtins) . '</div>'
                 . '<div class="col-md-5"><label class="form-label small">Caption</label><input class="form-control" name="' . $n('caption') . '" value="' . $v('caption') . '"></div></div>',
        'testimonials' => '<div class="row g-2"><div class="col-md-4"><label class="form-label small">Name</label><input class="form-control" name="' . $n('name') . '" value="' . $v('name') . '"></div>'
                 . '<div class="col-md-5"><label class="form-label small">Who / place</label><input class="form-control" name="' . $n('place') . '" value="' . $v('place') . '"></div>'
                 . '<div class="col-md-3"><label class="form-label small">Stars</label><select class="form-select" name="' . $n('rating') . '">'
                 . implode('', array_map(fn($s) => '<option value="' . $s . '"' . ((int) ($r['rating'] ?? 5) === $s ? ' selected' : '') . '>' . str_repeat('★', $s) . '</option>', [5, 4, 3, 2, 1])) . '</select></div>'
                 . '<div class="col-12"><label class="form-label small">Review</label><textarea class="form-control" rows="2" name="' . $n('text') . '">' . $v('text') . '</textarea></div></div>',
    };
    return '<div class="site-row card mb-3" data-row><div class="card-body">' . row_tools() . $body . '</div></div>';
}
function list_editor(string $part, array $items, array $builtins, string $addLabel, int $max = 24): string
{
    $o = '<div data-list data-max="' . $max . '">';
    foreach (array_values($items) as $i => $r) $o .= list_row($part, (string) $i, $r, $builtins);
    $o .= '</div><template data-row-tpl>' . list_row($part, '__i__', [], $builtins) . '</template>'
        . '<button type="button" class="btn btn-outline-primary" data-row-add><i class="bi bi-plus-lg"></i> ' . e($addLabel) . '</button>';
    return $o;
}
$tokenHelp = 'Live numbers you can type anywhere: ' . implode(' · ', array_map(fn($k, $v) => '<code>' . $k . '</code> = ' . e($v), array_keys($tokens), $tokens));
?>
<style>
.site-nav .list-group-item { display: flex; align-items: center; gap: .6rem; border: 0; border-radius: 10px !important; margin-bottom: 2px; font-weight: 500; }
.site-nav .list-group-item.active { background: var(--brand, #3a57e8); color: #fff; }
.site-nav .list-group-item .dot { margin-left: auto; width: 8px; height: 8px; border-radius: 50%; background: #22c55e; }
.site-nav .list-group-item .dot.off { background: #cbd5e1; }
.site-pic { display: flex; flex-wrap: wrap; gap: 12px; align-items: flex-start; }
.site-pic-prev { width: 132px; flex: none; aspect-ratio: 4/3; border-radius: 10px; overflow: hidden; background: #0d121c; display: grid; place-items: center; color: #94a3b8; font-size: .75rem; text-align: center; border: 1px solid rgba(0,0,0,.08); }
.site-pic-prev img { width: 100%; height: 100%; object-fit: cover; }
.site-pic-ctl { flex: 1 1 200px; min-width: 0; }
.site-art-menu { width: 300px; display: grid !important; grid-template-columns: repeat(3, 1fr); gap: 6px; }
.site-art-menu:not(.show) { display: none !important; }
.site-art { border: 2px solid transparent; padding: 0; border-radius: 8px; overflow: hidden; background: none; aspect-ratio: 4/3; }
.site-art:hover { border-color: var(--brand, #3a57e8); }
.site-art img { width: 100%; height: 100%; object-fit: cover; }
.site-row { position: relative; border: 1px solid rgba(0,0,0,.08); box-shadow: none; }
.site-row-tools { position: absolute; right: 10px; top: 8px; display: flex; gap: 4px; z-index: 2; }
.site-row .card-body { padding-top: 2.6rem; }
.preset { border: 1px solid rgba(0,0,0,.1); border-radius: 12px; padding: 8px 10px; display: flex; align-items: center; gap: 8px; background: transparent; font-size: .85rem; }
.preset i { width: 22px; height: 22px; border-radius: 50%; display: inline-block; }
.preset:hover { border-color: var(--brand, #3a57e8); }
.theme-demo { border-radius: 16px; padding: 22px; color: #fff; position: relative; overflow: hidden; }
.theme-demo .b { display: inline-block; margin-top: 12px; padding: .55rem 1rem; border-radius: 999px; background: #fff; color: #111; font-weight: 600; font-size: .85rem; }
.sec-row { display: flex; align-items: center; gap: 12px; padding: 10px 12px; border: 1px solid rgba(0,0,0,.08); border-radius: 12px; margin-bottom: 8px; background: var(--bs-body-bg, #fff); }
.sec-row .bi { font-size: 1.15rem; opacity: .8; }
.sec-row .form-switch { margin: 0 0 0 auto; }
html.dark .site-row, html.dark .sec-row, html.dark .preset, html.dark .site-pic-prev { border-color: rgba(255,255,255,.1); }
.preview-frame { width: 100%; height: 70vh; border: 0; border-radius: 12px; background: #fff; }
.preview-wrap.phone .preview-frame { width: 390px; max-width: 100%; display: block; margin: 0 auto; }
</style>

<div class="d-flex flex-wrap align-items-center gap-2 mb-3">
  <h4 class="mb-0 me-auto">Website</h4>
  <button type="button" class="btn btn-outline-secondary" data-bs-toggle="modal" data-bs-target="#previewModal"><i class="bi bi-eye"></i> Preview</button>
  <a class="btn btn-primary" href="<?= e(url('')) ?>" target="_blank" rel="noopener"><i class="bi bi-box-arrow-up-right"></i> Open website</a>
</div>
<p class="text-muted small mb-4">
  This is the public page people see at <a href="<?= e(url('')) ?>" target="_blank" rel="noopener"><?= e(url('')) ?></a>.
  Shop name, logo, phone, email, address and GSTIN come from <?= can('settings.view') ? '<a href="' . e(url('admin/settings/index.php')) . '">Settings → Company</a>' : 'Settings → Company' ?>.
</p>

<div class="row g-4">
  <div class="col-lg-3">
    <div class="card"><div class="card-body p-2 list-group site-nav">
      <?php foreach (SITE_TABS as $k => [$label, $ic]): ?>
      <a class="list-group-item list-group-item-action<?= $tab === $k ? ' active' : '' ?>" href="?tab=<?= $k ?>">
        <i class="bi <?= $ic ?>"></i><?= e($label) ?>
        <?php if (isset(SITE_SECTIONS[$k])): $shown = !empty($C['sections'][$k]['on']); ?><span class="dot<?= $shown ? '' : ' off' ?>" title="<?= $shown ? 'Shown on the website' : 'Hidden on the website' ?>"></span><?php endif; ?>
      </a>
      <?php endforeach; ?>
    </div></div>
  </div>

  <div class="col-lg-9">
    <form method="post" enctype="multipart/form-data" class="card" id="siteForm"><div class="card-body p-4">
      <?= csrf_field() ?><input type="hidden" name="part" value="<?= e($tab) ?>">
      <div class="d-flex align-items-center gap-2 mb-4">
        <h5 class="mb-0"><i class="bi <?= SITE_TABS[$tab][1] ?> me-1"></i> <?= e(SITE_TABS[$tab][0]) ?></h5>
        <?php if (isset(SITE_SECTIONS[$tab])): ?>
          <span class="badge <?= empty($C['sections'][$tab]['on']) ? 'bg-secondary' : 'bg-success' ?> ms-2"><?= empty($C['sections'][$tab]['on']) ? 'Hidden' : 'Shown' ?></span>
          <a class="small ms-1" href="?tab=sections">change</a>
        <?php endif; ?>
      </div>

<?php switch ($tab):
case 'theme': $T = $C['theme']; ?>
      <div class="row g-4">
        <div class="col-md-7">
          <label class="form-label fw-semibold">Light or dark</label>
          <div class="btn-group w-100 mb-2" role="group">
            <?php foreach (['light' => ['Light', 'bi-sun'], 'dark' => ['Dark', 'bi-moon-stars'], 'auto' => ['Auto (follow device)', 'bi-circle-half']] as $m => [$l, $i]): ?>
            <input type="radio" class="btn-check" name="mode" id="mode<?= $m ?>" value="<?= $m ?>"<?= $T['mode'] === $m ? ' checked' : '' ?>>
            <label class="btn btn-outline-primary" for="mode<?= $m ?>"><i class="bi <?= $i ?>"></i> <?= $l ?></label>
            <?php endforeach; ?>
          </div>
          <div class="form-check form-switch mb-4">
            <input class="form-check-input" type="checkbox" role="switch" id="toggle" name="toggle" value="1"<?= $T['toggle'] ? ' checked' : '' ?>>
            <label class="form-check-label" for="toggle">Show a light / dark switch to visitors</label>
          </div>

          <label class="form-label fw-semibold">Colour presets</label>
          <div class="d-flex flex-wrap gap-2 mb-3">
            <?php foreach (SITE_PRESETS as $name => [$a, $b]): ?>
            <button type="button" class="preset" data-preset="<?= $a ?>,<?= $b ?>"><i style="background:linear-gradient(135deg,<?= $a ?> 50%,<?= $b ?> 50%)"></i><?= e($name) ?></button>
            <?php endforeach; ?>
          </div>
          <div class="row g-3 mb-4">
            <div class="col-6"><label class="form-label">Main colour</label><div class="d-flex gap-2"><input type="color" class="form-control form-control-color" id="cP" name="primary" value="<?= e($T['primary']) ?>"><input class="form-control" data-hex-for="cP" value="<?= e($T['primary']) ?>" maxlength="7"></div></div>
            <div class="col-6"><label class="form-label">Second colour</label><div class="d-flex gap-2"><input type="color" class="form-control form-control-color" id="cS" name="secondary" value="<?= e($T['secondary']) ?>"><input class="form-control" data-hex-for="cS" value="<?= e($T['secondary']) ?>" maxlength="7"></div></div>
          </div>
          <div class="row g-3">
            <div class="col-sm-6"><label class="form-label">Font</label>
              <select class="form-select" name="font" id="fontSel"><?php foreach (SITE_FONTS as $f): ?><option<?= $T['font'] === $f ? ' selected' : '' ?>><?= e($f) ?></option><?php endforeach; ?></select></div>
            <div class="col-sm-6"><label class="form-label">Corner roundness: <b id="radiusVal"><?= (int) $T['radius'] ?></b>px</label>
              <input type="range" class="form-range" name="radius" id="radius" min="0" max="32" value="<?= (int) $T['radius'] ?>"></div>
          </div>
          <div class="form-check form-switch mt-3">
            <input class="form-check-input" type="checkbox" role="switch" id="animations" name="animations" value="1"<?= $T['animations'] ? ' checked' : '' ?>>
            <label class="form-check-label" for="animations">Animations (moving gears, scroll effects, glow)</label>
          </div>
        </div>
        <div class="col-md-5">
          <label class="form-label fw-semibold">Sample</label>
          <div class="theme-demo" id="themeDemo">
            <div class="small opacity-75 text-uppercase fw-semibold" style="letter-spacing:.14em"><?= e(trim((string) strtok((string) ($C['hero']['badge'] ?? ''), '·')) ?: 'Your shop') ?></div>
            <div class="fs-4 fw-bold lh-sm mt-1"><?= e(trim(($C['hero']['title'] ?? '') . ' ' . ($C['hero']['highlight'] ?? ''))) ?></div>
            <span class="b" id="demoBtn">Call now</span>
          </div>
          <p class="small text-muted mt-3 mb-0">Buttons, highlights and icons use the main colour; gradients blend into the second colour.</p>
        </div>
      </div>
<?php break;

case 'sections': ?>
      <p class="text-muted">Switch sections on or off and change their order with the arrows. The top menu follows this order.</p>
      <div data-list>
        <?php foreach ($C['order'] as $k): [$l, $ic] = SITE_SECTIONS[$k]; ?>
        <div class="sec-row" data-row>
          <input type="hidden" name="order[]" value="<?= $k ?>">
          <i class="bi <?= $ic ?>"></i><a href="?tab=<?= $k ?>" class="fw-semibold text-body"><?= e($l) ?></a>
          <div class="form-check form-switch"><input class="form-check-input" type="checkbox" role="switch" name="on[<?= $k ?>]" value="1"<?= !empty($C['sections'][$k]['on']) ? ' checked' : '' ?> aria-label="Show <?= e($l) ?>"></div>
          <button type="button" class="btn btn-sm btn-light" data-row-up title="Move up"><i class="bi bi-arrow-up"></i></button>
          <button type="button" class="btn btn-sm btn-light" data-row-down title="Move down"><i class="bi bi-arrow-down"></i></button>
        </div>
        <?php endforeach; ?>
      </div>
<?php break;

case 'hero': $H = $C['hero']; ?>
      <div class="row g-3">
        <div class="col-12"><label class="form-label">Small badge text</label><input class="form-control" name="hero[badge]" value="<?= e($H['badge']) ?>"></div>
        <div class="col-md-6"><label class="form-label">Big title</label><input class="form-control" name="hero[title]" value="<?= e($H['title']) ?>"></div>
        <div class="col-md-6"><label class="form-label">Coloured part of the title</label><input class="form-control" name="hero[highlight]" value="<?= e($H['highlight']) ?>"></div>
        <div class="col-12"><label class="form-label">Text under the title</label><textarea class="form-control" rows="3" name="hero[subtitle]"><?= e($H['subtitle']) ?></textarea></div>
        <div class="col-md-6"><label class="form-label">Call button <span class="text-muted fw-normal">(empty = hide)</span></label><input class="form-control" name="hero[btn1]" value="<?= e($H['btn1']) ?>"></div>
        <div class="col-md-6"><label class="form-label">WhatsApp button <span class="text-muted fw-normal">(empty = hide)</span></label><input class="form-control" name="hero[btn2]" value="<?= e($H['btn2']) ?>"></div>
        <div class="col-md-6"><label class="form-label">Tick points <span class="text-muted fw-normal">(one per line)</span></label><textarea class="form-control" rows="3" name="hero[chips]"><?= e($H['chips']) ?></textarea></div>
        <div class="col-md-6"><label class="form-label">Picture</label>
          <?= pic_field('hero[image]', 'hero', (string) $H['image'], $builtins, 'Leave empty to show the <b>animated engine artwork</b> (it takes your theme colours). A shop photo works well here.') ?></div>
      </div>
      <div class="form-text mt-3"><?= $tokenHelp ?></div>
<?php break;

case 'stats': ?>
      <p class="text-muted">Up to four numbers shown in the strip under the banner. The first one also floats on the hero picture.</p>
      <?= list_editor('stats', $C['stats']['items'], $builtins, 'Add number', 4) ?>
      <div class="form-text mt-3"><?= $tokenHelp ?></div>
<?php break;

case 'products': ?>
      <?= head_fields($C['products']) ?>
      <h6 class="mb-3">Product cards <span class="text-muted fw-normal small">— each card has an “Ask price” link that opens WhatsApp</span></h6>
      <?= list_editor('products', $C['products']['items'], $builtins, 'Add product card') ?>
<?php break;

case 'services': ?>
      <?= head_fields($C['services']) ?>
      <?= list_editor('services', $C['services']['items'], $builtins, 'Add reason', 12) ?>
<?php break;

case 'brands': $B = $C['brands']; ?>
      <div class="row g-3">
        <div class="col-md-4"><label class="form-label">Small heading</label><input class="form-control" name="brands[kicker]" value="<?= e($B['kicker']) ?>"></div>
        <div class="col-md-8"><label class="form-label">Title</label><input class="form-control" name="brands[title]" value="<?= e($B['title']) ?>"></div>
        <div class="col-12"><label class="form-label">Brand names <span class="text-muted fw-normal">(one per line — they scroll across the page)</span></label>
          <textarea class="form-control" rows="10" name="brands[list]"><?= e($B['list']) ?></textarea></div>
      </div>
<?php break;

case 'about': $A = $C['about']; ?>
      <div class="row g-3">
        <div class="col-md-4"><label class="form-label">Small heading</label><input class="form-control" name="about[kicker]" value="<?= e($A['kicker']) ?>"></div>
        <div class="col-md-8"><label class="form-label">Title</label><input class="form-control" name="about[title]" value="<?= e($A['title']) ?>"></div>
        <div class="col-12"><label class="form-label">Story <span class="text-muted fw-normal">(empty line = new paragraph)</span></label><textarea class="form-control" rows="6" name="about[text]"><?= e($A['text']) ?></textarea></div>
        <div class="col-md-6"><label class="form-label">Tick points <span class="text-muted fw-normal">(one per line)</span></label><textarea class="form-control" rows="5" name="about[points]"><?= e($A['points']) ?></textarea></div>
        <div class="col-md-6"><label class="form-label">Picture</label><?= pic_field('about[image]', 'about', (string) $A['image'], $builtins) ?>
          <div class="row g-2 mt-2">
            <div class="col-5"><label class="form-label small">Badge number</label><input class="form-control" name="about[badge_value]" value="<?= e($A['badge_value']) ?>"></div>
            <div class="col-7"><label class="form-label small">Badge text</label><input class="form-control" name="about[badge_label]" value="<?= e($A['badge_label']) ?>"></div>
          </div>
        </div>
      </div>
      <div class="form-text mt-3"><?= $tokenHelp ?></div>
<?php break;

case 'gallery': ?>
      <?= head_fields($C['gallery']) ?>
      <p class="text-muted small">Tip: the 1st, 7th, 13th … picture is shown big. Shop photos from your phone are fine — they are resized automatically.</p>
      <?= list_editor('gallery', $C['gallery']['items'], $builtins, 'Add picture', 24) ?>
<?php break;

case 'testimonials': ?>
      <?= head_fields($C['testimonials'], false) ?>
      <?= list_editor('testimonials', $C['testimonials']['items'], $builtins, 'Add review', 12) ?>
<?php break;

case 'cta': $X = $C['cta']; ?>
      <div class="row g-3">
        <div class="col-md-8"><label class="form-label">Title</label><input class="form-control" name="cta[title]" value="<?= e($X['title']) ?>"></div>
        <div class="col-md-4"><label class="form-label">Button</label><input class="form-control" name="cta[button]" value="<?= e($X['button']) ?>"></div>
        <div class="col-12"><label class="form-label">Text</label><textarea class="form-control" rows="2" name="cta[text]"><?= e($X['text']) ?></textarea></div>
      </div>
<?php break;

case 'contact': $K = $C['contact']; $F = $C['footer']; ?>
      <div class="alert alert-light border small mb-4">
        <b>From Settings → Company:</b>
        <?= e(company_name()) ?> · <?= e(setting('company_phone', '') ?: 'no phone') ?> · <?= e(setting('company_email', '') ?: 'no email') ?><br>
        <?= e(setting('company_address', '') ?: 'No address yet') ?><?= setting('company_gstin', '') ? ' · GSTIN ' . e(setting('company_gstin')) : '' ?>
        <?php if (can('settings.company')): ?> — <a href="<?= e(url('admin/settings/index.php')) ?>">edit</a><?php endif; ?>
      </div>
      <div class="row g-3">
        <div class="col-md-4"><label class="form-label">Small heading</label><input class="form-control" name="contact[kicker]" value="<?= e($K['kicker']) ?>"></div>
        <div class="col-md-8"><label class="form-label">Title</label><input class="form-control" name="contact[title]" value="<?= e($K['title']) ?>"></div>
        <div class="col-md-6"><label class="form-label">Opening hours <span class="text-muted fw-normal">(one per line)</span></label><textarea class="form-control" rows="3" name="contact[hours]"><?= e($K['hours']) ?></textarea></div>
        <div class="col-md-6"><label class="form-label">WhatsApp number <span class="text-muted fw-normal">(empty = shop phone)</span></label><input class="form-control" name="contact[whatsapp]" value="<?= e($K['whatsapp']) ?>" placeholder="<?= e(setting('company_phone', '')) ?>">
          <div class="form-check form-switch mt-3"><input class="form-check-input" type="checkbox" role="switch" id="cForm" name="contact[form]" value="1"<?= $K['form'] ? ' checked' : '' ?>><label class="form-check-label" for="cForm">Enquiry form (sends to WhatsApp)</label></div>
          <div class="form-check form-switch"><input class="form-check-input" type="checkbox" role="switch" id="cGst" name="contact[show_gstin]" value="1"<?= $K['show_gstin'] ? ' checked' : '' ?>><label class="form-check-label" for="cGst">Show GSTIN</label></div>
        </div>
        <div class="col-md-4"><div class="form-check form-switch mt-md-4"><input class="form-check-input" type="checkbox" role="switch" id="cMap" name="contact[map]" value="1"<?= $K['map'] ? ' checked' : '' ?>><label class="form-check-label" for="cMap">Show Google map</label></div></div>
        <div class="col-md-8"><label class="form-label">Map search <span class="text-muted fw-normal">(empty = shop address; or type the shop name as on Google Maps)</span></label><input class="form-control" name="contact[map_query]" value="<?= e($K['map_query']) ?>"></div>
      </div>
      <hr class="my-4">
      <h6>Footer</h6>
      <div class="row g-3">
        <div class="col-12"><label class="form-label">Short text about the shop</label><textarea class="form-control" rows="2" name="footer[about]"><?= e($F['about']) ?></textarea></div>
        <div class="col-12"><div class="form-check form-switch"><input class="form-check-input" type="checkbox" role="switch" id="fLogin" name="footer[login_link]" value="1"<?= $F['login_link'] ? ' checked' : '' ?>><label class="form-check-label" for="fLogin">“Staff login” link in the footer</label></div>
          <div class="form-text">When off, staff open <code><?= e(url('admin/login.php')) ?></code> directly.</div></div>
      </div>
<?php break;

case 'seo': $G = $C['seo']; ?>
      <div class="row g-3">
        <div class="col-12"><label class="form-label">Page title <span class="text-muted fw-normal">(browser tab and Google; empty = “<?= e(site_default_title()) ?>”)</span></label>
          <input class="form-control" name="seo[title]" value="<?= e($G['title']) ?>" maxlength="70"></div>
        <div class="col-12"><label class="form-label">Description <span class="text-muted fw-normal">(shown by Google and when the link is shared on WhatsApp)</span></label>
          <textarea class="form-control" rows="3" name="seo[description]" maxlength="300"><?= e($G['description']) ?></textarea></div>
      </div>
      <div class="border rounded-3 p-3 mt-4" style="max-width:600px">
        <div class="small text-success"><?= e(preg_replace('#^https?://#', '', (isset($_SERVER['HTTP_HOST']) ? $_SERVER['HTTP_HOST'] : '') . url(''))) ?></div>
        <div class="fs-5" style="color:#1a0dab"><?= e(trim($G['title']) ?: site_default_title()) ?></div>
        <div class="small text-muted"><?= e(site_text($G['description'])) ?></div>
      </div>
<?php break;
endswitch; ?>

      <div class="d-flex flex-wrap gap-2 mt-4 pt-3 border-top">
        <button class="btn btn-primary"><i class="bi bi-check2-circle"></i> Save</button>
        <a class="btn btn-light" href="?tab=<?= e($tab) ?>">Undo changes</a>
        <button class="btn btn-outline-secondary ms-auto" name="action" value="reset" formnovalidate
                onclick="return confirm('Set <?= e(SITE_TABS[$tab][0]) ?> back to the original text and pictures?')"><i class="bi bi-arrow-counterclockwise"></i> Reset to original</button>
      </div>
    </div></form>
  </div>
</div>

<div class="modal fade" id="previewModal" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog modal-xl modal-dialog-centered"><div class="modal-content">
    <div class="modal-header py-2">
      <div class="btn-group btn-group-sm" role="group">
        <button type="button" class="btn btn-outline-secondary active" data-preview="desktop"><i class="bi bi-laptop"></i> Computer</button>
        <button type="button" class="btn btn-outline-secondary" data-preview="phone"><i class="bi bi-phone"></i> Phone</button>
      </div>
      <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
    </div>
    <div class="modal-body preview-wrap"><iframe class="preview-frame" title="Website preview" data-src="<?= e(url('')) ?>"></iframe></div>
  </div></div>
</div>

<script>
(function () {
  // ---- list editors: add / delete / move rows
  var seq = Date.now();
  document.querySelectorAll('[data-row-add]').forEach(function (btn) {
    var list = btn.parentNode.querySelector('[data-list]'), tpl = btn.parentNode.querySelector('template[data-row-tpl]');
    function sync() { btn.disabled = list.querySelectorAll('[data-row]').length >= +list.dataset.max; }
    sync();
    btn.addEventListener('click', function () {
      var html = tpl.innerHTML.replace(/__i__/g, 'n' + (seq++));
      list.insertAdjacentHTML('beforeend', html);
      var row = list.lastElementChild; row.scrollIntoView({ behavior: 'smooth', block: 'center' });
      var f = row.querySelector('input:not([type=hidden]):not([type=file]), textarea'); if (f) f.focus();
      sync();
    });
    list.addEventListener('click', function (e) { if (e.target.closest('[data-row-del]')) setTimeout(sync); });
  });
  document.addEventListener('click', function (e) {
    var b = e.target.closest('[data-row-up], [data-row-down], [data-row-del]');
    if (!b) return;
    var row = b.closest('[data-row]');
    if (b.hasAttribute('data-row-del')) { row.remove(); return; }
    if (b.hasAttribute('data-row-up') && row.previousElementSibling) row.parentNode.insertBefore(row, row.previousElementSibling);
    if (b.hasAttribute('data-row-down') && row.nextElementSibling) row.parentNode.insertBefore(row.nextElementSibling, row);
  });

  // ---- picture fields: preview a chosen file, pick ready-made art, remove
  function prev(box, src) { box.querySelector('.site-pic-prev').innerHTML = src ? '<img src="' + src + '" alt="">' : '<span><i class="bi bi-image"></i><br>No picture</span>'; }
  document.addEventListener('change', function (e) {
    if (!e.target.matches('[data-pic-file]')) return;
    var f = e.target.files[0]; if (f) prev(e.target.closest('.site-pic'), URL.createObjectURL(f));
  });
  document.addEventListener('click', function (e) {
    var art = e.target.closest('[data-art]'), clr = e.target.closest('[data-pic-clear]');
    var box = (art || clr) && (art || clr).closest('.site-pic');
    if (!box) return;
    box.querySelector('[data-pic-file]').value = '';
    box.querySelector('[data-pic-value]').value = art ? art.dataset.art : '';
    prev(box, art ? art.dataset.src : '');
  });
  // icon selects show the chosen icon
  document.addEventListener('change', function (e) {
    if (!e.target.closest('.site-icon')) return;
    e.target.closest('.site-icon').querySelector('.input-group-text i').className = 'bi ' + e.target.value;
  });

  // ---- theme tab: presets, hex boxes, live sample
  var cP = document.getElementById('cP'), cS = document.getElementById('cS'), demo = document.getElementById('themeDemo');
  function paint() {
    if (!demo) return;
    demo.style.background = 'linear-gradient(120deg,' + cP.value + ',' + cS.value + ')';
    demo.style.borderRadius = (document.getElementById('radius').value) + 'px';
    demo.style.fontFamily = "'" + document.getElementById('fontSel').value + "', sans-serif";
    document.querySelectorAll('[data-hex-for]').forEach(function (h) { h.value = document.getElementById(h.dataset.hexFor).value; });
    document.getElementById('radiusVal').textContent = document.getElementById('radius').value;
  }
  if (demo) {
    var fl = document.createElement('link'); fl.rel = 'stylesheet';
    fl.href = 'https://fonts.googleapis.com/css2?' + <?= json_encode(implode('&', array_map(fn($f) => 'family=' . str_replace(' ', '+', $f) . ':wght@600;700', SITE_FONTS))) ?> + '&display=swap';
    document.head.appendChild(fl);
    ['cP', 'cS', 'radius', 'fontSel'].forEach(function (id) { document.getElementById(id).addEventListener('input', paint); });
    document.querySelectorAll('[data-hex-for]').forEach(function (h) {
      h.addEventListener('input', function () { if (/^#[0-9a-f]{6}$/i.test(h.value)) { document.getElementById(h.dataset.hexFor).value = h.value; paint(); } });
    });
    document.querySelectorAll('[data-preset]').forEach(function (b) {
      b.addEventListener('click', function () { var c = b.dataset.preset.split(','); cP.value = c[0]; cS.value = c[1]; paint(); });
    });
    paint();
  }

  // ---- preview modal (loads the site when opened)
  var modal = document.getElementById('previewModal'), frame = modal.querySelector('iframe');
  modal.addEventListener('show.bs.modal', function () { frame.src = frame.dataset.src + '?t=' + Date.now(); });
  modal.querySelectorAll('[data-preview]').forEach(function (b) {
    b.addEventListener('click', function () {
      modal.querySelectorAll('[data-preview]').forEach(function (x) { x.classList.toggle('active', x === b); });
      modal.querySelector('.preview-wrap').classList.toggle('phone', b.dataset.preview === 'phone');
    });
  });
})();
</script>
<?php require_once APP_ROOT . '/includes/footer.php'; ?>
