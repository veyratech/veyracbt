/**
 * Service Worker — CBT Online Student PWA (v4)
 *
 * LINGKUP: sw.js berada di root aplikasi → BASE di-derivasikan dari
 * self.location sehingga BERLAKU DI DUA LINGKUNGAN:
 *   - lokal XAMPP : http://localhost/cbtonline/  → BASE = .../cbtonline/
 *   - live (root) : https://domain/              → BASE = https://domain/
 * (Versi lama hardcode '/cbtonline/...' sehingga di live cache tidak
 *  pernah terisi dan SW nyaris mati — versi ini memperbaikinya.)
 *
 * STRATEGI:
 *   - Aset statis (CSS/JS/PNG/font, URL berisi ?v=filemtime) → stale-while-revalidate
 *   - Halaman HTML dinamis  → network-first + fallback cache (bisa offline ringan)
 *   - manifest/splash/logo/ikon (dinamis per tenant, URL di-scope ?id/?t) → SWR
 *   - POST, /api/, param ajax/export        → network-only (data ujian WAJIB fresh)
 *   - Navigasi offline total → halaman "offline" bawaan (bukan CSS mentah)
 */
'use strict';

const CACHE_NAME  = 'cbt-v4';
const BASE        = new URL('.', self.location.href).href; // mis. https://cbt.veyraccreative.site/
const CACHE_LIMIT = 60;                                     // batas entry, LRU kasar

// Aset shell yang di-precache saat install (path RELATIF terhadap BASE).
// Jika satu file 404 (mis. host belum punya file), install tetap sukses.
const STATIC_ASSETS = [
    'assets/css/style.css',
    'assets/css/student.css',
    'assets/css/exam.css',
    'assets/js/student-portal.js',
    'assets/js/dashboard.js',
    'assets/js/exam-engine.js',
    'assets/js/pwa.js',
    'pwa/icon-192.png',
    'pwa/icon-512.png',
];

function resolve(path) {
    return new URL(path, BASE).href;
}

// ── INSTALL: precache shell (best-effort, satu-satu agar 404 tidak menggagalkan) ──
self.addEventListener('install', (event) => {
    event.waitUntil(
        caches.open(CACHE_NAME).then(async (cache) => {
            for (const url of STATIC_ASSETS.map(resolve)) {
                try { await cache.add(url); } catch (e) { /* aset belum ada di host ini — skip */ }
            }
        }).then(() => self.skipWaiting())
    );
});

// ── ACTIVATE: bersihkan cache versi lama + batasi jumlah entry ─────────────
self.addEventListener('activate', (event) => {
    event.waitUntil(
        caches.keys().then((keys) =>
            Promise.all(keys.filter((k) => k !== CACHE_NAME).map((k) => caches.delete(k)))
        ).then(() => self.clients.claim())
    );
    // Trim cache (pertahankan entry terakhir yang ditambahkan)
    self.clients.claim();
});

self.addEventListener('activate', () => {
    caches.open(CACHE_NAME).then(async (cache) => {
        const keys = await cache.keys();
        if (keys.length > CACHE_LIMIT) {
            await Promise.all(keys.slice(0, keys.length - CACHE_LIMIT).map((k) => cache.delete(k)));
        }
    });
});

// ── Message dari halaman (pwa.js): minta aktivasi SW baru tanpa reload dua kali
self.addEventListener('message', (event) => {
    if (event.data && event.data.type === 'SKIP_WAITING') {
        self.skipWaiting();
    }
});

// ── FETCH ─────────────────────────────────────────────────────────────────
function isNetworkOnly(req, url) {
    if (req.method !== 'GET') return true;                 // POST/submit = selalu fresh
    if (url.pathname.includes('/api/')) return true;        // endpoint API
    if (url.search.includes('ajax=') || url.search.includes('export=')) return true;
    return false;
}

function swr(req, cacheName) {
    return caches.match(req, { cacheName }).then((cached) => {
        const network = fetch(req).then((res) => {
            if (res && res.status === 200 && res.type === 'basic') {
                const clone = res.clone();
                caches.open(cacheName).then((c) => c.put(req, clone));
            }
            return res;
        }).catch(() => cached);
        return cached || network;
    });
}

function networkFirst(req, cacheName) {
    return fetch(req)
        .then((res) => {
            if (res && res.status === 200 && res.type === 'basic') {
                const clone = res.clone();
                caches.open(cacheName).then((c) => c.put(req, clone));
            }
            return res;
        })
        .catch(() =>
            caches.match(req, { cacheName }).then((cached) => {
                if (cached) return cached;
                if (req.mode === 'navigate') return offlinePage();
                return Response.error();
            })
        );
}

// Halaman offline (jaringan benar-benar mati saat navigasi)
function offlinePage() {
    const html = `<!doctype html><html lang="id"><head><meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <title>Koneksi Terputus — CBT Online</title>
    <style>
      *{box-sizing:border-box}body{margin:0;font-family:Inter,system-ui,sans-serif;background:#F6F7FB;color:#0F172A;display:flex;align-items:center;justify-content:center;min-height:100vh;padding:24px}
      .box{background:#fff;border:1px solid #E2E8F0;border-radius:16px;padding:36px 32px;max-width:420px;text-align:center;box-shadow:0 10px 30px rgba(16,24,40,.08)}
      .ico{width:64px;height:64px;margin:0 auto 16px;border-radius:16px;background:#EEF2FF;display:flex;align-items:center;justify-content:center}
      h1{font-size:18px;margin:0 0 8px}p{font-size:13.5px;color:#64748B;line-height:1.7;margin:0 0 18px}
      button{border:none;background:#4F46E5;color:#fff;font-weight:700;font-size:14px;padding:11px 26px;border-radius:10px;cursor:pointer}
    </style></head><body>
    <div class="box">
      <div class="ico"><svg width="30" height="30" viewBox="0 0 24 24" fill="none" stroke="#4F46E5" stroke-width="2"><path d="M1 9l22 12"/><path d="M22.5 14.5A2.4 2.4 0 0 0 21 9.1L12.9 4"/><path d="M7.8 5.2l8.9 5.4"/><circle cx="12" cy="12" r="2.2"/><path d="M3.3 10.5a16 16 0 0 0 17.4 0"/><path d="M6 13.5a10.5 10.5 0 0 1 12 0"/><line x1="2" y1="2" x2="22" y2="22" stroke="#EF4444" stroke-width="2.5"/></svg></div>
      <h1>Koneksi sedang terputus</h1>
      <p>Portal CBT tidak bisa dimuat saat offline. Halaman yang sudah dibuka sebelumnya masih bisa dilihat, tetapi <b>ujian tidak dapat dimulai/dikerjakan</b> tanpa internet. Cek jaringan, lalu coba muat ulang.</p>
      <button onclick="location.reload()">Coba Lagi</button>
    </div></body></html>`;
    return new Response(html, { status: 503, statusText: 'Offline', headers: { 'Content-Type': 'text/html; charset=utf-8' } });
}

self.addEventListener('fetch', (event) => {
    const req = event.request;
    const url = new URL(req.url);

    // Hanya request di scope asal aplikasi
    if (url.origin !== self.location.origin) return;

    if (isNetworkOnly(req, url)) return; // lewat ke jaringan (data fresh)

    const doc = req.mode === 'navigate' || req.destination === 'document';
    const isPhpDynamic = /\.php($|\?)/.test(url.pathname + (url.search || ''));

    if (doc || isPhpDynamic) {
        // Halaman dinamis: network-first + fallback cache (bisa offline ringan)
        event.respondWith(networkFirst(req, CACHE_NAME));
        return;
    }

    // Aset statis & gambar dinamis per tenant (manifest/logo/splash/ikon)
    event.respondWith(swr(req, CACHE_NAME));
});

// ── PUSH (pengumuman guru — future) dengan path relative terhadap BASE ──
self.addEventListener('push', (event) => {
    let data = {};
    try { data = event.data ? event.data.json() : {}; } catch (e) {}
    const title = data.title || 'Pengumuman Ujian';
    event.waitUntil(self.registration.showNotification(title, {
        body: data.body || 'Ada jadwal ujian baru!',
        icon: resolve('pwa/icon-192.png'),
        badge: resolve('pwa/icon-192.png'),
        vibrate: [200, 100, 200],
        tag: 'cbt-notification',
        renotify: true,
    }));
});

self.addEventListener('notificationclick', (event) => {
    event.notification.close();
    event.waitUntil(
        clients.openWindow(resolve('student/dashboard.php'))
    );
});
