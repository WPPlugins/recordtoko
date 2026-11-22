/* Served at the old /beursscan/sw.js after the app moved to /scanner/ (0.1.8).
 * Phones that installed the app at the old address get this worker on their
 * next update check: it takes over at once and unregisters itself. Caches are
 * left alone; the new worker at /scanner/ removes old "rtfs-" caches. No fetch
 * handler: every request goes to the network, which redirects to /scanner/. */
self.addEventListener('install', () => self.skipWaiting());
self.addEventListener('activate', (event) => {
  event.waitUntil(self.registration.unregister());
});
