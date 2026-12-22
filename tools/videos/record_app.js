/*
 * How to use videos for the APP: plays each app lesson (mobile/www/learn.js) in a phone-sized Chrome on a test copy that
 * also serves the app's files at <base>/appwww/, and saves one upright 720 × 1280 picture per step with the Tamil words
 * (narration_app_ta.json) under the phone screen. Then: node tools/videos/make.js <work dir>/app. See tools/videos/README.md.
 *   node tools/videos/record_app.js <base url of the test copy> <work dir> [lesson …]
 * Signs in like the app (owner + <work dir>/owner.pw, picture code from <work dir>/cap.php) — a local test copy only.
 */
const fs = require('fs'), path = require('path'), os = require('os'), { execFileSync } = require('child_process');
const puppeteer = require(process.env.PUPPETEER_CORE || path.join(os.homedir(), 'billora-video-tools/node_modules/puppeteer-core'));
const [BASE, WORK, ...ONLY] = process.argv.slice(2);
if (!BASE || !WORK || !/^http:\/\/(127\.0\.0\.1|localhost)[:/]/.test(BASE)) { console.error('usage: record_app.js http://127.0.0.1:PORT/ <work dir> [lesson …]  (a local test copy only)'); process.exit(1); }
const N = require('./narration_app_ta.json');
const VW = 360, VH = 540, DPR = 2, W = VW * DPR, PAGE_H = VH * DPR, CAP_H = 200;   // 720 × 1280: the phone screen, the Tamil words below
const OUT = path.join(WORK, 'app');
const sleep = ms => new Promise(ok => setTimeout(ok, ms));
const esc = s => String(s).replace(/[&<>"]/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]));
const FONT = `'Noto Sans Tamil', 'Lohit Tamil', 'Inter', sans-serif`;
const log = m => process.env.DEBUG && console.log('·', m);

(async () => {
  const browser = await puppeteer.launch({ executablePath: process.env.CHROME || '/usr/bin/google-chrome', headless: true, args: ['--no-first-run', '--hide-scrollbars', '--lang=en-IN'] });
  const page = await browser.newPage(), comp = await browser.newPage();
  await page.setViewport({ width: VW, height: VH, deviceScaleFactor: DPR, isMobile: true, hasTouch: true });
  await page.setUserAgent('Mozilla/5.0 (Linux; Android 14; Billora video) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Mobile Safari/537.36');
  await comp.setViewport({ width: W, height: PAGE_H + CAP_H });
  await page.bringToFront();
  await page.goto(BASE + 'appwww/index.html', { waitUntil: 'load' }); await sleep(1200);
  // sign in as the app does, then set an app PIN (1234) on the PIN screen
  const pw = fs.readFileSync(path.join(WORK, 'owner.pw'), 'utf8').trim();
  const cap = JSON.parse(execFileSync('php', [path.join(WORK, 'cap.php')], { encoding: 'utf8' }));
  await page.evaluate(async (base, pw, cap) => { localStorage.setItem('bm.learnHide', '1'); const r = await call(base, 'login', { username: 'owner', password: pw, device: 'video recorder', ...cap }); loginDone(base, r); }, BASE, pw, cap);
  await sleep(1500);
  for (let round = 0; round < 2; round++) {   // "Set your app PIN", then "Type it again"
    const onPin = await page.evaluate(() => /PIN/i.test(document.body.innerText) && [...document.querySelectorAll('button')].some(b => b.textContent.trim() === '1'));
    if (!onPin) break;
    for (const d of '1234') { await page.evaluate(d => [...document.querySelectorAll('button')].find(b => b.textContent.trim() === d).click(), d); await sleep(150); }
    await sleep(1200);
  }
  log('signed in: ' + await page.evaluate(() => location.hash));
  const lessons = (await page.evaluate(() => lessons().map(l => ({ k: l.k, t: l.t }))) ).filter(l => !ONLY.length || ONLY.includes(l.k));

  const frame = async (file, shot, words, title) => {
    await comp.bringToFront();   // Chrome pauses a tab that is not in front
    const img = shot ? 'data:image/png;base64,' + shot.toString('base64') : '';
    await comp.setContent(`<!DOCTYPE html><html><head><meta charset="utf-8"><style>
      html,body{margin:0;width:${W}px;height:${PAGE_H + CAP_H}px;overflow:hidden;font-family:${FONT};background:#0f172a}
      .pg{width:${W}px;height:${PAGE_H}px;display:block}.t{height:${PAGE_H}px;display:flex;flex-direction:column;align-items:center;justify-content:center;color:#fff;text-align:center;padding:0 40px;box-sizing:border-box;
      background:linear-gradient(160deg,#1e3a8a,#0f172a)}.t b{font-size:58px;line-height:1.35}.t small{font-size:30px;opacity:.75;margin-top:18px;font-family:Inter,sans-serif}.t i{font-style:normal;font-size:24px;opacity:.6;margin-top:30px;font-family:Inter,sans-serif}
      .cap{height:${CAP_H}px;box-sizing:border-box;padding:0 36px;display:flex;align-items:center;justify-content:center;text-align:center;color:#fff;font-size:${words.length > 140 ? 26 : 30}px;line-height:1.45;background:#0f172a}
    </style></head><body>${shot ? `<img class="pg" src="${img}">` : `<div class="t"><b>${esc(title[0])}</b><small>${esc(title[1])}</small><i>Billora app</i></div>`}<div class="cap">${esc(words)}</div></body></html>`, { waitUntil: 'load' });
    await comp.evaluate(() => Promise.race([document.fonts.ready, new Promise(ok => setTimeout(ok, 3000))]));
    await comp.screenshot({ path: file, type: 'png' });
    await page.bringToFront();
  };
  const ready = async (k, prev) => {
    for (let n = 0; n < 40; n++) {
      try {
        await page.waitForFunction(p => { const b = document.getElementById('tour'); return b && !b.classList.contains('wait') && b.querySelector('.tr-t').textContent && b.querySelector('.num').textContent !== p; }, { timeout: 15000, polling: 100 }, prev);
        return;
      } catch (e) { if (!/context|detached|navigat|Target closed/i.test(e.message)) throw new Error(k + ': ' + e.message); await sleep(300); }
    }
    throw new Error(k + ': the lesson did not go on');
  };

  for (const l of lessons) {
    const T = N[l.k]; if (!T) { console.error('no narration for', l.k); continue; }
    const dir = path.join(OUT, 'frames', l.k); fs.rmSync(dir, { recursive: true, force: true }); fs.mkdirSync(dir, { recursive: true });
    const list = [];
    const add = async (key, shot, title) => { const f = path.join(dir, String(list.length).padStart(2, '0') + '.png'); await frame(f, shot, T[key], title); list.push({ key, png: f, words: T[key] }); };
    await add('intro', null, [T.title, l.t]);
    await page.evaluate(() => { location.hash = '#/home'; }); await sleep(1500);
    await page.evaluate(k => tourStart(k), l.k);
    await ready(l.k, '');
    for (let guard = 0; guard < 30; guard++) {
      await sleep(600);   // the light has moved into place, sheets have opened
      const st = await page.evaluate(() => ({ t: document.querySelector('#tour .tr-t').textContent, n: document.querySelector('#tour .num').textContent, last: document.querySelector('#tour [data-tn]').textContent === 'Finish' }));
      if (!T[st.t]) throw new Error(`${l.k}: no Tamil words for step "${st.t}"`);
      await add(st.t, await page.screenshot({ type: 'png' }));
      if (st.last) break;
      await page.evaluate(() => document.querySelector('#tour [data-tn]').click());
      await ready(l.k, st.n);
    }
    await page.evaluate(() => { if (typeof tourStop === 'function') tourStop(true); });
    await add('outro', null, [T.title, l.t]);
    fs.writeFileSync(path.join(dir, 'frames.json'), JSON.stringify(list, null, 1));
    console.log('app', l.k, list.length, 'frames');
  }
  await browser.close();
})().catch(e => { console.error('ERR', e.message); process.exit(1); });
