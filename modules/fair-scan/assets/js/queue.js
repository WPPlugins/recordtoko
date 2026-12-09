/**
 * Offline-safe queue of fair sales and undos, with today's history.
 *
 * Every sell/undo goes through here, online or not. Items stay in the store
 * after they are processed (status done/failed) so the "Today" screen can show
 * them; pending() is what still has to reach the shop. The server dedupes by
 * scanId, so replaying an item whose answer got lost is harmless.
 *
 * Item: { id: 'sell:<scanId>' | 'undo:<scanId>', type, scanId, productId?, code?,
 *         saleId, seq, createdAt, status: 'pending'|'done'|'failed',
 *         result?, response?, summary?, attention? }
 * An undo carries the scanId of the sell it reverses. attention (0.7.6): a
 * sale the shop answered with "not sold" (already offline, made to order,
 * not found) while the record was handed over; it stays in sight until the
 * seller has seen it (acknowledge()).
 */

import { codeToId } from './scan-parse.js';

const NOT_SOLD = new Set(['already_offline', 'unmanaged', 'not_found']);
/** Answers the server can give; anything else in a 2xx is not ours (a host page, broken JSON). */
const KNOWN = {
  sell: new Set(['sell', 'duplicate', 'already_offline', 'unmanaged', 'not_found']),
  undo: new Set(['restore', 'nothing', 'not_found']),
};
/** Temporary refusals: try again later instead of failing for good. */
const RETRY_LATER = new Set([408, 425, 429]);
/** Passes a scan may fail with a 500 on its own before it shows as failed. */
const MAX_ATTEMPTS = 3;

/** In-memory store with the same interface as the IndexedDB adapter. */
export function memoryStore() {
  const map = new Map();
  return {
    async getAll() { return [...map.values()].map((v) => structuredClone(v)); },
    async put(item) { map.set(item.id, structuredClone(item)); },
    async delete(id) { map.delete(id); },
  };
}

const bySeq = (a, b) => a.seq - b.seq;

/**
 * What the shop gets for an item. A sale also says how many seconds ago it
 * was scanned (0.7.6), measured on this phone's clock at both ends, so a
 * wrong phone clock does not matter: a scan that waited for a connection is
 * booked in the mode (Fair or Shop) the shop was in at that moment.
 */
export function requestBody(item, now = Date.now()) {
  const body = { id: item.productId, scan_id: item.scanId };
  if (item.type !== 'sell') return body;
  if (item.code) body.code = item.code;
  if (Number.isFinite(item.createdAt)) body.scan_age = Math.max(0, Math.floor((now - item.createdAt) / 1000));
  return body;
}

export function createQueue(store, { now = () => Date.now() } = {}) {
  let running = null;
  let again = false;

  async function all() {
    return (await store.getAll()).sort(bySeq);
  }

  async function enqueue(input) {
    const id = `${input.type}:${input.scanId}`;
    const items = await all();
    const existing = items.find((i) => i.id === id);
    if (existing && existing.status !== 'failed') return existing;
    const seq = items.reduce((m, i) => Math.max(m, i.seq), 0) + 1;
    const item = {
      ...input,
      id,
      seq,
      createdAt: now(),
      status: 'pending',
      result: undefined,
      response: undefined,
    };
    await store.put(item);
    return item;
  }

  async function pending() {
    return (await all()).filter((i) => i.status === 'pending');
  }

  async function failed() {
    return (await all()).filter((i) => i.status === 'failed');
  }

  /**
   * Send pending items in order. 2xx with a known answer → done; 401/403 →
   * refresh the nonce once per replay and retry, else stop (needsLogin); 5xx,
   * 408/425/429, an unknown 2xx answer or a network error → stop, keep the
   * rest; any other 4xx → failed (kept for display, can be retried).
   */
  function replay(send, refreshNonce) {
    if (running) {
      // A scan queued while we finish: go round once more instead of
      // leaving it for the 30 s tick (review minor 20-11).
      again = true;
      return running;
    }
    running = (async () => {
      let res;
      const notSold = [];
      do {
        again = false;
        res = await run(send, refreshNonce);
        notSold.push(...res.notSold);
      } while (again && !res.stopped);
      return { ...res, notSold };
    })().finally(() => { running = null; });
    return running;
  }

  async function run(send, refreshNonce) {
    let refreshed = false;
    let processed = 0;
    // A 500 is WordPress failing on this one item: hold it (and whatever must
    // follow it: its undo, later scans of the same product) and go on with the
    // rest, so one stuck scan no longer holds up every scan behind it. After
    // MAX_ATTEMPTS passes it becomes "failed" with "Try again" (Fable check
    // 20-11). A 502/503/504, 408/425/429, no answer, or two 500s in a row is
    // the host as a whole: stop and count nothing, so an outage fails nothing.
    const held = new Set();
    const blocked = new Set();
    const suspects = [];
    let last500 = false;
    // Sales the shop did not book: the record was handed over all the same (0.7.6).
    const notSold = [];
    const stop = (needsLogin = false) => ({ processed, stopped: true, needsLogin, notSold });
    const sendable = async () => (await pending()).filter((i) => !held.has(i.id));
    // Loop until nothing is pending: scans queued while we send go out too.
    for (let batch = await sendable(); batch.length; batch = await sendable()) {
      for (const item of batch) {
        if (blocked.has(`s:${item.scanId}`) || (item.productId != null && blocked.has(`p:${item.productId}`))) {
          held.add(item.id);
          continue;
        }
        let res;
        for (;;) {
          try {
            res = await send(item);
          } catch (e) {
            return stop();
          }
          if (res.status !== 401 && res.status !== 403) break;
          if (refreshed) return stop(true);
          refreshed = true;
          let fresh = false;
          try { fresh = await refreshNonce(); } catch (e) { fresh = false; }
          if (!fresh) return stop(true);
        }
        if (!res.status || RETRY_LATER.has(res.status) || (res.status > 500)) return stop();
        if (res.status === 500) {
          if (last500) return stop(); // twice in a row: the host, not this item
          last500 = true;
          held.add(item.id);
          blocked.add(`s:${item.scanId}`);
          if (item.productId != null) blocked.add(`p:${item.productId}`);
          suspects.push({ item, res });
          continue;
        }
        last500 = false;
        const body = res.body && typeof res.body === 'object' ? res.body : {};
        const done = res.status >= 200 && res.status < 300;
        // A 2xx that is not one of our answers must not count as processed:
        // the record would stay online while the app says "sold".
        if (done && !(KNOWN[item.type] && KNOWN[item.type].has(body.result))) {
          return stop();
        }
        const stored = {
          ...item,
          status: done ? 'done' : 'failed',
          result: done ? body.result : undefined,
          response: { status: res.status, body },
          summary: body.summary || item.summary,
        };
        if (done && item.type === 'sell' && NOT_SOLD.has(body.result)) {
          stored.attention = true;
          notSold.push(stored);
        }
        await store.put(stored);
        processed++;
      }
    }
    for (const { item, res } of suspects) {
      const attempts = (item.attempts || 0) + 1;
      const failed = attempts >= MAX_ATTEMPTS;
      await store.put({
        ...item,
        attempts,
        status: failed ? 'failed' : 'pending',
        response: failed ? { status: res.status, body: res.body && typeof res.body === 'object' ? res.body : {} } : item.response,
      });
    }
    return { processed, stopped: false, needsLogin: false, notSold };
  }

  function undoable(sell, items) {
    if (sell.type !== 'sell' || sell.status === 'failed') return false;
    if (sell.status === 'done' && NOT_SOLD.has(sell.result)) return false;
    const undo = items.find((i) => i.id === `undo:${sell.scanId}`);
    return !undo || undo.status === 'failed';
  }

  async function undoOf(sell) {
    await enqueue({
      type: 'undo',
      scanId: sell.scanId,
      productId: sell.productId ?? sell.summary?.id ?? codeToId(sell.code),
      code: sell.code,
      saleId: sell.saleId,
      summary: sell.summary,
    });
  }

  /** Undo one record (by the scanId of its sell). */
  async function undoItem(scanId) {
    const items = await all();
    const sell = items.find((i) => i.id === `sell:${scanId}`);
    if (!sell || !undoable(sell, items)) return false;
    await undoOf(sell);
    return true;
  }

  /** Undo every record of one sale that is still sold (or on its way). */
  async function undoSale(saleId) {
    const items = await all();
    let n = 0;
    for (const sell of items.filter((i) => i.saleId === saleId && i.type === 'sell')) {
      if (undoable(sell, items)) {
        await undoOf(sell);
        n++;
      }
    }
    return n;
  }

  /** Put a failed item back in line (the user tapped "try again"). */
  async function retry(id) {
    const item = (await all()).find((i) => i.id === id);
    if (!item || item.status !== 'failed') return false;
    await store.put({ ...item, status: 'pending', attempts: 0, result: undefined, response: undefined });
    return true;
  }

  /** The seller has seen a sale the shop did not book (attention). */
  async function acknowledge(id) {
    const item = (await all()).find((i) => i.id === id);
    if (!item || !item.attention) return false;
    await store.put({ ...item, attention: false });
    return true;
  }

  /** Forget finished items older than maxAgeMs; pending ones, and ones not seen yet, always stay. */
  async function prune(maxAgeMs) {
    const cutoff = now() - maxAgeMs;
    for (const i of await all()) {
      if (i.status !== 'pending' && !i.attention && i.createdAt < cutoff) await store.delete(i.id);
    }
  }

  return { enqueue, all, pending, failed, replay, retry, undoItem, undoSale, acknowledge, prune };
}

/** How many sales the shop did not book that the seller has not seen yet. */
export function needsAttention(items) {
  return items.filter((i) => i.type === 'sell' && i.attention === true).length;
}

/** Sales ("koop"), newest first; items inside in scan order. */
export function groupBySale(items) {
  const groups = new Map();
  for (const i of [...items].sort(bySeq)) {
    if (!groups.has(i.saleId)) groups.set(i.saleId, { saleId: i.saleId, items: [], startedAt: i.createdAt });
    const g = groups.get(i.saleId);
    g.items.push(i);
    g.startedAt = Math.min(g.startedAt, i.createdAt);
  }
  return [...groups.values()].sort((a, b) => b.startedAt - a.startedAt);
}

const dayOf = (ms) => new Date(ms).toDateString();

/**
 * Customer numbers for today: saleId → 1, 2, 3 … in the order of each
 * sale's first scan. Derived from the scans themselves, so the scan screen
 * and "Today" always agree and nothing extra is stored.
 */
export function saleNumbers(items, now = Date.now()) {
  const today = dayOf(now);
  const nrs = new Map();
  groupBySale(items)
    .filter((g) => dayOf(g.startedAt) === today)
    .sort((a, b) => a.startedAt - b.startedAt)
    .forEach((g, i) => nrs.set(g.saleId, i + 1));
  return nrs;
}

/** The current customer's number: its place today, or the next one while nothing is scanned yet. */
export function currentSaleNumber(items, saleId, now = Date.now()) {
  const nrs = saleNumbers(items, now);
  return nrs.get(saleId) ?? nrs.size + 1;
}

/**
 * One row per sell with its state:
 * pending | sold | not_sold | failed | undo_pending | undone | undo_failed
 */
export function saleView(items) {
  const byId = new Map(items.map((i) => [i.id, i]));
  return [...items].sort(bySeq).filter((i) => i.type === 'sell').map((sell) => {
    const undo = byId.get(`undo:${sell.scanId}`);
    let state;
    if (undo && undo.status === 'pending') state = 'undo_pending';
    else if (undo && undo.status === 'done') state = 'undone';
    else if (sell.status === 'pending') state = 'pending';
    else if (sell.status === 'failed') state = 'failed';
    else if (NOT_SOLD.has(sell.result)) state = 'not_sold';
    else state = undo && undo.status === 'failed' ? 'undo_failed' : 'sold';
    return { sell, undo, state, attention: state === 'not_sold' && sell.attention === true };
  });
}
