/**
 * Service worker (served from the app root so its scope covers the whole app).
 *
 *  - Anything that is not a GET (bookings, logins, saves): never touched.
 *  - /api/, /admin/ and private or one-off pages: network only, never stored.
 *    If you are offline, page loads show offline.html instead of a browser error.
 *  - Public landing pages (/ and /u/name): network first, last copy when offline.
 *  - /assets/ and /uploads/: cache first (their URLs change when files change).
 */
'use strict';

const VERSION = 'v3-pwa-1';
const STATIC  = 'sched-static-' + VERSION;
const PAGES   = 'sched-pages-' + VERSION;
const BASE    = new URL('./', self.location).pathname;     // "/" or "/scheduler/"
const OFFLINE = BASE + 'offline.html';
const PRECACHE = [
    OFFLINE,
    BASE + 'assets/icons/icon-192x192.png'
];
const MAX_PAGES = 12;

self.addEventListener('install', function (event) {
    event.waitUntil(
        caches.open(STATIC)
            .then(function (c) { return c.addAll(PRECACHE.map(function (u) { return new Request(u, { cache: 'reload' }); })); })
            .then(function () { return self.skipWaiting(); })
    );
});

self.addEventListener('activate', function (event) {
    event.waitUntil(
        caches.keys()
            .then(function (keys) {
                return Promise.all(keys.filter(function (k) { return k.indexOf('sched-') === 0 && k !== STATIC && k !== PAGES; })
                    .map(function (k) { return caches.delete(k); }));
            })
            .then(function () { return self.clients.claim(); })
    );
});

function isStatic(path) {
    return path.indexOf(BASE + 'assets/') === 0 || /^uploads\/(logos|avatars)\/[^/]+\.(png|jpe?g|webp|gif)$/i.test(path.slice(BASE.length));
}

/** Only pages with no personal data and no session token may be stored. */
function isPublicLanding(path) {
    const p = path.slice(BASE.length);
    return p === '' || p === 'index.php' || /^u\/[a-z0-9-]+\/?$/.test(p);
}

/** Store a static file and drop older ?v= versions of the same file. */
async function putStatic(request, response) {
    const cache = await caches.open(STATIC);
    const path  = new URL(request.url).pathname;
    const keys  = await cache.keys();
    await Promise.all(keys.filter(function (k) { return new URL(k.url).pathname === path && k.url !== request.url; })
        .map(function (k) { return cache.delete(k); }));
    await cache.put(request, response);
}

async function putPage(request, response) {
    const cache = await caches.open(PAGES);
    await cache.put(request, response);
    const keys = await cache.keys();
    await Promise.all(keys.slice(0, Math.max(0, keys.length - MAX_PAGES)).map(function (k) { return cache.delete(k); }));
}

async function cacheFirst(event) {
    const hit = await caches.match(event.request);
    if (hit) return hit;
    const res = await fetch(event.request);
    if (res.ok && res.type === 'basic') event.waitUntil(putStatic(event.request, res.clone()).catch(function () {}));
    return res;
}

async function page(event, mayStore) {
    try {
        const res = await fetch(event.request);
        if (mayStore && res.ok && res.type === 'basic' && !res.redirected) {
            event.waitUntil(putPage(event.request, res.clone()).catch(function () {}));
        }
        return res;
    } catch (err) {
        if (mayStore) {
            const old = await caches.match(event.request);
            if (old) return old;
        }
        return (await caches.match(OFFLINE)) || Response.error();
    }
}

self.addEventListener('fetch', function (event) {
    const req = event.request;
    if (req.method !== 'GET') return;                       // POST etc.: straight to the network
    const url = new URL(req.url);
    if (url.origin !== self.location.origin || url.pathname.indexOf(BASE) !== 0) return;
    const path = url.pathname;

    if (path.indexOf(BASE + 'api/') === 0) return;          // never intercepted, never cached
    if (isStatic(path)) { event.respondWith(cacheFirst(event)); return; }
    if (req.mode === 'navigate') {
        event.respondWith(page(event, isPublicLanding(path) && url.search === ''));
    }
    // Everything else (manifest, .ics, CSV, feeds): default browser behaviour.
});
