/* Morning notification in the browser (includes/web_push.php). The push carries no data: on it, ask the shop for this
   browser's brief (api/push_brief.php, found by the subscription's endpoint) and show it. Tapping opens Reminders. */
self.addEventListener('install', () => self.skipWaiting());
self.addEventListener('activate', e => e.waitUntil(self.clients.claim()));

self.addEventListener('push', e => e.waitUntil((async () => {
  let d = null;
  try {
    const sub = await self.registration.pushManager.getSubscription();
    const r = await fetch(new URL('api/push_brief.php', self.location), {
      method: 'POST', headers: { 'Content-Type': 'application/json' }, credentials: 'omit',
      body: JSON.stringify({ endpoint: sub ? sub.endpoint : '' }),
    });
    if (r.ok) d = await r.json();
  } catch (err) { /* offline: the general text below */ }
  const lines = d && d.lines && d.lines.length ? d.lines : ['Open to see today\'s reminders.'];
  await self.registration.showNotification(d && d.title ? d.title : 'Good morning', {
    body: lines.join('\n'), icon: d && d.icon ? d.icon : undefined, tag: 'morning-brief', renotify: true,
    data: { url: d && d.url ? d.url : new URL('reminders/index.php?tab=todo', self.location).href },
  });
})()));

self.addEventListener('notificationclick', e => {
  e.notification.close();
  const url = e.notification.data && e.notification.data.url;
  e.waitUntil((async () => {
    const wins = await self.clients.matchAll({ type: 'window', includeUncontrolled: true });
    for (const w of wins) if (w.url.startsWith(self.registration.scope)) { await w.focus(); return w.navigate(url); }
    return self.clients.openWindow(url);
  })());
});
