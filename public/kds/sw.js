'use strict';
// Kitchen screen service worker: the screen itself opens with no network; data and codes never come from here.
const VERSION = 'kds-v3';
const SHELL = ['/kds/', '/kds/kds.css', '/kds/app.js', '/kds/manifest.webmanifest', '/kds/icon-192.png', '/assets/js/csrf.js'];
self.addEventListener('install', (e) => { e.waitUntil(caches.open(VERSION).then((c) => c.addAll(SHELL)).then(() => self.skipWaiting())); });
self.addEventListener('activate', (e) => {
  e.waitUntil(caches.keys().then((keys) => Promise.all(keys.filter((k) => k !== VERSION).map((k) => caches.delete(k)))).then(() => self.clients.claim()));
});
self.addEventListener('fetch', (e) => {
  const req = e.request; const url = new URL(req.url);
  if (req.method !== 'GET' || url.origin !== location.origin) return;
  if (url.pathname.startsWith('/api') || url.pathname.startsWith('/media')) return;       // live data: network only
  if (!url.pathname.startsWith('/kds/') && url.pathname !== '/assets/js/csrf.js') return;
  e.respondWith(caches.open(VERSION).then(async (cache) => {
    const hit = await cache.match(req, { ignoreSearch: true });
    const net = fetch(req).then((res) => { if (res.ok) cache.put(req, res.clone()); return res; }).catch(() => null);
    return hit || (await net) || (req.mode === 'navigate' ? cache.match('/kds/') : Response.error());
  }));
});
