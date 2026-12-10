/* The console as an app (PWA): its service worker, scope the whole site, as PosInnova's.
   It keeps nothing private: every page and every request goes to the server as usual, and
   the figures are never stored on the device. Only when the connection is gone does a page
   open as the offline page (kept here) instead of the browser's error. */
const CACHE = 'etp-app-v1';
const BASE = new URL(self.registration.scope).pathname;          // '/' (or '/edutrustpay/public/' on a dev PC)
const OFFLINE_URL = BASE + 'offline';

self.addEventListener('install', function (event) {
    event.waitUntil(
        caches.open(CACHE).then(function (cache) { return cache.add(new Request(OFFLINE_URL, { cache: 'reload' })); })
            .catch(function () {})
            .then(function () { return self.skipWaiting(); })
    );
});

self.addEventListener('activate', function (event) {
    event.waitUntil(
        caches.keys().then(function (keys) {
            return Promise.all(keys.filter(function (k) { return k.indexOf('etp-app-') === 0 && k !== CACHE; }).map(function (k) { return caches.delete(k); }));
        }).then(function () { return self.clients.claim(); })
    );
});

self.addEventListener('fetch', function (event) {
    const req = event.request;
    if (req.method !== 'GET' || req.mode !== 'navigate') return;      // everything else: the browser as usual
    if (new URL(req.url).pathname.indexOf(BASE + 'api/') === 0) return; // the institutions' reporting API
    event.respondWith(
        fetch(req).catch(function () {
            return caches.match(OFFLINE_URL).then(function (r) {
                return r || new Response('<h1 style="font-family:sans-serif;text-align:center;margin-top:40vh;color:#667085">Offline</h1>',
                    { headers: { 'Content-Type': 'text/html; charset=utf-8' } });
            });
        })
    );
});
