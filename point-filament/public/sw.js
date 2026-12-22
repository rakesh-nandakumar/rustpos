/*
 * Vellix Point service worker — makes the panels installable and keeps the
 * app shell fast and usable on a poor connection. See docs/pwa.md.
 *
 * What it deliberately does NOT do: cache pages. Every panel page is
 * per-user, carries a CSRF token and a Livewire snapshot, and must never be
 * replayed stale — a cached page would post yesterday's checksum, or show one
 * cashier's screen to the next. Pages always go to the network; when the
 * network is gone the user gets the offline page instead of the browser's
 * dinosaur. Sales rung up at the till are already safe without this: the
 * POS outbox keeps them on the device and syncs them itself.
 *
 * What it caches: static, versioned assets (Vite build, Filament/Livewire
 * scripts and styles, fonts, images, icons), so the app opens quickly and a
 * flaky connection only has to carry the page itself.
 *
 * Bump VERSION whenever this file's caching rules change; the old caches are
 * removed when the new worker activates.
 */
const VERSION = 'v1';
const PRECACHE = `vellix-precache-${VERSION}`;
const ASSETS = `vellix-assets-${VERSION}`;
const FONTS = `vellix-fonts-${VERSION}`;
const KEEP = [PRECACHE, ASSETS, FONTS];

const MAX_ASSET_ENTRIES = 250;
const MAX_FONT_ENTRIES = 40;

// Relative to this worker's scope, so a sub-directory install works unchanged.
const SCOPE = new URL(self.registration.scope);
const BASE = SCOPE.pathname;
const OFFLINE_URL = new URL('offline.html', SCOPE).href;

const PRECACHE_URLS = [
    OFFLINE_URL,
    new URL('images/pwa/icon-192.png', SCOPE).href,
    new URL('images/pwa/icon-512.png', SCOPE).href,
];

// Hashed file names: a URL's content never changes, so the cache is the truth.
const IMMUTABLE = /^build\//;

// Stable or ?v=-versioned URLs: answer from cache, refresh in the background.
const STATIC = /^(js|css|fonts|images|vendor)\/|^(favicon\.ico|apple-touch-icon\.png)$|^livewire-[^/]+\/[^/]+\.js(\.map)?$|^[^/]+\/app-icon\/[^/]+\.png$|^app-icon\/[^/]+\.png$/;

const FONT_HOSTS = ['fonts.googleapis.com', 'fonts.gstatic.com', 'fonts.bunny.net'];

self.addEventListener('install', (event) => {
    event.waitUntil(
        caches
            .open(PRECACHE)
            .then((cache) => cache.addAll(PRECACHE_URLS))
            .then(() => self.skipWaiting()),
    );
});

self.addEventListener('activate', (event) => {
    event.waitUntil(
        (async () => {
            const names = await caches.keys();
            await Promise.all(
                names
                    .filter((name) => name.startsWith('vellix-') && !KEEP.includes(name))
                    .map((name) => caches.delete(name)),
            );

            // Start the page request while the worker boots, instead of after.
            if (self.registration.navigationPreload) {
                await self.registration.navigationPreload.enable();
            }

            await self.clients.claim();
        })(),
    );
});

self.addEventListener('message', (event) => {
    if (event.data === 'SKIP_WAITING') {
        self.skipWaiting();
    }
});

self.addEventListener('fetch', (event) => {
    const request = event.request;

    // Livewire updates, uploads, sale sync, logins: never touched.
    if (request.method !== 'GET' || request.headers.has('range')) {
        return;
    }

    const url = new URL(request.url);

    if (url.origin === self.location.origin) {
        if (request.mode === 'navigate') {
            event.respondWith(navigate(event));

            return;
        }

        if (!url.pathname.startsWith(BASE)) {
            return;
        }

        const path = url.pathname.slice(BASE.length);

        if (IMMUTABLE.test(path)) {
            event.respondWith(cacheFirst(request, ASSETS, MAX_ASSET_ENTRIES));
        } else if (STATIC.test(path)) {
            event.respondWith(staleWhileRevalidate(event, ASSETS, MAX_ASSET_ENTRIES));
        }

        return;
    }

    if (FONT_HOSTS.includes(url.hostname)) {
        event.respondWith(staleWhileRevalidate(event, FONTS, MAX_FONT_ENTRIES));
    }
});

async function navigate(event) {
    try {
        const preloaded = await event.preloadResponse;

        if (preloaded) {
            return preloaded;
        }

        return await fetch(event.request);
    } catch (error) {
        const offline = await caches.match(OFFLINE_URL, { cacheName: PRECACHE });

        return offline || Response.error();
    }
}

async function cacheFirst(request, cacheName, maxEntries) {
    const cache = await caches.open(cacheName);
    const cached = await caches.match(request);

    if (cached) {
        return cached;
    }

    const response = await fetch(request);
    await store(cache, request, response, maxEntries);

    return response;
}

async function staleWhileRevalidate(event, cacheName, maxEntries) {
    const request = event.request;
    const cache = await caches.open(cacheName);
    const cached = await caches.match(request);

    const refresh = fetch(request)
        .then(async (response) => {
            await store(cache, request, response, maxEntries);

            return response;
        })
        .catch(() => undefined);

    if (cached) {
        // Keep the worker alive until the background refresh has landed.
        event.waitUntil(refresh);

        return cached;
    }

    return (await refresh) || Response.error();
}

async function store(cache, request, response, maxEntries) {
    // Opaque (status 0) is a cross-origin font served without CORS headers.
    const cacheable = response && (response.ok || response.type === 'opaque');

    if (!cacheable || /no-store/i.test(response.headers.get('Cache-Control') || '')) {
        return;
    }

    try {
        await cache.put(request, response.clone());
        await trim(cache, maxEntries);
    } catch (error) {
        // Storage quota exceeded or the like: the response is still served.
    }
}

// Oldest first: Cache Storage keys come back in insertion order.
async function trim(cache, maxEntries) {
    const keys = await cache.keys();

    for (let i = 0; i < keys.length - maxEntries; i++) {
        await cache.delete(keys[i]);
    }
}
