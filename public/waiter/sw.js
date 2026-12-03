'use strict';
// Waiter app service worker: the screens open with no network (the till may be a Wi-Fi drop away), data never comes from here,
// and a push from the main till shows a notification even when the app is closed.
const VERSION = 'waiter-v1';
const SHELL = ['/waiter/', '/waiter/app.css', '/waiter/app.js', '/waiter/manifest.webmanifest', '/waiter/icon-192.png', '/assets/js/theme.js'];

self.addEventListener('install', (e) => { e.waitUntil(caches.open(VERSION).then((c) => c.addAll(SHELL)).then(() => self.skipWaiting())); });
self.addEventListener('activate', (e) => {
  e.waitUntil(caches.keys().then((keys) => Promise.all(keys.filter((k) => k !== VERSION).map((k) => caches.delete(k)))).then(() => self.clients.claim()));
});

self.addEventListener('fetch', (e) => {
  const req = e.request; const url = new URL(req.url);
  if (req.method !== 'GET' || url.origin !== location.origin) return;
  if (url.pathname.startsWith('/api') || url.pathname.startsWith('/media')) return;       // live data and pictures: network only
  if (!url.pathname.startsWith('/waiter/') && url.pathname !== '/assets/js/theme.js') return;
  // stale-while-revalidate: show what we have now, refresh it for next time
  e.respondWith(caches.open(VERSION).then(async (cache) => {
    const hit = await cache.match(req, { ignoreSearch: true });
    const net = fetch(req).then((res) => { if (res.ok) cache.put(req, res.clone()); return res; }).catch(() => null);
    return hit || (await net) || (req.mode === 'navigate' ? cache.match('/waiter/') : Response.error());
  }));
});

self.addEventListener('push', (e) => {
  let d = {};
  try { d = e.data ? e.data.json() : {}; } catch (err) { d = { title: 'MensaOS', body: e.data ? e.data.text() : '' }; }
  const order = d.data && d.data.order_id;
  e.waitUntil(self.registration.showNotification(d.title || 'MensaOS', {
    body: d.body || '', tag: d.id ? 'n' + d.id : undefined, icon: '/waiter/icon-192.png', badge: '/waiter/icon-192.png', renotify: true,
    data: { url: order ? '/waiter/#/order/' + order : '/waiter/#/notifications' },
  }));
});

self.addEventListener('notificationclick', (e) => {
  e.notification.close();
  const url = (e.notification.data && e.notification.data.url) || '/waiter/';
  e.waitUntil(self.clients.matchAll({ type: 'window', includeUncontrolled: true }).then((list) => {
    for (const c of list) { if (c.url.includes('/waiter/')) { c.navigate(url); return c.focus(); } }
    return self.clients.openWindow(url);
  }));
});
