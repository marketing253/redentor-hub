/* Service worker do SGI instalado como app. Escopo só /apps/sgi.html (não
   mexe nas outras telas do Hub). A tela vem sempre fresca do servidor; a
   cópia guardada só aparece quando a rede cai. A API (.php) nunca passa aqui. */
const CACHE = 'sgi-app-v1';
const BASE = ['sgi.html', 'sgi.webmanifest', 'sgi-icon-192.png', 'sgi-icon-512.png'];

self.addEventListener('install', e => {
  self.skipWaiting();
  e.waitUntil(caches.open(CACHE).then(c => c.addAll(BASE).catch(() => {})));
});

self.addEventListener('activate', e => {
  e.waitUntil(caches.keys()
    .then(ks => Promise.all(ks.filter(k => k.indexOf('sgi-app-') === 0 && k !== CACHE).map(k => caches.delete(k))))
    .then(() => self.clients.claim()));
});

self.addEventListener('fetch', e => {
  if (e.request.method !== 'GET') return;
  const u = new URL(e.request.url);
  if (u.origin !== location.origin || u.pathname.endsWith('.php') || u.search.indexOf('action=') > -1) return;
  if (e.request.mode === 'navigate') {
    e.respondWith(
      fetch(new Request(e.request.url, {cache: 'no-store', credentials: 'same-origin'}))
        .then(r => { const c = r.clone(); caches.open(CACHE).then(k => k.put('sgi.html', c)); return r; })
        .catch(() => caches.match('sgi.html'))
    );
  }
});
