/**
 * sw.js — HOA PH tenant app service worker
 *
 * HTML, app.js, and module scripts are network-first so a deploy is picked up
 * on the next load instead of being stuck behind a stale shell.
 * Other static assets stay stale-while-revalidate. API GET is network-first.
 * Mutating API calls are never cached.
 *
 * install: skipWaiting. activate: drop old caches, clients.claim.
 * The page reloads once when a new worker replaces one that was already
 * in control (see App._registerServiceWorker).
 */

const VERSION       = 'hoaph-sw-v4-20261204a';
const STATIC_CACHE  = 'hoaph-static-' + VERSION;
const RUNTIME_CACHE = 'hoaph-runtime-' + VERSION;

self.addEventListener('install', (event) => {
    event.waitUntil(self.skipWaiting());
});

self.addEventListener('activate', (event) => {
    event.waitUntil(
        caches.keys().then((keys) => Promise.all(
            keys.filter((k) => k !== STATIC_CACHE && k !== RUNTIME_CACHE)
                .map((k) => caches.delete(k))
        )).then(() => self.clients.claim())
    );
});

function isStaticAsset(url) {
    return /\.(?:js|css|html|png|jpg|jpeg|svg|ico|woff2?|ttf)$/i.test(url.pathname);
}

function isApiRequest(url) {
    return url.pathname.endsWith('/php/api.php');
}

function isFreshShell(req, url) {
    if (req.mode === 'navigate') return true;
    const path = url.pathname;
    if (path === '/' || path.endsWith('/index.php') || path.endsWith('/index.html')) return true;
    if (/\/js\/app\.js$/i.test(path)) return true;
    return false;
}

function networkFirst(req, cacheName) {
    return fetch(req).then((res) => {
        if (res && res.ok && cacheName) {
            const clone = res.clone();
            caches.open(cacheName).then((c) => c.put(req, clone)).catch(() => {});
        }
        return res;
    }).catch(() => caches.match(req).then((cached) =>
        cached || new Response('Offline', { status: 503, headers: { 'Content-Type': 'text/plain' } })
    ));
}

self.addEventListener('fetch', (event) => {
    const req = event.request;
    if (req.method !== 'GET') {
        return;
    }
    const url = new URL(req.url);
    if (url.origin !== self.location.origin) return;

    if (url.pathname.endsWith('/sw.js')) return;
    if (url.pathname.endsWith('/sse.php')) return;

    if (isApiRequest(url)) {
        event.respondWith(
            fetch(req).then((res) => {
                if (res && res.ok && res.headers.get('content-type')?.includes('json')) {
                    const clone = res.clone();
                    caches.open(RUNTIME_CACHE).then((c) => c.put(req, clone)).catch(() => {});
                }
                return res;
            }).catch(() => caches.match(req).then((cached) =>
                cached || new Response(JSON.stringify({
                    status: 'error',
                    offline: true,
                    message: 'Offline and no cached response.'
                }), { status: 503, headers: { 'Content-Type': 'application/json' } })
            ))
        );
        return;
    }

    if (isFreshShell(req, url) || /\/js\/(?:modules\/)?[^/]+\.js$/i.test(url.pathname)) {
        event.respondWith(networkFirst(req, STATIC_CACHE));
        return;
    }

    if (isStaticAsset(url)) {
        event.respondWith(
            caches.match(req).then((cached) => {
                const networked = fetch(req).then((res) => {
                    if (res && res.ok) {
                        const clone = res.clone();
                        caches.open(STATIC_CACHE).then((c) => c.put(req, clone)).catch(() => {});
                    }
                    return res;
                }).catch(() => cached);
                return cached || networked;
            })
        );
    }
});
