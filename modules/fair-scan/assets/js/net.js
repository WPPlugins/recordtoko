/**
 * fetch() with a time limit. A fair hall often has a connection that is
 * "there" but stalls; without a limit the app waits for the browser's own
 * timeout (a minute or more) with no feedback. A timeout rejects with
 * name 'TimeoutError', which the queue treats like being offline.
 */
export function fetchWithTimeout(url, opts = {}, ms = 10000, fetchImpl = (...a) => fetch(...a)) {
  const ctrl = new AbortController();
  let timedOut = false;
  const timer = setTimeout(() => {
    timedOut = true;
    ctrl.abort();
  }, ms);
  return Promise.resolve()
    .then(() => fetchImpl(url, { ...opts, signal: ctrl.signal }))
    .catch((e) => {
      if (timedOut) throw Object.assign(new Error(`timeout after ${ms} ms`), { name: 'TimeoutError' });
      throw e;
    })
    .finally(() => clearTimeout(timer));
}

/**
 * What was fetched ahead of the tap that needs it (the sticker PDF, for the
 * share sheet), by key. Good for maxAgeMs (0.7.7): after that it is as if it
 * was never fetched, as a PDF kept all day prints the prices of that morning.
 */
export function fetchedAhead(maxAgeMs, now = () => Date.now()) {
  const kept = new Map(); // key -> { blob, promise, at }
  const fresh = (key) => {
    const entry = kept.get(key);
    const age = entry ? now() - entry.at : -1;
    return age >= 0 && age < maxAgeMs ? entry : null;
  };
  return {
    has: (key) => fresh(key) !== null,
    put(key, promise) {
      const entry = { blob: null, promise: null, at: now() };
      entry.promise = promise.then((blob) => (entry.blob = blob));
      entry.promise.catch(() => {
        if (kept.get(key) === entry) kept.delete(key); // not a newer one
      });
      kept.set(key, entry);
    },
    /** The entry, once: { promise, blob (null while it is on its way) }; null when there is none. */
    take(key) {
      const entry = fresh(key);
      kept.delete(key);
      return entry;
    },
    drop(which) {
      for (const key of [...kept.keys()]) if (which(key)) kept.delete(key);
    },
  };
}
