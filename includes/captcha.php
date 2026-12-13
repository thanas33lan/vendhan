<?php
/**
 * Picture captcha made on this server (no Google / outside service) for sign-up and sign-in — website and app.
 *
 * captcha_new() draws 5 letters into a PNG and returns it as a data URI with a signed token. The token holds no
 * readable answer: it is nonce.expiry.HMAC(nonce.expiry|ANSWER), so the server keeps nothing until the answer comes.
 * captcha_check() accepts each token once (used nonces are files in the temp folder) and only for CAPTCHA_TTL seconds;
 * a wrong answer also uses the token up, so every try needs a new picture.
 * JSON for pages and the app: captcha.php (root of the copy, also /<company>/captcha.php).
 */
const CAPTCHA_CHARS = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';   // no 0/O, 1/I/L
const CAPTCHA_LEN = 5;
const CAPTCHA_TTL = 300;

function captcha_secret(): string
{
    $k = (defined('DB_PASS') ? DB_PASS : '') . '|' . (defined('DB_NAME') ? DB_NAME : '') . '|' . (defined('DB_USER') ? DB_USER : '') . '|' . APP_ROOT;
    return hash('sha256', 'billora-captcha|' . $k, true);
}

function captcha_norm(string $answer): string
{
    return strtoupper(preg_replace('/\s+/', '', $answer));
}

/** New captcha: ['token' => …, 'image' => 'data:image/png;base64,…']. $code receives the answer (for tests only). */
function captcha_new(?string &$code = null): array
{
    $code = '';
    for ($i = 0; $i < CAPTCHA_LEN; $i++) $code .= CAPTCHA_CHARS[random_int(0, strlen(CAPTCHA_CHARS) - 1)];
    $payload = bin2hex(random_bytes(12)) . '.' . (time() + CAPTCHA_TTL);
    $sig = rtrim(strtr(base64_encode(hash_hmac('sha256', $payload . '|' . $code, captcha_secret(), true)), '+/', '-_'), '=');
    return ['token' => $payload . '.' . $sig, 'image' => 'data:image/png;base64,' . base64_encode(captcha_png($code)), 'ttl' => CAPTCHA_TTL];
}

/** True when $answer fits $token. Uses the token up either way. */
function captcha_check(string $token, string $answer): bool
{
    $p = explode('.', $token);
    if (count($p) !== 3 || !preg_match('/^[0-9a-f]{24}$/', $p[0]) || !ctype_digit($p[1]) || (int) $p[1] < time()) return false;
    if (!captcha_use_once($p[0])) return false;
    $want = rtrim(strtr(base64_encode(hash_hmac('sha256', $p[0] . '.' . $p[1] . '|' . captcha_norm($answer), captcha_secret(), true)), '+/', '-_'), '=');
    return hash_equals($want, $p[2]);
}

/** Marks a nonce used; false when it was used before. */
function captcha_use_once(string $nonce): bool
{
    $dir = sys_get_temp_dir() . '/bcap_' . substr(md5(APP_ROOT), 0, 12);
    if (!is_dir($dir)) @mkdir($dir, 0700, true);
    if (random_int(1, 50) === 1) {   // tidy up now and then
        foreach ((array) glob($dir . '/*') as $f) if (@filemtime($f) < time() - CAPTCHA_TTL - 60) @unlink($f);
    }
    $h = @fopen($dir . '/' . $nonce, 'x');   // 'x' fails if the file exists: atomic "first use"
    if ($h === false) return !is_dir($dir);   // file there = used before; no folder at all = cannot keep track, let it pass
    fclose($h);
    return true;
}

/** The picture: wavy background lines, dots, each letter its own size, angle and colour. */
function captcha_png(string $code): string
{
    $w = 190; $h = 64;
    $im = imagecreatetruecolor($w, $h);
    imagefill($im, 0, 0, imagecolorallocate($im, 244, 247, 254));
    for ($i = 0; $i < 6; $i++) {   // lines
        $c = imagecolorallocate($im, random_int(150, 210), random_int(160, 215), random_int(190, 235));
        imagesetthickness($im, random_int(1, 2));
        imageline($im, random_int(0, 40), random_int(0, $h), random_int($w - 40, $w), random_int(0, $h), $c);
    }
    for ($i = 0; $i < 260; $i++) {   // dots
        imagesetpixel($im, random_int(0, $w - 1), random_int(0, $h - 1), imagecolorallocate($im, random_int(120, 200), random_int(120, 200), random_int(150, 220)));
    }
    $font = APP_ROOT . '/vendor/dompdf/dompdf/lib/fonts/DejaVuSans-Bold.ttf';
    $x = 14;
    foreach (str_split($code) as $ch) {
        $col = imagecolorallocate($im, random_int(10, 60), random_int(30, 80), random_int(110, 190));
        $size = random_int(23, 28);
        if (is_file($font) && function_exists('imagettftext')) {
            imagettftext($im, $size, random_int(-25, 25), $x, random_int(40, 52), $col, $font, $ch);
        } else {
            imagestring($im, 5, $x + 6, random_int(18, 30), $ch, $col);
        }
        $x += random_int(31, 35);
    }
    imagesetthickness($im, 2);   // one line across the letters
    $c = imagecolorallocate($im, 40, 70, 160);
    $y = random_int(25, 40);
    imageline($im, 6, $y, $w - 6, $y + random_int(-14, 14), $c);
    ob_start();
    imagepng($im);
    imagedestroy($im);
    return (string) ob_get_clean();
}

/** HTML block for a website form: picture, new-picture button, answer box, hidden token.
 *  $from: captcha.php of another copy that will check the answer; its picture is fetched when the page opens. */
function captcha_html(string $error = '', string $class = 'f', string $from = ''): string
{
    $c = $from === '' ? captcha_new() : ['token' => '', 'image' => 'data:image/gif;base64,R0lGODlhAQABAAAAACwAAAAAAQABAAA='];
    $u = $from !== '' ? $from : (function_exists('url') ? url('captcha.php') : 'captcha.php');
    return '<div class="' . $class . ' capt"><span>Type the letters in the picture</span>'
        . '<div class="captrow"><img class="captimg" src="' . $c['image'] . '" alt="Captcha picture" width="190" height="64">'
        . '<button type="button" class="captnew" title="New picture" aria-label="New picture" data-u="' . htmlspecialchars($u) . '"'
        . ' onclick="var b=this,f=b.closest(\'.capt\');fetch(b.dataset.u,{cache:\'no-store\'}).then(r=>r.json()).then(d=>{f.querySelector(\'img\').src=d.image;f.querySelector(\'[name=captcha_token]\').value=d.token;var i=f.querySelector(\'[name=captcha]\');i.value=\'\';i.focus();})">'
        . '<i class="bi bi-arrow-clockwise"></i></button></div>'
        . '<input type="hidden" name="captcha_token" value="' . htmlspecialchars($c['token']) . '">'
        . '<input class="captin' . ($error !== '' ? ' bad' : '') . '" name="captcha" maxlength="8" autocomplete="off" autocapitalize="characters" spellcheck="false" required placeholder="5 letters">'
        . ($error !== '' ? '<small class="er">' . htmlspecialchars($error) . '</small>' : '')
        . '</div>';
}
