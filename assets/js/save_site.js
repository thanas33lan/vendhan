/*
 * "Add bookmark" and "Add to home screen / Install on this computer" (includes/public_page.php pub_save_buttons()).
 * No browser lets a page add a bookmark by itself, so that button shows the keys / menu of this browser. The other one
 * opens the browser's own install question where there is one (Chrome, Edge, Brave … on Android, Windows, Ubuntu, Mac);
 * elsewhere it shows the steps.
 */
(() => {
  const box = document.querySelector('[data-save]'); if (!box) return;
  const ua = navigator.userAgent, touchMac = /Macintosh/.test(ua) && navigator.maxTouchPoints > 1;
  const ios = /iPhone|iPad|iPod/.test(ua) || touchMac, android = /Android/.test(ua), mac = /Macintosh/.test(ua) && !ios;
  const firefox = /Firefox|FxiOS/.test(ua), safari = mac && /Safari/.test(ua) && !/Chrome|Chromium|Edg/.test(ua), mobile = ios || android;
  if (matchMedia('(display-mode: standalone)').matches || navigator.standalone) return;   // opened from its own icon already
  box.hidden = false;
  const home = box.querySelector('[data-home]'), dlg = box.querySelector('dialog');
  home.querySelector('span').textContent = mobile ? 'Add to home screen' : 'Install on this computer';
  const show = (title, steps, note) => {
    dlg.querySelector('h2').textContent = title;
    dlg.querySelector('ol').replaceChildren(...steps.map(s => Object.assign(document.createElement('li'), { textContent: s })));
    const p = dlg.querySelector('[data-note]'); p.textContent = note || ''; p.hidden = !note;
    dlg.showModal();
  };
  let ask = null;
  addEventListener('beforeinstallprompt', e => { e.preventDefault(); ask = e; });
  addEventListener('appinstalled', () => { ask = null; box.hidden = true; });

  box.querySelector('[data-mark]').onclick = () => show('Add a bookmark',
    ios ? ['Tap the Share button of your browser.', 'Choose Add Bookmark.', 'Tap Save.']
    : android ? ['Tap the menu (⋮) of your browser.', firefox ? 'Tap Bookmark, or Add next to it.' : 'Tap the star ☆.']
    : [`Press ${mac ? '⌘ Command + D' : 'Ctrl + D'} on the keyboard.`, 'Press Done or Save.'],
    mobile ? '' : `To see your bookmarks under the address bar, press ${mac ? '⌘ + Shift + B' : 'Ctrl + Shift + B'}.`);

  home.onclick = async () => {
    if (ask) { const e = ask; ask = null; e.prompt(); try { await e.userChoice; } catch (err) { /* closed */ } return; }
    if (ios) return show('Add to home screen', ['Tap the Share button of your browser.', 'Choose Add to Home Screen.', 'Tap Add.']);
    if (android) return show('Add to home screen', ['Tap the menu (⋮) of your browser.', 'Choose Add to Home screen or Install app.', 'Tap Add or Install.'], 'The Billora Android app does more: photos, scanning and notifications. Its download is on this site.');
    if (safari) return show('Install on this computer', ['In the menu at the top, open File.', 'Choose Add to Dock.', 'Press Add.']);
    show('Install on this computer',
      [...(firefox ? ['Firefox cannot do this everywhere. Open this page in Chrome, Chromium, Edge or Brave.'] : []),
        'Open the browser menu (⋮) at the top right.', 'Chrome: Cast, save and share, then Install page as app. Edge: Apps, then Install this site as an app.', 'Press Install.'],
      'Billora then opens in its own window, from the apps menu on Ubuntu or the Start menu on Windows.');
  };
  dlg.addEventListener('click', e => { if (e.target === dlg) dlg.close(); });
})();
