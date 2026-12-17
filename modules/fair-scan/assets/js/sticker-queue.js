/**
 * The sticker queue and print jobs of the Stickers tab (0.7.6), as plain
 * data, so it can be tested without a browser.
 *
 * Queue: the records ticked to print, kept in the order they were ticked
 * (shown and printed in queueOrder() since 0.7.9), each
 * with its number of stickers and a snapshot, so the queue can show a record
 * that is not in the current list. Ticks stay through new searches and
 * filters, and the queue is kept in localStorage (one per shop) until it is
 * emptied on purpose: never by itself after a print, a paper jam must not
 * lose it.
 *
 * Print order (0.7.9): every print job puts the record listed last first,
 * as the list shows it (printOrder(), queueOrder()). The printer lays each
 * sticker under the one before, so the first one printed ends on top of the
 * pile, like the record added last lies on top of the stack of records
 * (0.7.6 to 0.7.8 printed the oldest first, which put it the wrong way round). The
 * queue shows and prints in that order too, however its records were
 * ticked. A print job saved before 0.7.9 keeps its order: done 0 only says
 * nothing was confirmed, a portion may have come out already, and its
 * numbers must stay right for that; a new job prints newest first.
 *
 * Print job: one numbered line per sticker (copies of a record next to each
 * other), sent to the printer as one PDF per portion of at most 200, one
 * page per sticker (RTFS_Rest::pdf_rows() with repeats). done is the last
 * number confirmed to have come out right; after the paper or ink ran out,
 * printing goes on from done + 1, or from any number tapped.
 */

/** At most this many stickers per PDF (RTFS_Rest::MAX_STICKER). */
export const MAX_PER_PDF = 200;
/** At most this many stickers for one record. */
export const MAX_COUNT = 99;

const SNAP_FIELDS = ['id', 'code', 'artist', 'title', 'name', 'catno', 'label', 'formats', 'grade', 'location', 'stock', 'manage_stock', 'image', 'shop_price', 'discogs_price', 'sticker_price_from', 'sticker_printed', 'listed'];

/** The localStorage key for one shop: two shops used on one phone never mix. */
export function storageKey(kind, site) {
  return `rtfs-${kind}:${site}`;
}

/** What the queue and a print job keep about a record: enough to show it and count its copies. */
export function snapshot(s) {
  if (!s) return null;
  const out = {};
  for (const k of SNAP_FIELDS) if (s[k] !== undefined) out[k] = s[k];
  return out;
}

const positiveId = (id) => Number.isInteger(id) && id > 0;
const LENGTH = /^\d{2}(\.\d)?$/; // a sticker length as the PDF says it: "26.0" (0.8.2)
const isObject = (v) => v !== null && typeof v === 'object' && !Array.isArray(v);

/** A whole number from min to MAX_COUNT. */
export function clampCount(n, min = 0) {
  const v = Math.trunc(Number(n));
  if (!Number.isFinite(v)) return min;
  return Math.min(MAX_COUNT, Math.max(min, v));
}

/** Stickers for a record: 'all' = every copy in stock (at least 1), 'one' = 1. */
export function copiesOf(snap, rule) {
  if (rule !== 'all' || !snap || !snap.manage_stock) return 1;
  return clampCount(snap.stock, 1);
}

export function inQueue(queue, id) {
  return queue.some((e) => e.id === id);
}

/** The record at the end of the queue, unless it is in already. */
export function addToQueue(queue, snap, count = 1) {
  if (!snap || !positiveId(snap.id) || inQueue(queue, snap.id)) return queue;
  return [...queue, { id: snap.id, count: clampCount(count, 1), snap }];
}

/** When a record went up (its listed, from the server), in ms; 0 when that is not known. */
function listedAt(s) {
  return (s && Date.parse(s.listed || '')) || 0;
}

/** The record listed last first, the same moment the highest id first, not known at the end (StickerSince::newest()). */
function newestFirst(a, b) {
  return listedAt(b) - listedAt(a) || b.id - a.id;
}

/**
 * Records in the order their stickers print, as the list shows them: the one listed last first, the
 * same moment the highest id first, one whose moment is not known at the end (StickerSince::newest(),
 * 0.7.9; 0.7.7 printed the oldest first).
 */
export function printOrder(items) {
  return [...items].sort(newestFirst);
}

/**
 * The queue in the order it shows and prints (0.7.9): the record listed last first, however the
 * records were ticked, the same as printOrder(). A record whose snapshot has no moment (kept on the
 * phone from before 0.7.9) comes after the rest, the highest id first, until the Stickers list or
 * Search shows it again and refreshes it (refreshSnaps()).
 */
export function queueOrder(queue) {
  return [...queue].sort((a, b) => newestFirst({ ...a.snap, id: a.id }, { ...b.snap, id: b.id }));
}

/** Several records at once ("Select all") into the queue, newest first; one that is in already keeps its count. The queue prints in queueOrder() anyway. */
export function addAllToQueue(queue, items) {
  return printOrder(items).reduce((q, s) => addToQueue(q, snapshot(s)), queue);
}

export function removeFromQueue(queue, id) {
  return queue.filter((e) => e.id !== id);
}

/** −/+ on a queued record: at least 1 (untick to leave it out). */
export function setQueueCount(queue, id, count) {
  return queue.map((e) => (e.id === id ? { ...e, count: clampCount(count, 1) } : e));
}

/** "Stickers per record: 1 | all copies" for the whole queue. */
export function setAllCounts(queue, rule) {
  return queue.map((e) => ({ ...e, count: copiesOf(e.snap, rule) }));
}

/**
 * Queued records found in a fresh list get its data (price, stock, location, listed); counts stay.
 * keep (Search, 0.7.9): only what the list says is renewed, the rest of the snapshot stays, as a
 * Search hit lacks fields the Stickers list sends (sticker_price_from).
 */
export function refreshSnaps(queue, items, { keep = false } = {}) {
  const fresh = new Map((items || []).filter((s) => s && positiveId(s.id)).map((s) => [s.id, s]));
  return queue.map((e) => {
    if (!fresh.has(e.id)) return e;
    const snap = snapshot(fresh.get(e.id));
    return { ...e, snap: keep ? { ...e.snap, ...snap } : snap };
  });
}

export function totalStickers(entries) {
  return entries.reduce((n, e) => n + Math.max(0, Number(e.count) || 0), 0);
}

function readJSON(storage, key) {
  try {
    const raw = storage ? storage.getItem(key) : null;
    return raw === null || raw === undefined ? null : JSON.parse(raw);
  } catch (e) {
    return null;
  }
}

/** Writes value; false when this browser does not keep it (private mode, full, blocked). */
export function saveJSON(storage, key, value) {
  try {
    if (!storage) return false;
    storage.setItem(key, JSON.stringify(value));
    return true;
  } catch (e) {
    return false;
  }
}

/** A setting kept with saveJSON (0.8.1): on only when true was kept; never set, broken or blocked is off. */
export function loadFlag(storage, key) {
  return readJSON(storage, key) === true;
}

/** The stored queue; whatever is not one gives an empty queue, broken entries are left out. */
export function loadQueue(storage, key) {
  const raw = readJSON(storage, key);
  if (!Array.isArray(raw)) return [];
  let queue = [];
  for (const e of raw) {
    if (!isObject(e) || !positiveId(e.id) || !isObject(e.snap)) continue;
    queue = addToQueue(queue, { ...e.snap, id: e.id }, e.count);
  }
  return queue;
}

/**
 * The stored print job, or null, in its own order: one saved before 0.7.9 too (from "Listed on
 * Discogs" the oldest first, from the queue in the order ticked).
 * Its numbers are what came out of the printer; done 0 does not say nothing did (Cancel at "Did 1–45
 * come out right?", or offline), so it is never put in another order.
 */
export function loadJob(storage, key) {
  const raw = readJSON(storage, key);
  if (!isObject(raw) || !Array.isArray(raw.ids) || !raw.ids.every(positiveId) || !isObject(raw.snaps)) return null;
  return {
    id: String(raw.id || ''),
    createdAt: Number(raw.createdAt) || 0,
    source: raw.source === 'since' ? 'since' : 'queue',
    ids: raw.ids,
    snaps: raw.snaps,
    done: Math.min(raw.ids.length, Math.max(0, Math.trunc(Number(raw.done)) || 0)),
    marked: Array.isArray(raw.marked) ? raw.marked.filter(positiveId) : [],
    ...(LENGTH.test(String(raw.length || '')) ? { length: raw.length, lengthNow: LENGTH.test(String(raw.lengthNow || '')) ? raw.lengthNow : raw.length } : {}),
  };
}

/**
 * A print job out of [{ id, count, snap }]: one line per sticker, in the
 * given order, copies of a record next to each other; 0 copies left out.
 */
export function createJob(entries, { now = Date.now(), source = 'queue', id } = {}) {
  const ids = [];
  const snaps = {};
  for (const e of entries) {
    const n = clampCount(e.count, 0);
    if (!positiveId(e.id) || n === 0) continue;
    for (let i = 0; i < n; i++) ids.push(e.id);
    snaps[String(e.id)] = e.snap || { id: e.id };
  }
  return { id: id || `${now}-${Math.random().toString(36).slice(2, 8)}`, createdAt: now, source, ids, snaps, done: 0, marked: [] };
}

/** The next PDF after the first `from` stickers: numbers start..end (1-based), at most MAX_PER_PDF. */
export function portion(job, from) {
  const total = job.ids.length;
  const first = Math.min(total, Math.max(0, Math.trunc(Number(from)) || 0));
  const end = Math.min(total, first + MAX_PER_PDF);
  return { start: first + 1, end, ids: job.ids.slice(first, end) };
}

/** Records every sticker of which is within numbers 1..k, in the order of the job. */
export function fullyPrinted(job, k) {
  const last = new Map();
  job.ids.forEach((id, i) => last.set(id, i + 1));
  return [...last.keys()].filter((id) => last.get(id) <= k);
}

/** What still has to be marked as printed on the server once 1..k came out right. */
export function toMark(job, k) {
  const marked = new Set(job.marked);
  return fullyPrinted(job, k).filter((id) => !marked.has(id));
}

/** 1..k came out right; marked: records the server has now marked as printed. */
export function withDone(job, k, marked = []) {
  const done = Math.min(job.ids.length, Math.max(0, Math.trunc(Number(k)) || 0));
  return { ...job, done, marked: [...new Set([...job.marked, ...marked])] };
}

/**
 * The sticker length a print job's PDF said (0.8.2): the first one stays in
 * length once a sticker of the job came out, the latest is lengthNow. A PDF
 * without one (an older server) changes nothing.
 */
export function withLength(job, len) {
  if (typeof len !== 'string' || !LENGTH.test(len)) return job;
  // While nothing of the job came out right (no sticker confirmed, none marked
  // as printed), no sticker of the old length exists: the new one is the first.
  const started = job.done > 0 || job.marked.length > 0;
  return { ...job, length: (started && job.length) || len, lengthNow: len };
}

/** The stickers of this job got longer or shorter since its first PDF: the sticker settings changed meanwhile. */
export function lengthChanged(job) {
  return !!(job.length && job.lengthNow && job.length !== job.lengthNow);
}

/**
 * Said once, as the PDF arrives: its length differs from the job's previous
 * PDF ({ from, to }), started or not, because the paper size has to follow
 * now. null for a job's first PDF, the same length, or none.
 */
export function lengthToast(before, job) {
  if (!before || !job.lengthNow || job.lengthNow === before) return null;
  return { from: before, to: job.lengthNow };
}

export function jobFinished(job) {
  return job.done >= job.ids.length;
}

/** The job without records that are gone: the numbers close up, done counts what stays of 1..done. */
export function dropRecords(job, gone) {
  const out = new Set(gone.map(Number));
  const ids = [];
  let done = 0;
  job.ids.forEach((id, i) => {
    if (out.has(id)) return;
    ids.push(id);
    if (i < job.done) done++;
  });
  const snaps = { ...job.snaps };
  for (const id of out) delete snaps[String(id)];
  return { ...job, ids, snaps, done, marked: job.marked.filter((id) => !out.has(id)) };
}

/** "Last hour" and "Today" (midnight on the phone) as a moment in ms; null for anything else. */
export function sinceStart(preset, now = Date.now()) {
  if (preset === 'hour') return now - 3600000;
  if (preset === 'today') {
    const d = new Date(now);
    return new Date(d.getFullYear(), d.getMonth(), d.getDate()).getTime();
  }
  return null;
}

/**
 * The Stickers list after a page of it failed to load. A since list is
 * printed as a whole ("Print all N"), so a part of it must not stay on
 * offer as all: it is emptied until it loads completely. A list to tick
 * is left as it was (its ticks are the queue, which is kept apart).
 */
export function afterLoadFailure(list) {
  if (!list.since) return list;
  return { ...list, items: [], total: 0, page: 0, next: null };
}

/**
 * The sticker button of a record in the Stickers list (wish 1c): "Has a
 * sticker" marks it as a confirmed print does; "No sticker after all"
 * takes that mark away, after a question (as on the card). printed: the
 * mark it gets; label: the text key; ask: whether to ask first.
 */
export function stickerMark(s) {
  const printed = !!(s && s.sticker_printed);
  return { printed: !printed, label: printed ? 'noStickerAfterAll' : 'hasSticker', ask: printed };
}

/**
 * A list to tick after a row's sticker button, in place (0.7.6), so the
 * pages loaded with "Load more" stay. printed: the record's new sticker
 * date, null for "No sticker after all"; either way the sticker carries
 * no other price than today's. A row the list's filter no longer takes
 * leaves it: "Only without a sticker" once it has one, "Only changed price"
 * either way. dropped: how many rows left since the last page, so the next
 * page starts where it should (nextPage()). A record that is not in the
 * list leaves it as it is.
 */
export function afterRowMark(list, id, printed) {
  if (!list.items.some((s) => s.id === id)) return list;
  if (list.changed || (list.missing && printed)) {
    const total = Math.max(0, list.total - 1);
    return { ...list, items: list.items.filter((s) => s.id !== id), total, dropped: (list.dropped || 0) + 1, changedCount: list.changed ? total : list.changedCount };
  }
  return { ...list, items: list.items.map((s) => (s.id === id ? markedRow(s, printed) : s)) };
}

/** A record with its new sticker date (null: none); a sticker then carries no other price than today's. */
export function markedRow(s, printed) {
  return { ...s, sticker_printed: printed, sticker_price_changed: false, sticker_price_printed: null };
}

/**
 * The page "Load more" asks for, in pages of perPage. Rows that left the
 * list in place moved the server's later records up, so it starts that
 * many records earlier; addPage() skips the ones already shown.
 */
export function nextPage(list, perPage = 100) {
  return Math.max(1, Math.floor((list.page * perPage - (list.dropped || 0)) / perPage) + 1);
}

/** The list with page `page` of the server's answer added; a record already in it is not added twice. */
export function addPage(list, page, body) {
  const have = new Set(list.items.map((s) => s.id));
  const next = Number.isInteger(body.next) ? body.next : null;
  return { ...list, page, items: [...list.items, ...body.items.filter((s) => !have.has(s.id))], total: body.total, dropped: 0, next };
}

/**
 * Whether the list goes on. The server names the record to go on after
 * (next, 0 after the last one; 0.7.7): counting alone would go wrong when a
 * new record came in on top since the first page.
 */
export function hasMore(list) {
  return Number.isInteger(list.next) ? list.next > 0 : list.items.length < list.total;
}

const pad = (n) => String(n).padStart(2, '0');

/** A date and time field's value ("2026-12-08T14:00"), in the phone's time, as ms; null when it is not one. */
export function parseLocalInput(value) {
  const m = /^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2})(?::(\d{2}))?$/.exec(String(value ?? ''));
  if (!m) return null;
  const [y, mo, d, h, i, s] = m.slice(1).map((v) => Number(v || 0));
  const date = new Date(y, mo - 1, d, h, i, s);
  if (date.getFullYear() !== y || date.getMonth() !== mo - 1 || date.getDate() !== d || date.getHours() !== h || date.getMinutes() !== i) return null;
  return date.getTime();
}

/** ms as a date and time field's value, in the phone's time. */
export function toLocalInput(ms) {
  const d = new Date(ms);
  return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}T${pad(d.getHours())}:${pad(d.getMinutes())}`;
}

export function chunk(list, size) {
  const out = [];
  for (let i = 0; i < list.length; i += size) out.push(list.slice(i, i + size));
  return out;
}
