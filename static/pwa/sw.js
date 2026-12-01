// Service worker: syarat agar Android menawarkan "Pasang aplikasi", plus penerima notifikasi push.
// SENGAJA tidak menyimpan (cache) apa pun: data reservasi bersifat pribadi dan harus selalu diambil dari server.
self.addEventListener('install', () => self.skipWaiting());
self.addEventListener('activate', e => e.waitUntil(self.clients.claim()));
self.addEventListener('fetch', e => {
  if (e.request.mode !== 'navigate') return;
  e.respondWith(fetch(e.request).catch(() => new Response(
    '<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Tidak ada koneksi</title>' +
    '<body style="font:16px system-ui;display:grid;place-items:center;min-height:100vh;margin:0;padding:24px;text-align:center;color:#14192b">' +
    '<div><h2>Tidak ada koneksi</h2><p>PMS Lite butuh internet. Periksa koneksi Anda, lalu <a href="/">coba lagi</a>.</p></div>',
    {status: 503, headers: {'Content-Type': 'text/html; charset=utf-8'}})));
});

// Notifikasi: pesanan baru / pengeluaran baru yang dicatat dari perangkat lain.
self.addEventListener('push', e => {
  let d = {};
  try { d = e.data ? e.data.json() : {}; } catch (_) { d = {body: e.data ? e.data.text() : ''}; }
  e.waitUntil((async () => {
    await self.registration.showNotification(d.title || 'PMS Lite', {
      body: d.body || '', icon: '/icon-192.png', badge: '/icon-192.png', tag: d.tag || undefined, data: {url: d.url || '/'}
    });
    // jendela aplikasi yang sedang terbuka ikut menyegarkan datanya
    for (const c of await self.clients.matchAll({type: 'window', includeUncontrolled: true})) c.postMessage({type: 'push', tag: d.tag || ''});
  })());
});
self.addEventListener('notificationclick', e => {
  e.notification.close();
  const url = (e.notification.data && e.notification.data.url) || '/';
  e.waitUntil((async () => {
    const list = await self.clients.matchAll({type: 'window', includeUncontrolled: true});
    for (const c of list) if ('focus' in c) return c.focus();
    return self.clients.openWindow(url);
  })());
});
