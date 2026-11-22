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
