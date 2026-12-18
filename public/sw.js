/* Service worker Chat AI: cache cangkang statis, navigasi network-first dengan fallback offline.
 * API (?action=…), layanan /v1, webhook, metrics, pratinjau, dan unduhan TIDAK pernah di-cache. */
'use strict';
const VERSION = 'chatai-v5';
const SHELL = ['/offline.html', '/landing.css', '/style.css', '/app.js', '/manifest.webmanifest', '/icons/icon-192.png',
  '/assets/fontawesome/css/fontawesome.min.css?v=6.7.2', '/assets/fontawesome/css/solid.min.css?v=6.7.2'];

self.addEventListener('install', (event) => {
  event.waitUntil(caches.open(VERSION).then((cache) => cache.addAll(SHELL)).then(() => self.skipWaiting()));
});
self.addEventListener('activate', (event) => {
  event.waitUntil(caches.keys().then((keys) => Promise.all(keys.filter((k) => k !== VERSION).map((k) => caches.delete(k)))).then(() => self.clients.claim()));
});

function isStatic(url) {
  return /\.(css|js|woff2?|ttf|png|svg|ico|webmanifest)$/.test(url.pathname) && url.pathname !== '/sw.js';
}

self.addEventListener('fetch', (event) => {
  const req = event.request;
  if (req.method !== 'GET') return;
  const url = new URL(req.url);
  if (url.origin !== self.location.origin) return;
  if (url.searchParams.has('action') || /^\/(webhooks|metrics|preview|s|auth|v1)\//.test(url.pathname + '/')) return;

  if (req.mode === 'navigate') {
    event.respondWith(fetch(req).catch(() => caches.match('/offline.html')));
    return;
  }
  if (isStatic(url)) {
    // stale-while-revalidate: aset diberi ?v=mtime sehingga versi baru punya URL baru.
    event.respondWith(caches.open(VERSION).then(async (cache) => {
      const cached = await cache.match(req);
      const network = fetch(req).then((res) => { if (res.ok) cache.put(req, res.clone()); return res; }).catch(() => cached);
      return cached || network;
    }));
  }
});

self.addEventListener('notificationclick', (event) => {
  event.notification.close();
  const target = event.notification.data?.url || '/';
  event.waitUntil(self.clients.matchAll({ type: 'window', includeUncontrolled: true }).then((list) => {
    for (const client of list) {
      if (new URL(client.url).origin === self.location.origin && 'focus' in client) { client.navigate(target).catch(() => {}); return client.focus(); }
    }
    return self.clients.openWindow(target);
  }));
});
