/* Voice control (Premium) — includes/header.php sets window.VOICE_CFG and shows the mic button (#voiceBtn).
 *   Click the mic (or Alt+V) and speak, in English or Tamil (switch in the panel). Speech → text is the browser's
 *   own recogniser (Chrome / Edge). Short page commands ("open stock", "back") are done here; everything else goes
 *   to admin/api/voice.php (AI → this shop's products, customers, figures) and comes back as one of:
 *     bill   → filled into Quick Bill (window.QB_voice; from another page the bill opens Quick Bill first)
 *     go     → opens the page        answer → shown and spoken        search → the page finder (Ctrl+K)
 *   No mic / other browser: type the command in the panel instead. Nothing is ever saved without "save". */
(function () {
  const cfg = window.VOICE_CFG;
  if (!cfg) return;
  const SR = window.SpeechRecognition || window.webkitSpeechRecognition;
  const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const store = { get(k, d) { try { return localStorage.getItem(k) || d; } catch (e) { return d; } }, set(k, v) { try { localStorage.setItem(k, v); } catch (e) {} } };
  let lang = store.get('vendhan.voiceLang', cfg.lang || 'en-IN');
  let rec = null, listening = false, busy = false, finalText = '';

  // ---------------------------------------------------------------- panel
  const panel = document.createElement('div');
  panel.className = 'vc-panel'; panel.hidden = true;
  panel.setAttribute('role', 'dialog'); panel.setAttribute('aria-label', 'Voice control');
  panel.innerHTML =
    '<div class="vc-head"><button type="button" class="vc-mic" aria-label="Start / stop listening"><i class="bi bi-mic-fill"></i></button>' +
      '<div class="vc-state"><strong>Voice</strong><span>Tap the mic and speak</span></div>' +
      '<div class="vc-lang" role="group" aria-label="Language"><button type="button" data-l="en-IN">EN</button><button type="button" data-l="ta-IN" translate="no">தமிழ்</button></div>' +
      '<button type="button" class="vc-x" aria-label="Close"><i class="bi bi-x-lg"></i></button></div>' +
    '<div class="vc-heard" aria-live="polite"></div>' +
    '<div class="vc-result" aria-live="polite"></div>' +
    '<form class="vc-type"><input type="text" placeholder="…or type: 2 Amaron 35Ah for Ravi, UPI" autocomplete="off" aria-label="Type a voice command">' +
      '<button class="btn btn-sm btn-primary" title="Send"><i class="bi bi-send-fill"></i></button></form>' +
    '<div class="vc-tips">Try: <em>“2 Amaron 35Ah for Ravi Motors, UPI”</em> · <em>“stock of engine oil”</em> · <em>“Ravi’s balance”</em> · <em>“today’s sales”</em> · <em>“open purchases”</em> · <em>“save bill”</em></div>';
  document.body.appendChild(panel);
  const $p = s => panel.querySelector(s);
  const micBtn = $p('.vc-mic'), stateEl = $p('.vc-state span'), heardEl = $p('.vc-heard'), resultEl = $p('.vc-result');
  const setState = (t, cls) => { stateEl.textContent = t; panel.dataset.state = cls || ''; };
  const showLang = () => panel.querySelectorAll('.vc-lang button').forEach(b => b.classList.toggle('on', b.dataset.l === lang));
  showLang();

  function open() { panel.hidden = false; document.getElementById('voiceBtn')?.classList.add('on'); }
  function close() { stop(); panel.hidden = true; document.getElementById('voiceBtn')?.classList.remove('on'); if (window.speechSynthesis) speechSynthesis.cancel(); }
  function result(html, kind) { resultEl.innerHTML = html; resultEl.className = 'vc-result ' + (kind || ''); }

  // ---------------------------------------------------------------- speaking answers
  function speak(text) {
    if (!window.speechSynthesis || !text) return;
    speechSynthesis.cancel();
    const u = new SpeechSynthesisUtterance(String(text).replace(/₹/g, lang === 'ta-IN' ? 'ரூபாய் ' : 'rupees '));
    u.lang = lang;
    const v = speechSynthesis.getVoices().find(x => x.lang === lang) || speechSynthesis.getVoices().find(x => x.lang.startsWith(lang.slice(0, 2)));
    if (v) u.voice = v;
    speechSynthesis.speak(u);
  }

  // ---------------------------------------------------------------- listening
  function start() {
    open();
    if (!SR) { setState('Voice needs Chrome or Edge — type the command below', 'warn'); $p('.vc-type input').focus(); return; }
    if (listening) return;
    rec = new SR(); rec.lang = lang; rec.interimResults = true; rec.continuous = false; rec.maxAlternatives = 1;
    finalText = '';
    rec.onstart = () => { listening = true; setState(lang === 'ta-IN' ? 'கேட்கிறேன்… பேசுங்கள்' : 'Listening… speak now', 'listen'); heardEl.textContent = ''; result(''); };
    rec.onresult = ev => {
      let interim = '';
      for (let i = ev.resultIndex; i < ev.results.length; i++) {
        if (ev.results[i].isFinal) finalText += ev.results[i][0].transcript; else interim += ev.results[i][0].transcript;
      }
      heardEl.innerHTML = esc(finalText) + '<span class="vc-interim">' + esc(interim) + '</span>';
    };
    rec.onerror = ev => {
      listening = false;
      const m = { 'not-allowed': 'Microphone blocked — allow it in the browser (lock icon in the address bar)', 'no-speech': 'Nothing heard — tap the mic and speak', 'network': 'Speech recognition needs the internet', 'audio-capture': 'No microphone found' }[ev.error];
      setState(m || 'Voice error: ' + ev.error, 'warn');
    };
    rec.onend = () => { listening = false; if (panel.dataset.state === 'listen') setState('Tap the mic and speak'); if (finalText.trim()) handle(finalText.trim()); };
    try { rec.start(); } catch (e) {}
  }
  function stop() { if (rec && listening) { try { rec.stop(); } catch (e) {} } }

  // ---------------------------------------------------------------- simple commands, no AI
  const norm = t => t.toLowerCase().replace(/[.,!?]/g, ' ').replace(/\s+/g, ' ').trim();
  function local(t) {
    const s = norm(t);
    if (/^(go )?back$|^பின்(னால்|பு)?$/.test(s)) { history.back(); return true; }
    if (/^(stop|cancel|close|exit|நிறுத்து|மூடு)$/.test(s)) { close(); return true; }
    if (/^(save|save (the )?bill|finish|bill pannu|சேமி|பில் போடு)$/.test(s) && window.QB_voice) { window.QB_voice({ do: 'bill', lines: [], save: true }); result('Saving the bill…', 'ok'); return true; }
    const page = s.replace(/^(open|go to|goto|show|show me|take me to)\s+/, '').replace(/\s+(page|திற|காட்டு|போ)$/, '').trim();
    if (page.split(' ').length > 4) return false;   // a sentence: let the AI read it
    for (const [, [href, words]] of Object.entries(cfg.pages)) {
      if (words.split(',').map(w => w.trim().toLowerCase()).includes(page)) { result('Opening…', 'ok'); location.href = href; return true; }
    }
    return false;
  }

  // ---------------------------------------------------------------- AI commands
  async function handle(text) {
    heardEl.textContent = text;
    if (local(text)) return;
    if (busy) return;
    busy = true; setState(lang === 'ta-IN' ? 'புரிந்துகொள்கிறேன்…' : 'Understanding…', 'think'); result('');
    const fd = new FormData();
    fd.append('_csrf', cfg.csrf); fd.append('text', text); fd.append('lang', lang); fd.append('page', cfg.page || '');
    try {
      const r = await fetch(cfg.url, { method: 'POST', body: fd, headers: { Accept: 'application/json' }, credentials: 'same-origin' }).then(x => x.json());
      if (!r.ok) { setState('Try again', 'warn'); result('<i class="bi bi-exclamation-triangle"></i> ' + esc(r.error || 'Not understood.'), 'warn'); return; }
      setState(lang === 'ta-IN' ? 'முடிந்தது' : 'Done', 'ok');
      act(r);
    } catch (e) {
      setState('No connection', 'warn'); result('Could not reach the server. Try again.', 'warn');
    } finally { busy = false; }
  }
  function act(r) {
    const say = r.say || '';
    if (r.do === 'go' && r.url) { result(esc(say), 'ok'); speak(say); setTimeout(() => { location.href = r.url; }, 500); return; }
    if (r.do === 'bill') {
      if (window.QB_voice) { window.QB_voice(r); result(esc(say), r.missing && r.missing.length ? 'warn' : 'ok'); speak(say); }
      else { try { sessionStorage.setItem('vendhan.voiceBill', JSON.stringify(r)); } catch (e) {} result('Opening Quick Bill…', 'ok'); location.href = cfg.quickUrl; }
      return;
    }
    if (r.do === 'search') {
      result(esc(say || 'Searching…'), 'ok');
      if (window.VENDHAN_OPEN_FINDER) { close(); window.VENDHAN_OPEN_FINDER(r.text || ''); }
      return;
    }
    result(esc(say) + (r.url ? ' <a href="' + esc(r.url) + '">Open</a>' : ''), r.do === 'none' ? 'warn' : 'ok');
    speak(say);
  }

  // ---------------------------------------------------------------- wiring
  micBtn.addEventListener('click', () => (listening ? stop() : start()));
  $p('.vc-x').addEventListener('click', close);
  panel.querySelectorAll('.vc-lang button').forEach(b => b.addEventListener('click', () => { lang = b.dataset.l; store.set('vendhan.voiceLang', lang); showLang(); if (listening) { stop(); setTimeout(start, 250); } }));
  $p('.vc-type').addEventListener('submit', ev => { ev.preventDefault(); const i = $p('.vc-type input'); if (i.value.trim()) { handle(i.value.trim()); i.value = ''; } });
  document.addEventListener('click', ev => { if (ev.target.closest('#voiceBtn')) { ev.preventDefault(); panel.hidden ? start() : (listening ? stop() : close()); } });
  document.addEventListener('keydown', ev => {
    if (ev.altKey && !ev.ctrlKey && !ev.metaKey && (ev.key === 'v' || ev.key === 'V')) { ev.preventDefault(); listening ? stop() : start(); }
    else if (ev.key === 'Escape' && !panel.hidden) close();
  });
  window.VoiceControl = { start, handle, close };
})();
