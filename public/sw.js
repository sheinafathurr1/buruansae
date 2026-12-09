/*
 * Service worker Buruan SAE (portal & aplikasi petugas).
 *
 * - Halaman selalu diambil dari server: data dashboard tidak pernah disimpan di
 *   ponsel. Bila tidak ada koneksi, tampil halaman offline.
 * - Tampilan (CSS/JS/font hasil build, namanya berubah tiap rilis) disimpan agar
 *   aplikasi cepat dibuka; gambar disimpan sementara (paling banyak MAX_IMAGES).
 * - Form (POST) dan API tidak disentuh.
 *
 * Ubah VERSION bila daftar PRECACHE berubah.
 */
const VERSION = 'v1';
const STATIC_CACHE = `buruansae-static-${VERSION}`;
const IMAGE_CACHE = `buruansae-images-${VERSION}`;
const SCOPE = new URL(self.registration.scope);
const OFFLINE_URL = new URL('offline.html', SCOPE).href;
// offline.html mandiri (gambar & gaya di dalam file), karena tampil di alamat halaman yang gagal dibuka.
const PRECACHE = [OFFLINE_URL];
const MAX_STATIC = 80;
const MAX_IMAGES = 120;

self.addEventListener('install', (event) => {
    event.waitUntil(
        caches.open(STATIC_CACHE)
            .then((cache) => cache.addAll(PRECACHE))
            .then(() => self.skipWaiting()),
    );
});

self.addEventListener('activate', (event) => {
    event.waitUntil(
        caches.keys()
            .then((keys) => Promise.all(keys
                .filter((key) => key.startsWith('buruansae-') && key !== STATIC_CACHE && key !== IMAGE_CACHE)
                .map((key) => caches.delete(key))))
            .then(() => self.clients.claim()),
    );
});

self.addEventListener('fetch', (event) => {
    const { request } = event;
    if (request.method !== 'GET') return;

    const url = new URL(request.url);
    if (url.origin !== SCOPE.origin || !url.pathname.startsWith(SCOPE.pathname)) return;

    if (request.mode === 'navigate') {
        event.respondWith(fetch(request).catch(() => caches.match(OFFLINE_URL)));
        return;
    }

    const path = url.pathname.slice(SCOPE.pathname.length);
    if (path.startsWith('build/')) {
        event.respondWith(cacheFirst(request, STATIC_CACHE, MAX_STATIC));
    } else if (/^(images|storage)\/.+\.(png|jpe?g|webp|gif|svg|ico)$/i.test(path)) {
        event.respondWith(staleWhileRevalidate(request, IMAGE_CACHE, MAX_IMAGES));
    }
});

async function cacheFirst(request, cacheName, limit) {
    const cached = await caches.match(request);
    if (cached) return cached;
    const response = await fetch(request);
    if (response.ok && response.type === 'basic') await put(cacheName, request, response.clone(), limit);
    return response;
}

async function staleWhileRevalidate(request, cacheName, limit) {
    const cached = await caches.match(request);
    const network = fetch(request)
        .then(async (response) => {
            if (response.ok && response.type === 'basic') await put(cacheName, request, response.clone(), limit);
            return response;
        })
        .catch(() => cached || Response.error());
    return cached || network;
}

async function put(cacheName, request, response, limit) {
    const cache = await caches.open(cacheName);
    await cache.put(request, response);
    const keys = await cache.keys();
    const removable = keys.filter((key) => !PRECACHE.includes(key.url));
    await Promise.all(removable.slice(0, Math.max(0, removable.length - limit)).map((key) => cache.delete(key)));
}
