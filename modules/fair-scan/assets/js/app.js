/**
 * Fair Scan app. Settings and translated texts arrive from the server in
 * window.RTFS (see assets/app.html.php). Everything that changes stock goes
 * through the queue, online or not; the server dedupes by scan id.
 */
import { parseScan, codeToId } from './scan-parse.js';
import { createQueue, groupBySale, saleView, saleNumbers, currentSaleNumber } from './queue.js';
import { openStores } from './idb-store.js';
import { createScanner } from './scanner.js';
import { fetchWithTimeout } from './net.js';

const C = window.RTFS;
const S = C.i18n || {};
const MAX_STICKERS = 200;
const KEEP_MS = 7 * 86400000;
const SAME_CODE_MS = 3000;
const API_TIMEOUT_MS = 10000;
const PDF_TIMEOUT_MS = 60000;

let nonce = C.nonce;
let stores;
let queue;
let scanner;
let sale = null;
let view = 'scan';
let sheetOpen = false;
let lastCode = '';
let lastCodeAt = 0;
let loggedOut = false;
let toastTimer = 0;

// ---------------------------------------------------------------- helpers

function t(key, ...args) {
  let i = 0;
  return String(S[key] ?? key).replace(/%(?:(\d+)\$)?([sd])/g, (m, pos) => {
    const v = pos ? args[Number(pos) - 1] : args[i++];
    return v === undefined || v === null ? '' : String(v);
  });
}

function h(tag, props, ...kids) {
  const el = document.createElement(tag);
  for (const [k, v] of Object.entries(props || {})) {
    if (v === null || v === undefined || v === false) continue;
    if (k === 'class') el.className = v;
    else if (k.startsWith('on')) el.addEventListener(k.slice(2), v);
    else el.setAttribute(k, v === true ? '' : String(v));
  }
  for (const kid of kids.flat()) {
    if (kid === null || kid === undefined || kid === false || kid === '') continue;
    el.append(kid instanceof Node ? kid : document.createTextNode(String(kid)));
  }
  return el;
}

const $ = (sel) => document.querySelector(sel);

function uuid() {
  if (self.crypto && crypto.randomUUID) return crypto.randomUUID();
  const b = crypto.getRandomValues(new Uint8Array(16));
  b[6] = (b[6] & 0x0f) | 0x40;
  b[8] = (b[8] & 0x3f) | 0x80;
  const x = [...b].map((v) => v.toString(16).padStart(2, '0')).join('');
  return `${x.slice(0, 8)}-${x.slice(8, 12)}-${x.slice(12, 16)}-${x.slice(16, 20)}-${x.slice(20)}`;
}

function sameDay(a, b) {
  return new Date(a).toDateString() === new Date(b).toDateString();
}

function clock(ms) {
  try {
    return new Date(ms).toLocaleTimeString(String(C.locale || 'en').replace('_', '-'), { hour: '2-digit', minute: '2-digit' });
  } catch (e) {
    return new Date(ms).toTimeString().slice(0, 5);
  }
}

function recordsText(n) {
  return t(n === 1 ? 'recordOne' : 'recordMany', n);
}

function displayName(s, fallback) {
  if (!s) return fallback;
  return s.artist ? `${s.artist} – ${s.title}` : s.title || s.name || fallback;
}

/** A sleeve thumbnail, or an empty square of the same size so rows line up. */
function thumb(src) {
  if (!src) return h('span', { class: 'thumb thumb-empty', 'aria-hidden': 'true' });
  const img = h('img', { class: 'thumb', src, alt: '', loading: 'lazy', decoding: 'async' });
  img.addEventListener('error', () => img.replaceWith(h('span', { class: 'thumb thumb-empty', 'aria-hidden': 'true' })));
  return img;
}

/** What the queue keeps about a product: enough to show it, nothing more. */
function slim(s) {
  if (!s) return null;
  const { id, code, artist, title, name, catno, on_discogs: onDiscogs, kind, image } = s;
  return { id, code, artist, title, name, catno, on_discogs: onDiscogs, kind, image };
}

function toast(main, tone = 'info', sub = '') {
  const el = $('#toast');
  el.className = `toast toast-${tone}`;
  el.replaceChildren(main, sub ? h('small', null, sub) : '');
  el.hidden = false;
  clearTimeout(toastTimer);
  // Good news is short; a warning stays longer. Either way it sits at the top
  // and a tap closes it, so it never blocks the next scan or button.
  toastTimer = setTimeout(() => { el.hidden = true; }, tone === 'bad' || tone === 'warn' ? 6000 : 2500);
}

// -------------------------------------------------------------------- API

function apiUrl(path, params = {}) {
  const u = new URL(C.restRoot + 'rtfs/v1/' + path, location.href);
  for (const [k, v] of Object.entries(params)) u.searchParams.set(k, String(v));
  return u.toString();
}

/** One request; throws on network failure, resolves {status, body} otherwise. */
async function api(method, path, { params, body } = {}) {
  const headers = { 'X-WP-Nonce': nonce, Accept: 'application/json' };
  if (body !== undefined) headers['Content-Type'] = 'application/json';
  const res = await fetchWithTimeout(apiUrl(path, params), {
    method,
    credentials: 'same-origin',
    cache: 'no-store',
    headers,
    body: body === undefined ? undefined : JSON.stringify(body),
  }, API_TIMEOUT_MS);
  let data = null;
  try {
    data = await res.json();
  } catch (e) {
    data = null;
  }
  return { status: res.status, body: data };
}

async function refreshNonce() {
  try {
    const res = await fetchWithTimeout(`${C.ajaxUrl}?action=rtfs_nonce`, { credentials: 'same-origin', cache: 'no-store' }, API_TIMEOUT_MS);
    if (!res.ok) return false;
    const data = await res.json();
    if (data && data.nonce) {
      nonce = data.nonce;
      return true;
    }
  } catch (e) {
    /* offline or logged out */
  }
  return false;
}

/** api() with one nonce refresh on 401/403; shows the log-in banner if that fails. */
async function apiAuth(method, path, opts) {
  let res = await api(method, path, opts);
  if ((res.status === 401 || res.status === 403) && (await refreshNonce())) {
    res = await api(method, path, opts);
  }
  if (res.status === 401 || res.status === 403) setLoggedOut(true);
  return res;
}

function send(item) {
  const body = { id: item.productId, scan_id: item.scanId };
  if (item.type === 'sell' && item.code) body.code = item.code;
  return api('POST', item.type === 'sell' ? 'sell' : 'undo', { body });
}

async function sync() {
  const res = await queue.replay(send, refreshNonce);
  if (res.needsLogin) setLoggedOut(true);
  else if (!res.stopped) setLoggedOut(false);
  await refreshCounts();
  if (view === 'today') await renderToday();
  return res;
}

// ---------------------------------------------------------------- banners

function setLoggedOut(value) {
  if (loggedOut === value) return;
  loggedOut = value;
  renderBanner();
}

function renderBanner() {
  const parts = [];
  if (loggedOut) {
    parts.push(h('p', null, t('loggedOut'), ' ', h('a', { href: C.loginUrl }, t('logIn'))));
  }
  // A scan must never silently miss Discogs (waterdicht 20-11).
  const rtk = C.rtk || { reason: C.recordToko ? null : 'inactive', deletes: false };
  if (rtk.reason === 'inactive') parts.push(h('p', null, t('noRecordToko')));
  if (rtk.reason === 'practice') parts.push(h('p', null, t('rtkPractice')));
  if (rtk.reason === 'push_off') parts.push(h('p', null, t('rtkPushOff')));
  if (rtk.reason === 'no_token') parts.push(h('p', null, t('rtkNoToken')));
  if (rtk.deletes) parts.push(h('p', null, t('rtkDeletes')));
  if (stores && stores.persistent === false) parts.push(h('p', null, t('noStorage')));
  if (C.orderMode) parts.push(h('p', null, t('orderMode')));
  const el = $('#banner');
  el.replaceChildren(...parts);
  el.hidden = parts.length === 0;
}

function renderNet() {
  $('#net').hidden = navigator.onLine;
}

async function refreshCounts() {
  const items = await queue.all();
  const pending = items.filter((i) => i.status === 'pending').length;
  const pill = $('#pending');
  pill.hidden = pending === 0;
  pill.textContent = t('pendingBanner', pending);
  const failed = items.filter((i) => i.status === 'failed').length;
  const bad = $('#failed');
  bad.hidden = failed === 0;
  bad.textContent = t('failedBanner', failed);
  const own = items.filter((i) => i.saleId === sale.id);
  const n = saleView(own).filter((r) => r.state === 'sold' || r.state === 'pending' || r.state === 'undo_failed').length;
  $('#sale-count').replaceChildren(
    h('strong', null, t('customerNr', currentSaleNumber(items, sale.id))),
    h('span', { class: 'muted' }, ` · ${n ? recordsText(n) : t('saleEmpty')}`)
  );
  // A customer without any scan cannot be skipped: the grey button also says
  // "you are on a new customer".
  $('#next-customer').disabled = own.length === 0;
}

/** NL/EN button: saved for this user on the server, then the app reloads in that language. */
async function setLocale(locale) {
  if (!locale || locale === C.locale) return;
  if (!navigator.onLine) {
    toast(t('needOnline'), 'warn');
    return;
  }
  try {
    const res = await apiAuth('POST', 'locale', { body: { locale } });
    if (res.status !== 200) throw new Error(String(res.status));
    location.reload();
  } catch (e) {
    toast(t('error'), 'bad');
  }
}

async function nextCustomer() {
  if ($('#next-customer').disabled) return;
  await newSale();
  await refreshCounts();
  toast(t('newCustomer', currentSaleNumber(await queue.all(), sale.id)), 'good');
  const bar = $('.sale-bar');
  bar.classList.remove('flash');
  void bar.offsetWidth; // restart the animation
  bar.classList.add('flash');
}

// ------------------------------------------------------------------ sales

async function newSale() {
  sale = { id: uuid(), startedAt: Date.now() };
  await stores.meta.set('sale', sale);
}

async function loadSale() {
  const saved = await stores.meta.get('sale');
  if (saved && saved.id && sameDay(saved.startedAt, Date.now())) sale = saved;
  else await newSale();
}

// ------------------------------------------------------------------- views

function setView(name) {
  view = name;
  document.body.dataset.view = name; // the scan view lays the camera under the glass controls
  for (const v of ['scan', 'today', 'search', 'stickers']) $(`#view-${v}`).hidden = v !== name;
  for (const tab of document.querySelectorAll('.tab')) tab.setAttribute('aria-selected', String(tab.dataset.view === name));
  if (name === 'scan') startCamera();
  else stopCamera();
  if (name === 'today') renderToday();
  if (name === 'search') setTimeout(() => $('#search-q').focus(), 50);
  if (name === 'stickers' && !stickers.loaded) loadStickers(true);
}

// ------------------------------------------------------------------ camera

async function startCamera() {
  if (view !== 'scan' || document.hidden || sheetOpen) return;
  if (scanner.running) {
    scanner.resume();
    return;
  }
  try {
    await scanner.start();
    $('#start-camera').hidden = true;
    $('#camera-msg').textContent = t('aim');
  } catch (e) {
    $('#start-camera').hidden = false;
    $('#camera-msg').textContent = cameraError(e);
  }
}

/** Say what to do: the site's own policy, a browser refusal, or the raw error. */
function cameraError(e) {
  if (e && e.name === 'NotAllowedError') {
    const policy = document.permissionsPolicy || document.featurePolicy;
    if (policy && typeof policy.allowsFeature === 'function' && !policy.allowsFeature('camera')) return t('cameraBySite');
    return t('cameraDenied');
  }
  return t('noCamera', (e && (e.message || e.name)) || String(e));
}

function stopCamera() {
  if (scanner && scanner.running) scanner.stop();
}

async function onScan(text) {
  if (sheetOpen) return;
  const now = Date.now();
  if (text === lastCode && now - lastCodeAt < SAME_CODE_MS) return;
  lastCode = text;
  lastCodeAt = now;
  const parsed = parseScan(text, C.homeUrl);
  if (parsed.error) {
    toast(t('foreign'), 'bad');
    return;
  }
  scanner.pause();
  await openProduct(parsed.code);
}

// ------------------------------------------------------------ confirm card

async function openProduct(code) {
  let summary = null;
  let offline = false;
  try {
    const res = await apiAuth('GET', `product/${encodeURIComponent(code)}`);
    if (res.status === 200 && res.body) {
      summary = res.body;
      stores.products.put(summary);
    } else if (res.status === 404) {
      toast(t('notFound'), 'bad');
      resumeScanning();
      return;
    } else if (res.status === 401 || res.status === 403) {
      offline = true; // logged out: the sale is queued until the user logs in again
      summary = await stores.products.get(code);
    } else {
      toast(t('error'), 'bad');
      resumeScanning();
      return;
    }
  } catch (e) {
    offline = true;
    summary = await stores.products.get(code);
  }
  showCard(code, summary || null, offline, false);
}

function showCard(code, s, offline, fromSearch) {
  const body = [];
  if (s && s.image) {
    const img = h('img', { class: 'card-img', src: s.image, alt: '' });
    img.addEventListener('error', () => img.remove());
    body.push(img);
  }
  if (s) {
    if (s.artist) body.push(h('p', { class: 'card-artist' }, s.artist));
    body.push(h('h2', { class: 'card-title', id: 'sheet-title' }, s.title || s.name));
    const badges = [];
    if (s.on_discogs === false) badges.push(h('span', { class: 'badge badge-shop' }, t('shopOnly')));
    if (s.kind === 'joblot') badges.push(h('span', { class: 'badge' }, t('jobLot')));
    if (badges.length) body.push(h('div', { class: 'badges' }, badges));
    const facts = [];
    const fact = (label, value) => value && facts.push(h('dt', null, label), h('dd', null, value));
    fact(t('catno'), s.catno);
    fact(t('media'), s.media_condition);
    fact(t('sleeve'), s.sleeve_condition);
    if (s.manage_stock && s.stock !== null && s.stock !== undefined) facts.push(h('dt', null, ''), h('dd', null, t('inStock', s.stock)));
    if (facts.length) body.push(h('dl', { class: 'facts' }, facts));
  } else {
    body.push(h('h2', { class: 'card-title', id: 'sheet-title' }, t('codeOnly', code)));
  }
  if (offline) body.push(h('p', { class: 'note note-info' }, t('offlineCard')));

  const actions = [];
  const close = h('button', { class: 'btn', type: 'button', onclick: closeSheet }, t('cancel'));
  if (!offline && s && !s.manage_stock) {
    body.push(h('p', { class: 'note note-warn' }, t('resUnmanaged')));
  } else if (!offline && s && !(s.stock > 0)) {
    body.push(h('p', { class: 'note note-warn' }, t('resAlready')));
  } else {
    // One scan id per card: a double tap sends the same id twice, which the
    // queue and the server count once. The button also goes off at once.
    const scanId = uuid();
    actions.push(
      h('button', {
        class: 'btn btn-primary btn-huge',
        type: 'button',
        onclick: (e) => {
          e.currentTarget.disabled = true;
          sell(code, s, scanId);
        },
      }, t('sold'))
    );
  }
  if (fromSearch && s && !offline) {
    prefetchPdf([s.id]); // ready before the tap, so iOS opens its print sheet at once
    // Discogs price chosen but unknown for this record: say so, as the Stickers list does.
    if (s.sticker_price_fallback) body.push(h('p', { class: 'note note-info' }, t('shopPriceUsed')));
    actions.push(h('button', { class: 'btn', type: 'button', onclick: () => printStickers([s.id]) }, t('printSticker')));
  }
  actions.push(close);
  body.push(h('div', { class: 'actions' }, actions));
  openSheet(body);
}

function openSheet(nodes) {
  sheetOpen = true;
  $('#sheet-body').replaceChildren(...nodes);
  $('#sheet').hidden = false;
}

function closeSheet() {
  sheetOpen = false;
  lastCodeAt = Date.now(); // the sleeve is usually still in front of the camera
  $('#sheet').hidden = true;
  $('#sheet-body').replaceChildren();
  resumeScanning();
}

function resumeScanning() {
  if (view === 'scan' && !sheetOpen) startCamera();
}

/** A storage failure must never pass silently (Fable check 20-11): say so and how to fix it. */
function storageFailed(e) {
  toast(t('storageLost'), 'bad', String((e && (e.message || e.name)) || e));
}

async function sell(code, s, scanId) {
  let item;
  try {
    item = await queue.enqueue({
      type: 'sell',
      scanId,
      code,
      productId: (s && s.id) || codeToId(code),
      saleId: sale.id,
      summary: slim(s),
    });
  } catch (e) {
    closeSheet();
    storageFailed(e);
    return;
  }
  closeSheet();
  await sync();
  const fresh = (await queue.all()).find((i) => i.id === item.id) || item;
  showSellResult(fresh);
  if (view === 'search') doSearch($('#search-q').value); // show the new stock
}

function showSellResult(item) {
  if (item.status === 'pending') {
    toast(loggedOut ? t('loggedOut') : t('resQueued'), 'info');
    return;
  }
  if (item.status === 'failed') {
    toast(t('resFailed'), 'bad', displayName(item.summary, item.code));
    return;
  }
  const body = (item.response && item.response.body) || {};
  const name = displayName(body.summary || item.summary, item.code);
  switch (item.result) {
    case 'sell':
      toast(body.stock > 0 ? `${t('resSold')} — ${t('resLeft', body.stock)}` : t('resSold'), 'good', name);
      break;
    case 'already_offline':
      toast(t('resAlready'), 'warn', name);
      break;
    case 'duplicate':
      toast(t('resDuplicate'), 'info', name);
      break;
    case 'unmanaged':
      toast(t('resUnmanaged'), 'warn', name);
      break;
    case 'not_found':
      toast(t('notFound'), 'bad', item.code);
      break;
    default:
      toast(t('error'), 'bad', name);
  }
}

// ------------------------------------------------------------------- today

function stateText(r) {
  switch (r.state) {
    case 'pending':
      return t('stPending');
    case 'sold': {
      const stock = r.sell.response && r.sell.response.body ? r.sell.response.body.stock : null;
      return stock > 0 ? `${t('stSold')} · ${t('resLeft', stock)}` : t('stSold');
    }
    case 'not_sold':
      return `${t('stNotSold')} · ${r.sell.result === 'unmanaged' ? t('resUnmanaged') : r.sell.result === 'not_found' ? t('notFound') : t('resAlready')}`;
    case 'failed':
      return t('stFailed');
    case 'undo_pending':
      return t('stUndoPending');
    case 'undone':
      return r.undo.result === 'nothing' ? `${t('stUndone')} · ${t('resNothing')}` : t('stUndone');
    case 'undo_failed':
      return t('stUndoFailed');
    default:
      return '';
  }
}

const UNDOABLE = new Set(['sold', 'pending', 'undo_failed']);

async function renderToday() {
  // Today's scans, plus older ones that still wait or failed: those must stay in sight.
  const all = await queue.all();
  const openSales = new Set(all.filter((i) => i.status === 'pending' || i.status === 'failed').map((i) => i.saleId));
  const items = all.filter((i) => sameDay(i.createdAt, Date.now()) || openSales.has(i.saleId));
  const list = $('#today-list');
  const sections = [];
  const nrs = saleNumbers(all);
  for (const g of groupBySale(items)) {
    const rows = saleView(g.items);
    if (!rows.length) continue;
    const open = rows.filter((r) => UNDOABLE.has(r.state)).length;
    const head = h(
      'div',
      { class: 'sale-head' },
      h('strong', null, nrs.has(g.saleId) ? t('saleNrAt', nrs.get(g.saleId), clock(g.startedAt)) : t('saleAt', clock(g.startedAt))),
      h('span', { class: 'muted' }, recordsText(rows.length)),
      open ? h('button', { class: 'btn btn-small', type: 'button', onclick: () => undoSale(g.saleId, open) }, t('undoSale')) : null
    );
    const ul = h('ul', { class: 'list' });
    for (const r of rows) {
      const undoBody = (r.undo && r.undo.response && r.undo.response.body) || {};
      const hints = [];
      if (r.state === 'undone' && undoBody.hint === 'raise_discogs_qty') hints.push(t('raiseDiscogs'));
      if (r.state === 'undone' && undoBody.message) hints.push(undoBody.message);
      ul.append(
        h(
          'li',
          { class: `row state-${r.state}` },
          thumb(r.sell.summary && r.sell.summary.image),
          h(
            'div',
            { class: 'row-main' },
            h('div', { class: 'row-title' }, displayName(r.sell.summary, t('codeOnly', r.sell.code || r.sell.productId))),
            h('div', { class: 'row-sub' }, `${clock(r.sell.createdAt)} · ${stateText(r)}`),
            hints.map((x) => h('div', { class: 'row-hint' }, x))
          ),
          r.state === 'failed' || r.state === 'undo_failed'
            ? h('button', { class: 'btn btn-small', type: 'button', onclick: () => retryItem(r.state === 'failed' ? r.sell.id : r.undo.id) }, t('retry'))
            : null,
          UNDOABLE.has(r.state) ? h('button', { class: 'btn btn-small', type: 'button', onclick: () => undoOne(r.sell.scanId) }, t('undo')) : null
        )
      );
    }
    sections.push(h('section', { class: 'sale' }, head, ul));
  }
  list.replaceChildren(...(sections.length ? sections : [h('p', { class: 'empty' }, t('todayEmpty'))]));
}

async function retryItem(id) {
  if (!(await queue.retry(id))) return;
  await sync();
  const item = (await queue.all()).find((i) => i.id === id);
  if (item && item.type === 'sell') showSellResult(item);
  else if (item) showUndoResult([item]);
}

async function undoOne(scanId) {
  if (!window.confirm(t('undoAsk'))) return;
  try {
    if (!(await queue.undoItem(scanId))) return;
  } catch (e) {
    storageFailed(e);
    return;
  }
  await sync();
  const undo = (await queue.all()).find((i) => i.id === `undo:${scanId}`);
  showUndoResult(undo ? [undo] : []);
}

async function undoSale(saleId, open) {
  if (!window.confirm(t('undoSaleAsk', open))) return;
  let before;
  try {
    before = new Set((await queue.all()).map((i) => i.id));
    await queue.undoSale(saleId);
  } catch (e) {
    storageFailed(e);
    return;
  }
  await sync();
  showUndoResult((await queue.all()).filter((i) => i.type === 'undo' && i.saleId === saleId && !before.has(i.id)));
}

function showUndoResult(undos) {
  if (!undos.length) return;
  if (undos.some((u) => u.status === 'pending')) {
    toast(t('resQueued'), 'info');
    return;
  }
  if (undos.some((u) => u.status === 'failed')) {
    toast(t('stUndoFailed'), 'bad');
    return;
  }
  const notes = [];
  for (const u of undos) {
    const b = (u.response && u.response.body) || {};
    if (b.hint === 'raise_discogs_qty') notes.push(t('raiseDiscogs'));
    if (b.message) notes.push(b.message);
  }
  const restored = undos.filter((u) => u.result === 'restore').length;
  toast(restored ? `${t('resRestored')} (${restored})` : t('resNothing'), notes.length ? 'warn' : 'good', [...new Set(notes)].join(' '));
}

// ------------------------------------------------------------------ search

let searchTimer = 0;
let searchSeq = 0;

function productRow(s, onclick) {
  const sub = [s.catno, (s.formats || []).join(', '), s.manage_stock ? t('inStock', s.stock) : t('resUnmanaged')].filter(Boolean).join(' · ');
  return h(
    'li',
    null,
    h(
      'button',
      { class: 'row', type: 'button', onclick },
      thumb(s.image),
      h('div', { class: 'row-main' }, h('div', { class: 'row-title' }, displayName(s, s.code)), h('div', { class: 'row-sub' }, sub)),
      h('span', { class: 'chevron', 'aria-hidden': 'true' })
    )
  );
}

async function doSearch(q) {
  const msg = $('#search-msg');
  const ul = $('#search-results');
  q = q.trim();
  // Counted before the early return: an emptied field (the ×) must also beat a search still on its way.
  const mine = ++searchSeq;
  if (q.length < 2) {
    msg.textContent = q ? t('searchMin') : '';
    ul.replaceChildren();
    return;
  }
  try {
    const res = await apiAuth('GET', 'search', { params: { q } });
    if (mine !== searchSeq) return;
    if (res.status !== 200 || !Array.isArray(res.body)) {
      msg.textContent = t('error');
      return;
    }
    msg.textContent = res.body.length ? '' : t('noResults');
    ul.replaceChildren(
      ...res.body.map((s) => {
        stores.products.put(s);
        return productRow(s, () => showCard(s.code, s, false, true));
      })
    );
  } catch (e) {
    if (mine === searchSeq) msg.textContent = t('needOnline');
  }
}

// ---------------------------------------------------------------- stickers

// changed: only stickers whose price changed since printing (0.7.3); changedCount: how many, from the server.
const stickers = { loaded: false, format: 'LP', missing: true, changed: false, changedCount: 0, q: '', page: 0, items: [], total: 0, selected: new Set() };
let stickerTimer = 0;
let stickerSeq = 0;

async function loadStickers(reset) {
  if (reset) {
    stickers.page = 0;
    stickers.items = [];
    stickers.total = 0;
    stickers.selected.clear();
  }
  stickers.loaded = true;
  renderStickers();
  const mine = ++stickerSeq; // a newer search or filter wins over a slower answer
  try {
    const params = { format: stickers.format, missing_sticker: stickers.missing ? '1' : '0', page: stickers.page + 1, per_page: 100 };
    if (stickers.changed) params.price_changed = '1';
    else if (stickers.page === 0) params.count_changed = '1'; // the count on the first page only
    if (stickers.q.length >= 2) params.q = stickers.q;
    const res = await apiAuth('GET', 'products', { params });
    if (mine !== stickerSeq) return;
    if (res.status !== 200 || !res.body || !Array.isArray(res.body.items)) throw new Error(String(res.status));
    stickers.page += 1;
    stickers.items.push(...res.body.items);
    stickers.total = res.body.total;
    if (typeof res.body.changed === 'number') stickers.changedCount = res.body.changed;
    res.body.items.forEach((s) => stores.products.put(s));
    renderStickers();
  } catch (e) {
    if (mine !== stickerSeq) return;
    stickers.loaded = false;
    $('#sticker-list').replaceChildren(h('li', { class: 'muted' }, navigator.onLine ? t('error') : t('needOnline')));
  }
}

function renderStickers() {
  for (const chip of document.querySelectorAll('.chip')) chip.setAttribute('aria-checked', String(chip.dataset.format === stickers.format));
  $('#only-missing').checked = stickers.missing && !stickers.changed;
  $('#only-changed').checked = stickers.changed;
  $('#changed-row').hidden = !stickers.changed && stickers.changedCount === 0;
  $('#changed-count').textContent = stickers.changedCount > 0 ? String(stickers.changedCount) : '';
  const ul = $('#sticker-list');
  if (stickers.loaded && stickers.page > 0 && !stickers.items.length) {
    ul.replaceChildren(h('li', { class: 'empty' }, stickers.q.length >= 2 ? t('noResults') : t('listEmpty')));
  } else {
    ul.replaceChildren(
      ...stickers.items.map((s) => {
        const box = h('input', { type: 'checkbox', class: 'select', checked: stickers.selected.has(s.id) });
        box.addEventListener('change', () => {
          if (box.checked) stickers.selected.add(s.id);
          else stickers.selected.delete(s.id);
          renderStickerCount();
        });
        const sub = [s.catno, (s.formats || []).join(', '), s.sticker_printed ? t('printedOn', String(s.sticker_printed).slice(0, 10)) : ''].filter(Boolean).join(' · ');
        const hints = [s.sticker_price_fallback ? t('shopPriceUsed') : '', s.sticker_price_changed ? t('priceChanged', s.sticker_price_printed) : ''].filter(Boolean);
        return h('li', null, h('label', { class: 'row' }, box, thumb(s.image), h('div', { class: 'row-main' }, h('div', { class: 'row-title' }, displayName(s, s.code)), sub ? h('div', { class: 'row-sub' }, sub) : null, stickerPrices(s), hints.map((x) => h('div', { class: 'row-hint' }, x)))));
      })
    );
  }
  $('#load-more').hidden = stickers.items.length >= stickers.total;
  renderStickerCount();
}

/**
 * Both prices of a record in the Stickers list (0.7.4), so you can compare them
 * before printing; the one that goes on the sticker (setting "Price on sticker")
 * stands out. Nothing when the record has neither.
 */
function stickerPrices(s) {
  const prices = [
    ['shop', s.shop_price, 'shopPrice'],
    ['discogs', s.discogs_price, 'discogsPrice'],
  ].filter(([, price]) => price);
  if (!prices.length) return null;
  const parts = [];
  for (const [from, price, label] of prices) {
    if (parts.length) parts.push(' · ');
    const onSticker = s.sticker_price_from === from;
    parts.push(h('span', { class: onSticker ? 'on-sticker' : null, title: onSticker ? t('onSticker') : null }, t(label, price)));
  }
  return h('div', { class: 'row-sub row-prices' }, parts);
}

function renderStickerCount() {
  const n = stickers.selected.size;
  $('#sticker-count').textContent = stickers.total ? t('shownOf', stickers.items.length, stickers.total) : '';
  const btn = $('#print');
  btn.textContent = t('printN', n);
  btn.disabled = n === 0;
  $('#select-all').textContent = allChosen() ? t('selectNone') : t('selectAll');
}

/** Everything that can be chosen is chosen: all loaded, or the 200 maximum (Fable check 20-11). */
function allChosen() {
  const n = stickers.items.length;
  return n > 0 && (stickers.items.every((s) => stickers.selected.has(s.id)) || stickers.selected.size >= Math.min(MAX_STICKERS, n));
}

function toggleAll() {
  if (allChosen()) stickers.selected.clear();
  else stickers.items.slice(0, MAX_STICKERS).forEach((s) => stickers.selected.add(s.id));
  renderStickers();
}

/**
 * Phones: an installed iOS web app does not share cookies with Safari, so the
 * PDF is fetched here (with the nonce) and handed to the share sheet, which
 * has "Print" (AirPrint). iOS only opens that sheet right after a tap, so the
 * sheet is opened at once when the PDF is already here (a single sticker is
 * fetched while its card is open) or arrives quickly; only when iOS refuses
 * because the fetch took too long does a "Print sticker" button appear for a
 * fresh tap (one tap instead of two).
 * Desktop: open the PDF in a new tab and print from there.
 */
const pdfReady = new Map(); // "ids" -> { blob }: fetched ahead for the share sheet

function usesShare() {
  const coarse = window.matchMedia && window.matchMedia('(pointer: coarse)').matches;
  return coarse && !!navigator.canShare;
}

async function fetchPdf(ids) {
  const pdf = () => fetchWithTimeout(apiUrl('stickers.pdf', { ids: ids.join(','), _wpnonce: nonce }), { credentials: 'same-origin', cache: 'no-store' }, PDF_TIMEOUT_MS);
  let res = await pdf();
  if ((res.status === 401 || res.status === 403) && (await refreshNonce())) res = await pdf();
  if (!res.ok) throw new Error(`HTTP ${res.status}`);
  return res.blob();
}

function prefetchPdf(ids) {
  const key = ids.join(',');
  if (!usesShare() || !navigator.onLine || pdfReady.has(key)) return;
  const entry = { blob: null, promise: null };
  entry.promise = fetchPdf(ids).then((b) => (entry.blob = b));
  entry.promise.catch(() => pdfReady.delete(key));
  pdfReady.set(key, entry);
}

async function printStickers(ids) {
  if (!ids.length) return;
  if (ids.length > MAX_STICKERS) {
    toast(t('maxStickers', MAX_STICKERS), 'warn');
    return;
  }
  if (!usesShare()) {
    // Open the tab now (still inside the click, or it is blocked), then fetch the
    // PDF ourselves: a refused or expired login no longer opens an error tab
    // followed by "printed?", and the nonce stays out of the address (Fable check 20-11).
    const tab = window.open('', '_blank');
    if (!tab) {
      toast(t('printFailed', 'pop-up'), 'bad');
      return;
    }
    let blob;
    try {
      blob = await fetchPdf(ids);
    } catch (e) {
      try { tab.close(); } catch (x) { /* already gone */ }
      toast(t('printFailed', e.message || e), 'bad');
      return;
    }
    const url = URL.createObjectURL(new Blob([blob], { type: 'application/pdf' }));
    try {
      tab.location.href = url;
    } catch (e) {
      tab.location.href = apiUrl('stickers.pdf', { ids: ids.join(','), _wpnonce: nonce });
    }
    setTimeout(() => URL.revokeObjectURL(url), 120000);
    askPrinted(ids);
    return;
  }
  const key = ids.join(',');
  const ahead = pdfReady.get(key);
  pdfReady.delete(key); // used once: a later print fetches fresh data
  let blob = ahead ? ahead.blob : null;
  if (!blob) {
    try {
      // Still on its way: wait for that fetch instead of starting another.
      blob = ahead && ahead.promise ? await ahead.promise.catch(() => fetchPdf(ids)) : await fetchPdf(ids);
    } catch (e) {
      toast(t('printFailed', e.message || e), 'bad');
      return;
    }
  }
  const file = new File([blob], 'qr-stickers.pdf', { type: 'application/pdf' });
  // Returns 'again' when iOS wants a fresh tap; navigator.share is called
  // before any await, so a still-fresh tap reaches it.
  const share = async (fresh) => {
    try {
      if (navigator.canShare({ files: [file] })) await navigator.share({ files: [file], title: 'QR stickers' });
      else window.open(URL.createObjectURL(blob), '_blank');
    } catch (e) {
      if (!fresh && e && e.name === 'NotAllowedError') return 'again';
      closeSheet();
      if (!(e && e.name === 'AbortError')) toast(t('printFailed', e.message || e), 'bad');
      return 'done';
    }
    closeSheet();
    askPrinted(ids);
    return 'done';
  };
  if ((await share(false)) !== 'again') return;
  openSheet([
    h('h2', { class: 'card-title', id: 'sheet-title' }, t('printN', ids.length)),
    h('div', { class: 'actions' }, h('button', { class: 'btn btn-primary btn-huge', type: 'button', onclick: () => share(true) }, t('printSticker')), h('button', { class: 'btn', type: 'button', onclick: closeSheet }, t('cancel'))),
  ]);
}

async function askPrinted(ids) {
  // Give the print dialog a moment before asking.
  await new Promise((r) => setTimeout(r, 400));
  if (!window.confirm(t('printedAsk'))) return;
  try {
    const res = await apiAuth('POST', 'stickers/printed', { body: { ids } });
    if (res.status !== 200) throw new Error(String(res.status));
    toast(t('markedPrinted'), 'good');
    if (view === 'stickers') loadStickers(true);
  } catch (e) {
    toast(t('error'), 'bad');
  }
}

// -------------------------------------------------------------------- init

function bind() {
  for (const tab of document.querySelectorAll('.tab')) tab.addEventListener('click', () => setView(tab.dataset.view));
  $('#start-camera').addEventListener('click', startCamera);
  $('#next-customer').addEventListener('click', nextCustomer);
  $('#toast').addEventListener('click', () => {
    clearTimeout(toastTimer);
    $('#toast').hidden = true;
  });
  for (const b of document.querySelectorAll('.lang')) b.addEventListener('click', () => setLocale(b.dataset.locale));
  $('#to-search').addEventListener('click', () => setView('search'));
  $('#pending').addEventListener('click', sync);
  $('#failed').addEventListener('click', () => setView('today'));
  $('#sheet').addEventListener('click', (e) => {
    if (e.target === $('#sheet')) closeSheet();
  });
  // The × in a search field (0.7.4): empty it, keep the keyboard up and run the field's own search.
  for (const clear of document.querySelectorAll('.search-clear')) {
    const field = $(`#${clear.dataset.for}`);
    const showClear = () => {
      clear.hidden = field.value === '';
    };
    field.addEventListener('input', showClear);
    clear.addEventListener('pointerdown', (e) => e.preventDefault()); // the field keeps its focus
    clear.addEventListener('click', () => {
      field.value = '';
      field.dispatchEvent(new Event('input', { bubbles: true }));
      field.focus();
    });
    showClear();
  }
  $('#search-q').addEventListener('input', (e) => {
    clearTimeout(searchTimer);
    searchTimer = setTimeout(() => doSearch(e.target.value), 300);
  });
  for (const chip of document.querySelectorAll('.chip')) {
    chip.addEventListener('click', () => {
      stickers.format = chip.dataset.format;
      loadStickers(true);
    });
  }
  $('#sticker-q').addEventListener('input', (e) => {
    clearTimeout(stickerTimer);
    stickerTimer = setTimeout(() => {
      const q = e.target.value.trim();
      if ((q.length >= 2 ? q : '') === (stickers.q.length >= 2 ? stickers.q : '')) {
        stickers.q = q;
        return; // one letter more or less below the minimum: same list
      }
      stickers.q = q;
      loadStickers(true);
    }, 300);
  });
  $('#only-missing').addEventListener('change', (e) => {
    stickers.missing = e.target.checked;
    if (stickers.missing) stickers.changed = false; // a changed price needs a printed sticker
    loadStickers(true);
  });
  $('#only-changed').addEventListener('change', (e) => {
    stickers.changed = e.target.checked;
    if (stickers.changed) stickers.missing = false;
    loadStickers(true);
  });
  $('#select-all').addEventListener('click', toggleAll);
  $('#load-more').addEventListener('click', () => loadStickers(false));
  $('#print').addEventListener('click', () => printStickers([...stickers.selected]));
  window.addEventListener('online', () => {
    renderNet();
    sync();
  });
  window.addEventListener('offline', renderNet);
  document.addEventListener('visibilitychange', async () => {
    if (document.hidden) {
      stopCamera();
      return;
    }
    if (!sameDay(sale.startedAt, Date.now())) await newSale();
    sync();
    if (view === 'scan') startCamera();
    if (view === 'today') renderToday();
  });
}

async function init() {
  stores = await openStores();
  // Ask the browser to keep the scan queue even when space runs low (best effort).
  if (stores.persistent && navigator.storage && navigator.storage.persist) navigator.storage.persist().catch(() => {});
  queue = createQueue(stores.queue);
  scanner = createScanner($('#video'), onScan);
  await loadSale();
  await queue.prune(KEEP_MS);
  bind();
  renderBanner();
  renderNet();
  setView('scan');
  await refreshCounts();
  sync();
  setInterval(async () => {
    if ((await queue.pending()).length) sync();
  }, 30000);
  if ('serviceWorker' in navigator) {
    navigator.serviceWorker.register(C.swUrl, { scope: C.scope }).catch(() => {});
  }
}

init();
