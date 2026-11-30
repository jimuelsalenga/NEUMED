/* NEUMed service worker.
   It makes the app installable and shows a friendly page when the phone is offline.
   PRIVACY: it never stores signed-in pages, uploaded documents, or anything personal.
   Only public files (styles, scripts, fonts, logo, icons, the offline page) are kept.

   When you change this file, bump VERSION so phones pick up the new version. */

const VERSION = 'neumed-v2';
const STATIC_CACHE = VERSION + '-static';
const CDN_CACHE = VERSION + '-cdn';

const PRECACHE = [
    'offline.html',
    'css/app.css',
    'js/theme.js',
    'js/app.js',
    'js/a11y.js',
    'js/pwa.js',
    'js/idle.js',
    'img/logo.png',
    'icons/icon-192.png',
    'fonts/PlusJakartaSans-400.woff2',
    'fonts/PlusJakartaSans-500.woff2',
    'fonts/PlusJakartaSans-600.woff2',
    'fonts/PlusJakartaSans-700.woff2',
    'fonts/PlusJakartaSans-800.woff2'
];

const CDN_HOSTS = ['cdn.jsdelivr.net', 'cdnjs.cloudflare.com', 'fonts.googleapis.com', 'fonts.gstatic.com'];

// Never touch these: documents, photos, uploads, and the session endpoints
const NEVER_CACHE = /\/(view_file|view_photo|session_ping|home_feed|logout)\.php$|\/uploads\//;

self.addEventListener('install', function (event) {
    event.waitUntil(
        caches.open(STATIC_CACHE)
            // add files one by one, so one missing file (for example a font you haven't added yet) doesn't break the install
            .then(function (cache) { return Promise.all(PRECACHE.map(function (u) { return cache.add(u).catch(function () {}); })); })
            .then(function () { return self.skipWaiting(); })
    );
});

self.addEventListener('activate', function (event) {
    event.waitUntil(
        caches.keys()
            .then(function (keys) {
                return Promise.all(keys.filter(function (k) { return k.indexOf(VERSION) !== 0; }).map(function (k) { return caches.delete(k); }));
            })
            .then(function () { return self.clients.claim(); })
    );
});

self.addEventListener('fetch', function (event) {
    var req = event.request;
    if (req.method !== 'GET') return;

    var url = new URL(req.url);
    var sameOrigin = url.origin === self.location.origin;

    if (sameOrigin && NEVER_CACHE.test(url.pathname)) return;

    // Pages: always ask the server. If the phone is offline, show the offline page.
    if (req.mode === 'navigate') {
        event.respondWith(fetch(req).catch(function () { return caches.match('offline.html'); }));
        return;
    }

    // Our own styles, scripts, fonts and images: newest from the network, cached copy when offline
    if (sameOrigin && /\.(css|js|png|jpg|jpeg|svg|ico|woff2?)$/i.test(url.pathname)) {
        event.respondWith(
            fetch(req).then(function (res) {
                var copy = res.clone();
                caches.open(STATIC_CACHE).then(function (c) { c.put(req, copy); });
                return res;
            }).catch(function () { return caches.match(req); })
        );
        return;
    }

    // Bootstrap, icons and fonts from CDNs: use the saved copy, fetch it once if missing
    if (CDN_HOSTS.indexOf(url.hostname) !== -1) {
        event.respondWith(
            caches.match(req).then(function (hit) {
                return hit || fetch(req).then(function (res) {
                    var copy = res.clone();
                    caches.open(CDN_CACHE).then(function (c) { c.put(req, copy); });
                    return res;
                });
            })
        );
    }
});