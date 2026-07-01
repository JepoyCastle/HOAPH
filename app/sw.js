/**
 * sw.js — La Belle HOA Service Worker
 *
 * Strategies:
 *   - Static assets (JS, CSS, HTML, PNG, ICO): stale-while-revalidate
 *   - API GET (/app/php/api.php?...): network-first, cache fallback
 *   - API mutating (POST/PUT/DELETE/PATCH): never cached; offline → 503
 *     (the main thread App.api() handles its own IndexedDB queue)
 */

const VERSION       = 'hoaph-sw-v1-20260504a';
const STATIC_CACHE  = 'hoaph-static-' + VERSION;
const RUNTIME_CACHE = 'hoaph-runtime-' + VERSION;
const STATIC_ASSETS = [
    '/',
    '/index.html',
    '/manifest.json',
];

self.addEventListener('install', (event) => {
    event.waitUntil(
        caches.open(STATIC_CACHE)
            .then((cache) => cache.addAll(STATIC_ASSETS).catch(() => null))
            .then(() => self.skipWaiting())
    );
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

self.addEventListener('fetch', (event) => {
    const req = event.request;
    if (req.method !== 'GET') {
        return; // Mutating requests pass through. App.api() handles the queue.
    }
    const url = new URL(req.url);
    if (url.origin !== self.location.origin) return;

    // SSE bypass — never intercept long-lived streams
    if (url.pathname.endsWith('/sse.php')) return;

    if (isApiRequest(url)) {
        // Network-first for API GET; on failure serve last good response.
        event.respondWith(
            fetch(req).then((res) => {
                if (res && res.ok && res.headers.get('content-type')?.includes('json')) {
                    const clone = res.clone();
                    caches.open(RUNTIME_CACHE).then((c) => c.put(req, clone));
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

    if (isStaticAsset(url) || STATIC_ASSETS.includes(url.pathname)) {
        // Stale-while-revalidate for static assets.
        event.respondWith(
            caches.match(req).then((cached) => {
                const networked = fetch(req).then((res) => {
                    if (res && res.ok) {
                        const clone = res.clone();
                        caches.open(STATIC_CACHE).then((c) => c.put(req, clone));
                    }
                    return res;
                }).catch(() => cached);
                return cached || networked;
            })
        );
    }
});
