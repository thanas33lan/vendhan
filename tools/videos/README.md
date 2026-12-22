# How to use videos (Tamil voice)

One MP4 per website lesson (`assets/js/learn.js`): the real pages with the lesson pointing at each button,
a Tamil subtitle strip under the page, and a Tamil voice from Sarvam AI. Made on a laptop, from a throwaway
test copy with made-up shop data. Never record a shop's own site or database.

Files here:

- `narration_ta.json` — the Tamil words for each lesson: `intro`, one line per step (keyed by the step's English title), `outro`. Have a Tamil speaker check changes.
- `seed.php` — makes the throwaway database `vendhan_video…` with made-up customers, products and bills.
- `record.js` — plays each lesson in Chrome and saves one 1280 × 720 picture per step (page + subtitle).
- `make.js` — the voice for each line (Sarvam AI, kept in `voice/` by its words, so only changed lines cost again), then the MP4 and a `.vtt` subtitle file.

Needs: Google Chrome, Node, `puppeteer-core@22` in `~/billora-video-tools` (Node 18), `ffmpeg`, and the Sarvam key
in `~/.config/billora/sarvam.key` (mode 600) or `SARVAM_API_KEY`. The key is also kept in Settings → Configure →
Voice for videos. Never put it in the project.

Steps (work folder `~/billora-video-work`):

1. Copy the site there (no `.git`, `mobile`, `downloads`, `bills`), give the copy the top edition and a `testlogin3.php`
   that signs in the first admin (test copy only), then `php tools/videos/seed.php ~/billora-video-work/site vendhan_video`.
2. `PHP_CLI_SERVER_WORKERS=6 php -S 127.0.0.1:8766 -t site router.php` (the router sets `DB_NAME` to `vendhan_video`).
3. `node tools/videos/record.js http://127.0.0.1:8766/ ~/billora-video-work [lesson …]`
4. `node tools/videos/make.js ~/billora-video-work [lesson …]` → `videos/<lesson>.mp4` and `<lesson>.ta.vtt`
5. Stop the server and drop `vendhan_video`.

Voice settings: `SARVAM_TTS_MODEL` (default `bulbul:v4-flash`), `SARVAM_TTS_SPEAKER` (default `vijay_ta_narration`; `gokul_ta_narration` is the other Tamil narrator), `SARVAM_TTS_PACE` (1.0).
Cost: Sarvam bills per 1,000 characters; all nine lessons are about 6,400 characters.
