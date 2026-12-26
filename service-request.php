<?php
/**
 * A customer asks for a phone service, or claims a warranty, on the shop's website: who, which phone or product, what is wrong, photos or a
 * short video. The request waits in Service / Warranty (website and app) until the shop accepts or declines it. What the shop's records say
 * about a serial number is never shown here. The same page is warranty-request.php.
 */
require_once __DIR__ . '/includes/service_page.php';
service_page_start();
header('Cache-Control: private, no-store');

$war = service_kind() === 'warranty';
$room = SERVICE_WEB_PHOTOS * 1048576;   // photos are made smaller in the browser before they are sent
$videoMb = service_video_max($room) >> 20;
$v = array_fill_keys(['cust_name', 'cust_email', 'cust_phone', 'brand', 'model', 'imei', 'service_need', 'comments', 'bill_no', 'sold_on'], '');
$err = ''; $capErr = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$_POST) $err = 'Your files are too big to send. Please choose smaller photos or a shorter video.';   // over the server's limit: nothing arrived
    else {
        foreach ($v as $k => $_) $v[$k] = is_string($_POST[$k] ?? '') ? trim(mb_substr((string) post($k), 0, 2100)) : '';
        try {
            $f = service_clean($v, true);
            if (post('website') !== '') throw new RuntimeException('Your request could not be sent. Please call us.');   // hidden box, only a robot fills it
            $uuid = (string) post('uuid');
            $again = preg_match('/^[a-f0-9]{32}$/', $uuid) ? one("SELECT track_code, kind FROM service_jobs WHERE client_uuid = ?", [$uuid]) : null;   // sent twice: the first one counts
            if ($again) redirect(service_track_path($again['track_code'], $again['kind']) . '&new=1');
            if ($no = service_web_limit()) throw new RuntimeException($no);
            if (!captcha_check((string) post('captcha_token'), (string) post('captcha'))) { $capErr = 'These letters are not right. Please type the new ones.'; throw new RuntimeException('Please type the letters in the picture again.'); }
            [$id, $new] = service_add($f, ['source' => 'web', 'status' => 'requested', 'client_uuid' => $uuid, 'ip_hash' => service_ip_hash()]);
            $photos = 0; $video = 0;
            [, $bad] = upload_each('files', function (string $tmp, string $name) use ($id, &$photos, &$video) {
                $isPic = str_starts_with((string) (new finfo(FILEINFO_MIME_TYPE))->file($tmp), 'image/');
                if ($isPic ? $photos >= SERVICE_WEB_PHOTOS : $video >= 1) throw new RuntimeException('too many files');
                service_file_add($id, $tmp, $name, null);
                $isPic ? $photos++ : $video++;
            });
            $j = one("SELECT * FROM service_jobs WHERE id = ?", [$id]);
            if ($new) service_tell_shop($j);
            redirect(service_track_path($j['track_code'], $j['kind']) . '&new=1' . ($bad ? '&w=1' : ''));
        } catch (PDOException $e) { error_log('service-request: ' . $e->getMessage()); $err = 'Your request could not be saved. Please try again or call us.'; }
        catch (RuntimeException $e) { $err = $e->getMessage(); }
        if ($err !== '' && !empty(array_filter((array) ($_FILES['files']['name'] ?? [])))) $err .= ' Please add your photos or video again.';
    }
}
$x = fn(string $k) => e($v[$k]);
service_page_top(service_w('request_h'), ($war ? 'Tell us about the product and what is wrong with it.' : 'Tell us about your phone and what it needs.') . ' We check your request and email you the next step.', 'request', true); ?>
<header class="svc-head">
  <h1><?= service_w('request_h') ?></h1>
  <p class="svc-lead">Tell us about your <?= service_w('your') ?> and what is wrong. You get a tracking code at once, and an email when the shop accepts your request.</p>
</header>
<?php if ($err !== ''): ?><div class="svc-err box" role="alert" id="svcErr" tabindex="-1"><i class="bi bi-exclamation-circle"></i><span><?= e($err) ?></span></div><?php endif; ?>
<div class="svc-cols">
  <form class="form-card svc-form" method="post" enctype="multipart/form-data" action="<?= url(service_request_page()) ?>" id="svcForm">
    <input type="hidden" name="uuid" value="<?= bin2hex(random_bytes(16)) ?>">
    <div class="svc-hp" aria-hidden="true"><label>Website <input name="website" tabindex="-1" autocomplete="off"></label></div>
    <fieldset><legend>Your details</legend>
      <div class="field"><label for="n">Name</label><input id="n" name="cust_name" maxlength="150" required autocomplete="name" value="<?= $x('cust_name') ?>"></div>
      <div class="field-row">
        <div class="field"><label for="p">Mobile number</label><input id="p" name="cust_phone" type="tel" inputmode="tel" maxlength="16" required autocomplete="tel" value="<?= $x('cust_phone') ?>"></div>
        <div class="field"><label for="m">Email</label><input id="m" name="cust_email" type="email" maxlength="150" required autocomplete="email" value="<?= $x('cust_email') ?>"></div>
      </div>
    </fieldset>
    <?php if ($war): ?><fieldset><legend>Your product</legend>
      <div class="field-row">
        <div class="field"><label for="mo">Product</label><input id="mo" name="model" maxlength="180" required placeholder="Battery 35 Ah" value="<?= $x('model') ?>"></div>
        <div class="field"><label for="b">Brand <span>(optional)</span></label><input id="b" name="brand" maxlength="60" value="<?= $x('brand') ?>"></div>
      </div>
      <div class="field"><label for="im">Serial number <span>(on the product or on your bill)</span></label><input id="im" name="imei" maxlength="80" autocapitalize="characters" autocomplete="off" value="<?= $x('imei') ?>"></div>
      <div class="field-row">
        <div class="field"><label for="bn">Bill number <span>(optional)</span></label><input id="bn" name="bill_no" maxlength="40" autocomplete="off" value="<?= $x('bill_no') ?>"></div>
        <div class="field"><label for="so">Date of purchase <span>(optional)</span></label><input id="so" name="sold_on" type="date" max="<?= today() ?>" value="<?= $x('sold_on') ?>"></div>
      </div>
    </fieldset><?php else: ?>
    <fieldset><legend>Your phone</legend>
      <div class="field-row">
        <div class="field"><label for="b">Brand</label><input id="b" name="brand" maxlength="60" required list="brands" value="<?= $x('brand') ?>"></div>
        <div class="field"><label for="mo">Model</label><input id="mo" name="model" maxlength="100" required placeholder="Galaxy A54" value="<?= $x('model') ?>"></div>
      </div>
      <div class="field"><label for="im">IMEI number <span>(optional, dial *#06# to see it)</span></label><input id="im" name="imei" maxlength="40" inputmode="numeric" value="<?= $x('imei') ?>"></div>
    </fieldset><?php endif; ?>
    <fieldset><legend><?= $war ? 'What is wrong?' : 'What does it need?' ?></legend>
      <div class="svc-needs" role="radiogroup" aria-label="<?= e(service_w('need')) ?>">
        <?php foreach (service_needs(service_kind()) as $i => $n): ?><label><input type="radio" name="service_need" value="<?= e($n) ?>" required <?= $v['service_need'] === $n ? 'checked' : '' ?>><span><?= e($n) ?></span></label><?php endforeach; ?>
      </div>
      <div class="field"><label for="c">Comments <span>(optional)</span></label><textarea id="c" name="comments" rows="4" maxlength="2000" placeholder="<?= $war ? 'When did it start? What happens when you use it?' : 'When did it start? Did the phone fall or get wet?' ?>"><?= $x('comments') ?></textarea></div>
      <div class="field"><label for="f">Photos or a video <span>(optional)</span></label>
        <label class="svc-drop" id="drop"><i class="bi bi-camera"></i><span><b>Choose photos or a video</b><small>Up to <?= SERVICE_WEB_PHOTOS ?> photos and 1 video of at most <?= $videoMb ?> MB</small></span>
          <input id="f" type="file" name="files[]" multiple accept="image/jpeg,image/png,image/webp,video/mp4,video/quicktime,video/3gpp,video/webm"></label>
        <ul class="svc-files" id="list"></ul><p class="svc-err" id="fileErr" role="alert" hidden></p></div>
    </fieldset>
    <?= captcha_html($capErr, 'field') ?>
    <button class="btn btn-p" type="submit" id="send"><i class="bi bi-send"></i><span>Send the request</span></button>
    <p class="svc-small">We use your details only for this <?= $war ? 'claim' : 'service' ?>.</p>
  </form>
  <div class="svc-side">
    <aside class="info-card svc-how"><h2>What happens next</h2><ol>
      <li><b>You get a tracking code</b><span>Save it to follow your <?= $war ? 'claim' : 'phone' ?> on this website.</span></li>
      <li><b>The shop checks your request</b><span>We email you when it is accepted, or the reason if we cannot take it.</span></li>
      <li><b>Bring your <?= service_w('your') ?> to the shop</b><span><?= $war ? 'Bring the bill or warranty card too. We check it, send it to the company when needed, and email you when it is ready.' : 'We repair it and email you when it is ready.' ?></span></li></ol></aside>
    <?= service_shop_card() ?>
  </div>
</div>
<datalist id="brands"><?php foreach (SERVICE_BRANDS as $b): ?><option value="<?= e($b) ?>"><?php endforeach; ?></datalist>
<script>
(function () {
  var PHOTOS = <?= SERVICE_WEB_PHOTOS ?>, MB = <?= $videoMb ?>, inp = document.getElementById('f'), list = document.getElementById('list'), bad = document.getElementById('fileErr'), form = document.getElementById('svcForm'), files = [], work = 0;
  var e0 = document.getElementById('svcErr'); if (e0) e0.focus();
  function say(t) { bad.textContent = t || ''; bad.hidden = !t; }
  function size(n) { return n > 1048576 ? (n / 1048576).toFixed(1) + ' MB' : Math.max(1, Math.round(n / 1024)) + ' KB'; }
  function keep() { var d = new DataTransfer(); files.forEach(function (f) { d.items.add(f); }); inp.files = d.files; }
  function draw() {
    list.textContent = '';
    files.forEach(function (f, i) {
      var li = document.createElement('li'), t = document.createElement('span'), b = document.createElement('button'), pic;
      if (f.type.indexOf('image/') === 0) { pic = document.createElement('img'); pic.alt = ''; pic.src = URL.createObjectURL(f); pic.onload = function () { URL.revokeObjectURL(pic.src); }; } else { pic = document.createElement('i'); pic.className = 'bi bi-film'; }
      t.textContent = f.name + ' · ' + size(f.size); b.type = 'button'; b.setAttribute('aria-label', 'Remove ' + f.name); b.innerHTML = '<i class="bi bi-x-lg"></i>';
      b.onclick = function () { files.splice(i, 1); keep(); draw(); say(''); };
      li.append(pic, t, b); list.append(li);
    });
  }
  function small(f) {   // a photo of 1600 px is enough to see the fault, and arrives on a slow line too
    return new Promise(function (ok) {
      var im = new Image(), u = URL.createObjectURL(f);
      im.onerror = function () { URL.revokeObjectURL(u); ok(f); };
      im.onload = function () {
        URL.revokeObjectURL(u); var k = Math.min(1, 1600 / Math.max(im.width, im.height)), c = document.createElement('canvas');
        c.width = Math.round(im.width * k); c.height = Math.round(im.height * k); c.getContext('2d').drawImage(im, 0, 0, c.width, c.height);
        c.toBlob(function (b) { ok(b && b.size < f.size ? new File([b], f.name.replace(/\.\w+$/, '') + '.jpg', { type: 'image/jpeg' }) : f); }, 'image/jpeg', .82);
      };
      im.src = u;
    });
  }
  function add(fs) {
    say('');
    [].forEach.call(fs, function (f) {
      var pic = f.type.indexOf('image/') === 0, vid = f.type.indexOf('video/') === 0;
      if (!pic && !vid) return say('Only photos and videos can be added.');
      if (vid && f.size > MB * 1048576) return say('The video is ' + size(f.size) + '. Please choose one of at most ' + MB + ' MB.');
      work++;
      (pic ? small(f) : Promise.resolve(f)).then(function (x) {
        work--;
        var same = files.filter(function (y) { return (y.type.indexOf('image/') === 0) === pic; }).length;
        if (same >= (pic ? PHOTOS : 1)) say(pic ? 'You can add up to ' + PHOTOS + ' photos.' : 'You can add one video.'); else files.push(x);
        keep(); draw();
      });
    });
    keep();
  }
  if (window.DataTransfer) inp.addEventListener('change', function () { add([].slice.call(inp.files)); });
  form.addEventListener('submit', function (e) {
    if (work) { e.preventDefault(); say('Your photos are being prepared. Please press Send again in a moment.'); return; }
    var b = document.getElementById('send'); b.classList.add('busy'); b.querySelector('span').textContent = files.length ? 'Sending your files…' : 'Sending…'; setTimeout(function () { b.disabled = true; });
  });
  addEventListener('pageshow', function (e) { if (e.persisted) location.reload(); });
})();
</script>
<?php service_page_end();
