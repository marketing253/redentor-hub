/* Service worker do SGI instalado como app. Escopo só /apps/sgi.html (não
   mexe nas outras telas do Hub). A tela vem sempre fresca do servidor; a
   cópia guardada só aparece quando a rede cai. A API (.php) nunca passa aqui. */
const CACHE = 'sgi-app-v2';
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

/* Avisos do Windows: o servidor (sgi_push.php) manda uma pendência nova;
   clicar abre o SGI (ou traz para frente a janela que já está aberta). */
self.addEventListener('push', e => {
  let d = {title: 'SGI Redentor', body: 'Você tem uma pendência nova.', tag: 'sgi', url: '/apps/sgi.html'};
  try { if (e.data) d = Object.assign(d, e.data.json()); } catch (err) {}
  e.waitUntil(self.registration.showNotification(d.title, {
    body: d.body, tag: d.tag, renotify: true, requireInteraction: false,
    icon: d.icon || 'sgi-icon-192.png', badge: 'sgi-icon-192.png', data: {url: d.url || '/apps/sgi.html'}
  }));
});

self.addEventListener('notificationclick', e => {
  e.notification.close();
  /* Só abre endereço do próprio SGI. */
  let url = new URL((e.notification.data && e.notification.data.url) || 'sgi.html', self.location.href);
  if (url.origin !== self.location.origin) url = new URL('sgi.html', self.location.href);
  url = url.href;
  e.waitUntil(clients.matchAll({type: 'window', includeUncontrolled: true}).then(cs => {
    const c = cs.find(w => w.url.indexOf('/apps/sgi.html') > -1 && 'focus' in w);
    if (c) return c.focus();
    return clients.openWindow(url);
  }));
});
