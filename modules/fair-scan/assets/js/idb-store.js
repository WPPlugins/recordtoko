/**
 * Local storage for the app: the scan queue/history, a cache of product
 * summaries (so an offline scan can still show what it is) and small settings
 * such as the current sale. IndexedDB when available, memory otherwise
 * (private browsing): the app keeps working, it just forgets on reload.
 */

const DB_NAME = 'rtfs';
const DB_VERSION = 1;

function done(req) {
  return new Promise((resolve, reject) => {
    req.onsuccess = () => resolve(req.result);
    req.onerror = () => reject(req.error);
  });
}

function open() {
  return new Promise((resolve, reject) => {
    const req = indexedDB.open(DB_NAME, DB_VERSION);
    req.onupgradeneeded = () => {
      const db = req.result;
      if (!db.objectStoreNames.contains('queue')) db.createObjectStore('queue', { keyPath: 'id' });
      if (!db.objectStoreNames.contains('products')) db.createObjectStore('products', { keyPath: 'code' });
      if (!db.objectStoreNames.contains('meta')) db.createObjectStore('meta');
    };
    req.onsuccess = () => resolve(req.result);
    req.onerror = () => reject(req.error);
    req.onblocked = () => reject(new Error('IndexedDB blocked'));
  });
}

/**
 * iOS can drop the connection after the app was in the background
 * ("The database connection is closing", "Connection to Indexed Database
 * server lost"). Every action then failed and Sold/Undo silently did nothing
 * (Fable check 20-11).
 */
export function connectionGone(e) {
  const name = e && e.name;
  return name === 'InvalidStateError' || name === 'TransactionInactiveError' || name === 'UnknownError'
    || /connection.*(clos|lost)/i.test(String((e && e.message) || ''));
}

/** Run an action; if the connection is gone, reopen once and try again. */
export async function withReconnect(run, reopen) {
  try {
    return await run();
  } catch (e) {
    if (!connectionGone(e)) throw e;
    await reopen();
    return run();
  }
}

function idbOps(conn, name) {
  const once = async (mode, fn) => {
    const tx = (await conn.db()).transaction(name, mode);
    const result = await done(fn(tx.objectStore(name)));
    await new Promise((resolve, reject) => {
      tx.oncomplete = resolve;
      tx.onerror = () => reject(tx.error);
      tx.onabort = () => reject(tx.error);
    });
    return result;
  };
  const run = (mode, fn) => withReconnect(() => once(mode, fn), () => conn.reopen());
  return {
    getAll: () => run('readonly', (s) => s.getAll()),
    get: (key) => run('readonly', (s) => s.get(key)),
    put: (value, key) => run('readwrite', (s) => (key === undefined ? s.put(value) : s.put(value, key))),
    delete: (key) => run('readwrite', (s) => s.delete(key)),
  };
}

function memoryOps(keyPath) {
  const map = new Map();
  const clone = (v) => (v === undefined ? v : structuredClone(v));
  return {
    getAll: async () => [...map.values()].map(clone),
    get: async (key) => clone(map.get(key)),
    put: async (value, key) => { map.set(key === undefined ? value[keyPath] : key, clone(value)); },
    delete: async (key) => { map.delete(key); },
  };
}

/**
 * @returns {Promise<{persistent: boolean,
 *   queue: {getAll, put, delete},
 *   products: {get(code), put(summary)},
 *   meta: {get(key), set(key, value)}}>}
 */
export async function openStores() {
  let queue;
  let products;
  let meta;
  let persistent = false;
  try {
    if (!('indexedDB' in self)) throw new Error('no IndexedDB');
    let db = await open();
    const conn = {
      db: async () => db,
      reopen: async () => {
        try { db.close(); } catch (e) { /* already gone */ }
        db = await open();
      },
    };
    queue = idbOps(conn, 'queue');
    products = idbOps(conn, 'products');
    meta = idbOps(conn, 'meta');
    persistent = true;
  } catch (e) {
    queue = memoryOps('id');
    products = memoryOps('code');
    meta = memoryOps(null);
  }
  const quiet = (p) => p.catch(() => undefined);
  return {
    persistent,
    queue: { getAll: () => queue.getAll(), put: (item) => queue.put(item), delete: (id) => queue.delete(id) },
    products: {
      get: (code) => quiet(products.get(String(code).toUpperCase())),
      put: (summary) => (summary && summary.code ? quiet(products.put({ ...summary, cachedAt: Date.now() })) : Promise.resolve()),
    },
    meta: { get: (key) => quiet(meta.get(key)), set: (key, value) => quiet(meta.put(value, key)) },
  };
}
