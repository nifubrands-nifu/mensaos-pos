'use strict';
// Dispatch screen: the page opens even if the Wi-Fi blinks; serve actions always go to the main till (never cached).
const VERSION = 'dispatch-v2';
const SHELL = ['/dispatch/', '/dispatch/dispatch.css', '/dispatch/app.js', '/dispatch/manifest.webmanifest', '/dispatch/icon-192.png'];
self.addEventListener('install', (e) => { e.waitUntil(caches.open(VERSION).then((c) => c.addAll(SHELL)).then(() => self.skipWaiting())); });
self.addEventListener('activate', (e) => { e.waitUntil(caches.keys().then((k) => Promise.all(k.filter((x) => x !== VERSION).map((x) => caches.delete(x)))).then(() => self.clients.claim())); });
self.addEventListener('fetch', (e) => {
  const req = e.request; const url = new URL(req.url);
  if (req.method !== 'GET' || url.origin !== location.origin || url.pathname.startsWith('/api') || !url.pathname.startsWith('/dispatch/')) return;
  e.respondWith(caches.open(VERSION).then(async (cache) => {
    const hit = await cache.match(req, { ignoreSearch: true });
    const net = fetch(req).then((r) => { if (r.ok) cache.put(req, r.clone()); return r; }).catch(() => null);
    return hit || (await net) || (req.mode === 'navigate' ? cache.match('/dispatch/') : Response.error());
  }));
});
