/*
 * How to use videos, steps 2 and 3: the Tamil voice (Sarvam AI text-to-speech) for each frame record.js made,
 * then one MP4 per lesson (each picture stays as long as its words) and a Tamil .vtt subtitle file. See tools/videos/README.md.
 *   node tools/videos/make.js <work dir> [lesson …]
 * The key is read from ~/.config/billora/sarvam.key (or SARVAM_KEY_FILE) — never from the project, never committed.
 * Voices are kept in <work dir>/voice by their words: changing one line makes only that line again.
 */
const fs = require('fs'), path = require('path'), os = require('os'), crypto = require('crypto'), { execFileSync } = require('child_process');
const [WORK, ...ONLY] = process.argv.slice(2);
if (!WORK) { console.error('usage: make.js <work dir> [lesson …]'); process.exit(1); }
const MODEL = process.env.SARVAM_TTS_MODEL || 'bulbul:v4-flash', SPEAKER = process.env.SARVAM_TTS_SPEAKER || 'vijay_ta_narration', PACE = Number(process.env.SARVAM_TTS_PACE || 1.0);
const RATE = 24000, GAP = 0.6, END_GAP = 1.0;   // seconds of quiet after each line / after the title cards
const KEYF = process.env.SARVAM_KEY_FILE || path.join(os.homedir(), '.config/billora/sarvam.key');
const sleep = ms => new Promise(ok => setTimeout(ok, ms));

async function voice(text) {
  const dir = path.join(WORK, 'voice'); fs.mkdirSync(dir, { recursive: true });
  const f = path.join(dir, crypto.createHash('sha1').update([MODEL, SPEAKER, PACE, RATE, text].join('|')).digest('hex').slice(0, 16) + '.wav');
  if (fs.existsSync(f)) return f;
  const key = (process.env.SARVAM_API_KEY || fs.readFileSync(KEYF, 'utf8')).trim();   // the same key as Settings → Configure → Voice for videos
  for (let n = 0; ; n++) {
    const r = await fetch('https://api.sarvam.ai/text-to-speech', { method: 'POST', headers: { 'api-subscription-key': key, 'Content-Type': 'application/json' },
      body: JSON.stringify({ text, language_code: 'ta-IN', model: MODEL, speaker: SPEAKER, pace: PACE, speech_sample_rate: RATE, output_audio_codec: 'wav' }) });
    if ((r.status === 429 || r.status >= 500) && n < 5) { await sleep(1000 * 2 ** n); continue; }
    const j = await r.json().catch(() => ({}));
    if (!r.ok || !j.audios || !j.audios[0]) throw new Error(`Sarvam ${r.status}: ${(j.error && j.error.message) || JSON.stringify(j).slice(0, 300)}`);
    fs.writeFileSync(f, Buffer.from(j.audios[0], 'base64'));   // one line is far under the 2,500-character limit: one file
    return f;
  }
}
// the PCM samples of a WAV file (16-bit mono) — Sarvam sends one RIFF file per line
function pcm(file) {
  const b = fs.readFileSync(file);
  if (b.toString('ascii', 0, 4) !== 'RIFF') throw new Error(file + ': not a WAV file');
  let o = 12, fmt = null;
  while (o + 8 <= b.length) {
    const id = b.toString('ascii', o, o + 4); let sz = b.readUInt32LE(o + 4);
    if (id === 'fmt ') fmt = { ch: b.readUInt16LE(o + 10), rate: b.readUInt32LE(o + 12), bits: b.readUInt16LE(o + 22) };
    if (id === 'data') { if (!fmt || fmt.bits !== 16 || fmt.ch !== 1) throw new Error(file + ': expected 16-bit mono'); if (sz === 0 || sz === 0xffffffff || o + 8 + sz > b.length) sz = b.length - o - 8; return { data: b.subarray(o + 8, o + 8 + sz), rate: fmt.rate }; }
    o += 8 + sz + (sz & 1);
  }
  throw new Error(file + ': no sound in it');
}
function wav(file, chunks, rate) {
  const data = Buffer.concat(chunks), h = Buffer.alloc(44);
  h.write('RIFF', 0); h.writeUInt32LE(36 + data.length, 4); h.write('WAVE', 8); h.write('fmt ', 12); h.writeUInt32LE(16, 16); h.writeUInt16LE(1, 20); h.writeUInt16LE(1, 22);
  h.writeUInt32LE(rate, 24); h.writeUInt32LE(rate * 2, 28); h.writeUInt16LE(2, 32); h.writeUInt16LE(16, 34); h.write('data', 36); h.writeUInt32LE(data.length, 40);
  fs.writeFileSync(file, Buffer.concat([h, data]));
}
const ts = s => { const ms = Math.round(s * 1000), h = Math.floor(ms / 3600000), m = Math.floor(ms / 60000) % 60, x = Math.floor(ms / 1000) % 60; return `${String(h).padStart(2, '0')}:${String(m).padStart(2, '0')}:${String(x).padStart(2, '0')}.${String(ms % 1000).padStart(3, '0')}`; };

const FPS = 5;   // GStreamer: still pictures need few frames
let HAVE_GST = true; try { execFileSync('gst-inspect-1.0', ['x264enc'], { stdio: 'ignore' }); } catch (e) { HAVE_GST = false; }
let HAVE_FFMPEG = true; try { execFileSync(process.env.FFMPEG || 'ffmpeg', ['-version'], { stdio: 'ignore' }); } catch (e) { HAVE_FFMPEG = false; }
(async () => {
  const out = path.join(WORK, 'videos'); fs.mkdirSync(out, { recursive: true });
  const lessons = fs.readdirSync(path.join(WORK, 'frames')).filter(k => fs.existsSync(path.join(WORK, 'frames', k, 'frames.json')) && (!ONLY.length || ONLY.includes(k)));
  for (const k of lessons) {
    const frames = JSON.parse(fs.readFileSync(path.join(WORK, 'frames', k, 'frames.json'), 'utf8'));
    const chunks = [], list = [], durs = [], vtt = ['WEBVTT', '']; let t = 0, rate = 0;
    for (const f of frames) {
      const a = pcm(await voice(f.words));
      if (rate && a.rate !== rate) throw new Error('mixed sample rates'); rate = a.rate;
      const gap = f.key === 'intro' || f.key === 'outro' ? END_GAP : GAP, len = a.data.length / 2 / rate, dur = len + gap;
      chunks.push(a.data, Buffer.alloc(Math.round(gap * rate) * 2));
      list.push(`file '${f.png.replace(/'/g, "'\\''")}'`, `duration ${dur.toFixed(3)}`);
      vtt.push(ts(t) + ' --> ' + ts(t + len), f.words, ''); t += dur; durs.push(dur);
    }
    list.push(`file '${frames[frames.length - 1].png.replace(/'/g, "'\\''")}'`);   // the concat demuxer needs the last picture again
    const dir = path.join(WORK, 'build', k); fs.mkdirSync(dir, { recursive: true });
    wav(path.join(dir, 'voice.wav'), chunks, rate);
    fs.writeFileSync(path.join(dir, 'pictures.txt'), list.join('\n') + '\n');
    fs.writeFileSync(path.join(out, k + '.ta.vtt'), vtt.join('\n'));
    if (!HAVE_FFMPEG) {   // GStreamer instead: the pictures as a 5-a-second sequence (links), the voice beside them
      if (!HAVE_GST) { console.log(k, Math.round(t) + ' s of voice ready; no ffmpeg or GStreamer on this computer, so no MP4 yet'); continue; }
      const seq = path.join(dir, 'seq'); fs.rmSync(seq, { recursive: true, force: true }); fs.mkdirSync(seq);
      let n = 0, at = 0;
      for (let i = 0; i < frames.length; i++) {
        at += durs[i];
        for (const end = Math.round(at * FPS); n < end; n++) fs.symlinkSync(frames[i].png, path.join(seq, String(n).padStart(5, '0') + '.png'));
      }
      const mp4 = path.join(out, k + '.mp4');
      execFileSync('gst-launch-1.0', ['-q', '-e',
        'multifilesrc', `location=${seq}/%05d.png`, 'index=0', `caps=image/png,framerate=${FPS}/1`, '!', 'pngdec', '!', 'videoconvert', '!', 'video/x-raw,format=I420', '!',
        'x264enc', 'speed-preset=slow', 'tune=stillimage', 'bitrate=900', `key-int-max=${FPS * 4}`, '!', 'video/x-h264,profile=main', '!', 'h264parse', '!', 'queue', '!', 'mux.',
        'filesrc', `location=${path.join(dir, 'voice.wav')}`, '!', 'wavparse', '!', 'audioconvert', '!', 'audioresample', '!', 'avenc_aac', 'bitrate=96000', '!', 'aacparse', '!', 'queue', '!', 'mux.',
        'mp4mux', 'name=mux', 'faststart=true', '!', 'filesink', `location=${mp4}`], { stdio: 'inherit' });
      fs.rmSync(seq, { recursive: true, force: true });
      console.log(k, Math.round(t) + ' s', (fs.statSync(mp4).size / 1048576).toFixed(1) + ' MB (GStreamer)');
      continue;
    }
    execFileSync(process.env.FFMPEG || 'ffmpeg', ['-y', '-loglevel', 'error', '-f', 'concat', '-safe', '0', '-i', path.join(dir, 'pictures.txt'), '-i', path.join(dir, 'voice.wav'),
      '-vf', 'fps=25,format=yuv420p', '-c:v', 'libx264', '-preset', 'slow', '-crf', '24', '-tune', 'stillimage', '-c:a', 'aac', '-b:a', '96k', '-shortest', '-movflags', '+faststart', path.join(out, k + '.mp4')], { stdio: 'inherit' });
    console.log(k, Math.round(t) + ' s', (fs.statSync(path.join(out, k + '.mp4')).size / 1048576).toFixed(1) + ' MB');
  }
})().catch(e => { console.error('ERR', e.message); process.exit(1); });
