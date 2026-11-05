/*
 * RailVerse service worker: keeps the on-board page (/onboard) and its assets available offline.
 *
 * - /_next/static/* and /icons/*: cache-first (file names are content-hashed).
 * - /onboard: network-first, cached copy when offline.
 * - Other pages: network only, /offline.html when offline. Railway data pages are deliberately not cached, so an old
 *   status is never shown as if it were current.
 * - API calls are never intercepted; saved journeys live in IndexedDB, not here.
 *
 * Registered in production builds only (see components/pwa/ServiceWorkerRegister.tsx).
 */
const VERSION = 'v1';
const STATIC_CACHE = `rv-static-${VERSION}`;
const PAGE_CACHE = `rv-pages-${VERSION}`;
const OFFLINE_URL = '/offline.html';
const ONBOARD_URL = '/onboard';
const PRECACHE = [OFFLINE_URL, '/manifest.webmanifest', '/icons/icon-192.png', '/icons/icon-512.png'];

self.addEventListener('install', (event) => {
  event.waitUntil(
    (async () => {
      const cache = await caches.open(STATIC_CACHE);
      await cache.addAll(PRECACHE);
      // Best effort: the on-board page is also cached again whenever a journey is saved.
      await warm(ONBOARD_URL).catch(() => undefined);
      await self.skipWaiting();
    })(),
  );
});

self.addEventListener('activate', (event) => {
  event.waitUntil(
    (async () => {
      const keep = new Set([STATIC_CACHE, PAGE_CACHE]);
      for (const key of await caches.keys()) if (key.startsWith('rv-') && !keep.has(key)) await caches.delete(key);
      await self.clients.claim();
    })(),
  );
});

self.addEventListener('message', (event) => {
  if (event.data?.type !== 'warm') return;
  const done = warm(ONBOARD_URL).then(
    () => ({ type: 'warmed', ok: true }),
    () => ({ type: 'warmed', ok: false }),
  );
  event.waitUntil(done.then((reply) => event.source?.postMessage(reply)));
});

self.addEventListener('fetch', (event) => {
  const request = event.request;
  if (request.method !== 'GET') return;
  const url = new URL(request.url);
  if (url.origin !== self.location.origin) return;

  if (url.pathname.startsWith('/_next/static/') || url.pathname.startsWith('/icons/')) {
    event.respondWith(cacheFirst(request));
    return;
  }
  if (request.mode === 'navigate') {
    event.respondWith(navigate(request, url));
  }
});

async function cacheFirst(request) {
  const cached = await caches.match(request);
  if (cached) return cached;
  const response = await fetch(request);
  if (response.ok) {
    const cache = await caches.open(STATIC_CACHE);
    await cache.put(request, response.clone());
  }
  return response;
}

async function navigate(request, url) {
  const onboard = url.pathname === ONBOARD_URL;
  try {
    const response = await fetch(request);
    if (onboard && response.ok) {
      const cache = await caches.open(PAGE_CACHE);
      await cache.put(ONBOARD_URL, response.clone());
    }
    return response;
  } catch (error) {
    if (onboard) {
      const cached = await caches.match(ONBOARD_URL, { cacheName: PAGE_CACHE });
      if (cached) return cached;
    }
    const offline = await caches.match(OFFLINE_URL);
    if (offline) return offline;
    throw error;
  }
}

/** Caches a page and every static asset its HTML references (scripts, styles, fonts). */
async function warm(path) {
  const response = await fetch(path, { cache: 'no-store', credentials: 'same-origin' });
  if (!response.ok) throw new Error(`warm ${path}: ${response.status}`);
  const html = await response.clone().text();
  const pages = await caches.open(PAGE_CACHE);
  await pages.put(path, response);

  const assets = new Set(html.match(/\/_next\/static\/[^"'\s)\\]+/g) ?? []);
  const cache = await caches.open(STATIC_CACHE);
  await Promise.all(
    [...assets].map(async (asset) => {
      if (await cache.match(asset)) return;
      const r = await fetch(asset);
      if (r.ok) await cache.put(asset, r);
    }),
  );
}

/*
 * Push notifications (journey alerts from the backend, see TrainAlertNotification::toWebPush) and local
 * notifications from the On-board destination alarm both open a same-origin path when clicked.
 */
self.addEventListener('push', (event) => {
  let data = {};
  try {
    data = event.data ? event.data.json() : {};
  } catch {
    data = { body: event.data ? event.data.text() : '' };
  }
  const observed = data.observed_at ? Date.parse(data.observed_at) : NaN;
  event.waitUntil(
    self.registration.showNotification(data.title || 'RailVerse', {
      body: data.body || '',
      tag: data.tag,
      icon: '/icons/icon-192.png',
      badge: '/icons/icon-192.png',
      // Shown as the notification time, so a late delivery is visibly old.
      timestamp: Number.isFinite(observed) ? observed : Date.now(),
      data: { url: localPath(data.url) },
    }),
  );
});

self.addEventListener('notificationclick', (event) => {
  event.notification.close();
  const url = localPath(event.notification.data?.url);
  event.waitUntil(
    (async () => {
      const windows = await self.clients.matchAll({ type: 'window', includeUncontrolled: true });
      const same = windows.find((w) => new URL(w.url).pathname === url.split('#')[0]);
      if (same) return same.focus();
      return self.clients.openWindow(url);
    })(),
  );
});

/** Only paths on this site are opened from a notification. */
function localPath(value) {
  return typeof value === 'string' && value.startsWith('/') && !value.startsWith('//') ? value : '/';
}
