/*
 * How to use videos, step 1 of 3: plays each website lesson (assets/js/learn.js) on a test copy and saves one picture per step,
 * with the Tamil words (narration_ta.json) as a subtitle strip under the page. See tools/videos/README.md.
 *   node tools/videos/record.js <base url of the test copy> <work dir> [lesson …]
 * The test copy must have testlogin.php (signs in the first admin) — never run this on a shop's site.
 */
const fs = require('fs'), path = require('path'), os = require('os');
const puppeteer = require(process.env.PUPPETEER_CORE || path.join(os.homedir(), 'billora-video-tools/node_modules/puppeteer-core'));
const [BASE, WORK, ...ONLY] = process.argv.slice(2);
if (!BASE || !WORK || !/^http:\/\/(127\.0\.0\.1|localhost)[:/]/.test(BASE)) { console.error('usage: record.js http://127.0.0.1:PORT/ <work dir> [lesson …]  (a local test copy only)'); process.exit(1); }
const N = require('./narration_ta.json');
const W = 1280, PAGE_H = 600, CAP_H = 120;   // 1280 × 720 frames: the page on top, the Tamil words below
const sleep = ms => new Promise(ok => setTimeout(ok, ms));
const esc = s => String(s).replace(/[&<>"]/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]));
const FONT = `'Noto Sans Tamil', 'Lohit Tamil', 'Inter', sans-serif`;

(async () => {
  const browser = await puppeteer.launch({ executablePath: process.env.CHROME || '/usr/bin/google-chrome', headless: true, args: ['--no-first-run', '--hide-scrollbars', '--lang=en-IN'] });
  const page = await browser.newPage(), comp = await browser.newPage();
  await page.setViewport({ width: W, height: PAGE_H });
  await comp.setViewport({ width: W, height: PAGE_H + CAP_H });
  const log = m => process.env.DEBUG && console.log('·', m);
  await page.goto(BASE + 'testlogin3.php', { waitUntil: 'load' }); log('signed in ' + page.url());
  await page.evaluate(uid => localStorage.setItem('learn.' + uid + '.hide', '1'), 1);   // no "New here?" card in the pictures
  const lessons = (await page.evaluate(() => Learn.lessons().map(l => ({ k: l.k, t: l.t, first: l.steps[0].at || 'admin/index.php' }))))
    .filter(l => !ONLY.length || ONLY.includes(l.k));

  // one frame: a picture of the page (or a title card) with the Tamil words under it
  const frame = async (file, shot, words, title) => {
    await comp.bringToFront();   // Chrome pauses a tab that is not in front
    const img = shot ? 'data:image/png;base64,' + shot.toString('base64') : '';
    await comp.setContent(`<!DOCTYPE html><html><head><meta charset="utf-8"><style>
      html,body{margin:0;width:${W}px;height:${PAGE_H + CAP_H}px;overflow:hidden;font-family:${FONT};background:#0f172a}
      .pg{height:${PAGE_H}px;display:block}.t{height:${PAGE_H}px;display:flex;flex-direction:column;align-items:center;justify-content:center;color:#fff;text-align:center;
      background:linear-gradient(135deg,#1e3a8a,#0f172a)}.t b{font-size:54px;line-height:1.3}.t small{font-size:26px;opacity:.75;margin-top:12px;font-family:Inter,sans-serif}
      .cap{height:${CAP_H}px;box-sizing:border-box;padding:0 48px;display:flex;align-items:center;justify-content:center;text-align:center;color:#fff;font-size:${words.length > 150 ? 22 : 26}px;line-height:1.45;background:#0f172a}
    </style></head><body>${shot ? `<img class="pg" src="${img}">` : `<div class="t"><b>${esc(title[0])}</b><small>${esc(title[1])}</small></div>`}<div class="cap">${esc(words)}</div></body></html>`, { waitUntil: 'load' });
    await comp.evaluate(() => Promise.race([document.fonts.ready, new Promise(ok => setTimeout(ok, 3000))]));
    await comp.screenshot({ path: file, type: 'png' });
    await page.bringToFront();
  };

  for (const l of lessons) {
    const T = N[l.k]; if (!T) { console.error('no narration for', l.k); continue; }
    const dir = path.join(WORK, 'frames', l.k); fs.rmSync(dir, { recursive: true, force: true }); fs.mkdirSync(dir, { recursive: true });
    const list = [];
    const add = async (key, shot, title) => { const f = path.join(dir, String(list.length).padStart(2, '0') + '.png'); await frame(f, shot, T[key], title); list.push({ key, png: f, words: T[key] }); };
    log(l.k + ' intro'); await add('intro', null, [T.title, l.t]); log(l.k + ' intro done');

    await page.goto(BASE + l.first.split('#')[0], { waitUntil: 'load' });
    await page.evaluate(k => Learn.open(k, 0), l.k);
    // the lesson box is ready (on this page, or on the next one it moved to) and shows another step than `prev`
    const ready = async prev => {
      for (let n = 0; n < 40; n++) {
        try {
          await page.waitForFunction(p => { const b = document.getElementById('learnTour'); return b && !b.classList.contains('wait') && b.querySelector('.lt-t').textContent && b.querySelector('.lt-n').textContent !== p; }, { timeout: 15000, polling: 100 }, prev);
          return;
        } catch (e) { if (!/context|detached|navigat|Target closed/i.test(e.message)) throw e; await sleep(300); }   // the page is changing
      }
      throw new Error(l.k + ': the lesson did not go on');
    };
    await ready('');
    for (let guard = 0; guard < 30; guard++) {
      await sleep(450);   // the light has moved into place
      const st = await page.evaluate(() => ({ t: document.querySelector('#learnTour .lt-t').textContent, n: document.querySelector('#learnTour .lt-n').textContent, last: document.querySelector('#learnTour [data-ln]').textContent === 'Finish' }));
      if (!T[st.t]) throw new Error(`${l.k}: no Tamil words for step "${st.t}"`);
      await add(st.t, await page.screenshot({ type: 'png' }));
      if (st.last) break;
      await page.evaluate(() => document.querySelector('#learnTour [data-ln]').click());
      await ready(st.n);
      await sleep(300);
    }
    await page.evaluate(() => { const b = document.getElementById('learnTour'); if (b) b.remove(); sessionStorage.clear(); });
    await add('outro', null, [T.title, l.t]);
    fs.writeFileSync(path.join(dir, 'frames.json'), JSON.stringify(list, null, 1));
    console.log(l.k, list.length, 'frames');
  }
  await browser.close();
})().catch(e => { console.error('ERR', e.message); process.exit(1); });
