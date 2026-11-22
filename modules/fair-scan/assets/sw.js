/* Service worker for the Fair Scan app. RTFS_SW (cache name, scope, shell
 * URL, precache list) is prepended by the server, see RTFS_App::service_worker().
 * Shell: network first (fresh nonce and version), cached copy when offline.
 * Versioned assets: cache first. REST and admin-ajax: never cached. */
/* global RTFS_SW */

/** Only the app itself may become the offline shell, never a 200 page from the host (review minor 20-11). */
async function isApp(res) {
  if (!res.ok || res.type !== 'basic' || res.redirected) return false;
  try {
    return (await res.clone().text()).includes(RTFS_SW.marker || '<meta name="rtfs-app"');
  } catch (e) {
    return false;
  }
}

async function cacheShell(cache) {
  try {
    const res = await fetch(RTFS_SW.shell, { credentials: 'same-origin', redirect: 'manual', cache: 'no-store' });
    if (await isApp(res)) await cache.put(RTFS_SW.shell, res);
  } catch (e) {
    /* offline during install: the next online visit caches it */
  }
}

self.addEventListener('install', (event) => {
  event.waitUntil(
    (async () => {
      const cache = await caches.open(RTFS_SW.cache);
      // One file at a time: they are served by PHP, and a burst of parallel
      // requests can hit the host's process limit (review minor 20-11).
      for (const url of RTFS_SW.precache) await cache.add(url);
      await cacheShell(cache);
      await self.skipWaiting();
    })()
  );
});

self.addEventListener('activate', (event) => {
  event.waitUntil(
    (async () => {
      const cache = await caches.open(RTFS_SW.cache);
      for (const key of await caches.keys()) {
        if (!key.startsWith('rtfs-') || key === RTFS_SW.cache) continue;
        if (!(await cache.match(RTFS_SW.shell))) {
          const old = await (await caches.open(key)).match(RTFS_SW.shell);
          if (old) await cache.put(RTFS_SW.shell, old); // never be without a shell offline
        }
        await caches.delete(key);
      }
      await self.clients.claim();
    })()
  );
});

/**
 * Network first, but never stuck: a stalled connection (after timeoutMs), a
 * 5xx or a 429 from the host falls back to the cached shell. A login redirect
 * (opaqueredirect) passes through untouched and is never cached. With no
 * cached shell yet, wait for the network however slow it is.
 */
async function shell(request) {
  const cache = await caches.open(RTFS_SW.cache);
  const cached = await cache.match(RTFS_SW.shell);
  const network = fetch(request).then(async (res) => {
    if (await isApp(res)) await cache.put(RTFS_SW.shell, res.clone());
    return res;
  });
  if (!cached) {
    try {
      return await network;
    } catch (e) {
      return Response.error();
    }
  }
  network.catch(() => {}); // a late failure after the timeout must not surface
  const timeout = new Promise((resolve) => setTimeout(() => resolve(null), RTFS_SW.timeoutMs || 3000));
  try {
    const res = await Promise.race([network, timeout]);
    // 5xx and 429 (the host is busy) fall back to the saved app (Fable check 20-11).
    if (!res || res.status >= 500 || res.status === 429) return cached;
    return res;
  } catch (e) {
    return cached;
  }
}

self.addEventListener('fetch', (event) => {
  const req = event.request;
  if (req.method !== 'GET') return;
  const url = new URL(req.url);
  if (url.origin !== self.location.origin) return;
  if (req.mode === 'navigate' && url.pathname === RTFS_SW.scope) {
    event.respondWith(shell(req));
    return;
  }
  if (RTFS_SW.precache.includes(url.pathname)) {
    event.respondWith(caches.match(url.pathname).then((hit) => hit || fetch(req)));
  }
});
