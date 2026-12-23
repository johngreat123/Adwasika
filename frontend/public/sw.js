/* SaaS POS service worker — makes the app open and sell with no internet.
 *
 *  - Install: precaches the app shell and EVERY built file listed in Vite's manifest
 *    (/.vite/manifest.json), so lazy-loaded screens (POS, receipts) also work offline.
 *  - Navigations: network first (fresh deploys win), cached index.html when offline.
 *  - /assets/*: cache first (file names are content-hashed, so they never go stale).
 *  - /api/*: never cached here. The till keeps its own catalogue and sales outbox in IndexedDB,
 *    and back-office reads are saved per shop+user by src/lib/pagecache.js.
 */
const VERSION = 'saas-pos-v4';
const SHELL = ['/', '/index.html', '/favicon.svg', '/manifest.webmanifest', '/print/a4-invoice.css', '/print/labels.css', '/print/receipt.css'];

self.addEventListener('install', (event) => {
  event.waitUntil((async () => {
    const cache = await caches.open(VERSION);
    await cache.addAll(SHELL);
    try {
      const res = await fetch('/.vite/manifest.json', { cache: 'no-store' });
      if (res.ok) {
        const manifest = await res.json();
        const files = new Set();
        Object.values(manifest).forEach((e) => {
          if (e.file) files.add('/' + e.file);
          (e.css || []).forEach((c) => files.add('/' + c));
          (e.assets || []).forEach((a) => files.add('/' + a));
        });
        await cache.addAll([...files]);
      }
    } catch (e) {
      /* dev server or first install without a manifest: runtime caching fills the gaps */
    }
    self.skipWaiting();
  })());
});

self.addEventListener('activate', (event) => {
  event.waitUntil((async () => {
    const keys = await caches.keys();
    await Promise.all(keys.filter((k) => k !== VERSION).map((k) => caches.delete(k)));
    await self.clients.claim();
  })());
});

self.addEventListener('fetch', (event) => {
  const req = event.request;
  if (req.method !== 'GET') return;
  const url = new URL(req.url);
  if (url.origin !== self.location.origin) return;
  if (url.pathname.startsWith('/api/') || url.pathname.startsWith('/uploads/')) return;

  if (req.mode === 'navigate') {
    event.respondWith((async () => {
      try {
        const fresh = await fetch(req);
        const cache = await caches.open(VERSION);
        cache.put('/index.html', fresh.clone());
        return fresh;
      } catch (e) {
        return (await caches.match('/index.html')) || (await caches.match('/')) || Response.error();
      }
    })());
    return;
  }

  event.respondWith((async () => {
    const hit = await caches.match(req);
    if (hit) return hit;
    try {
      const res = await fetch(req);
      if (res.ok && (url.pathname.startsWith('/assets/') || SHELL.includes(url.pathname))) {
        const cache = await caches.open(VERSION);
        cache.put(req, res.clone());
      }
      return res;
    } catch (e) {
      return Response.error();
    }
  })());
});

self.addEventListener('message', (event) => {
  if (event.data === 'skip-waiting') self.skipWaiting();
});
