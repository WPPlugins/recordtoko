/**
 * Fair Scan app. Settings and translated texts arrive from the server in
 * window.RTFS (see assets/app.html.php). Everything that changes stock goes
 * through the queue, online or not; the server dedupes by scan id.
 */
import { parseScan, codeToId } from './scan-parse.js';
import { createQueue, groupBySale, saleView, saleNumbers, currentSaleNumber, requestBody, undecided, leftForDiscogs } from './queue.js';
import { openStores } from './idb-store.js';
import { createScanner } from './scanner.js';
import { fetchWithTimeout, fetchedAhead } from './net.js';
import { searchLines, cardPriceLine, stickerLine, stickerListLine, jobLine, checkChanges, searchAnswer, soldHiddenText, searchAsk } from './product-info.js';
import {
  MAX_PER_PDF,
  MAX_COUNT,
  storageKey,
  snapshot,
  copiesOf,
  clampCount,
  inQueue,
  addToQueue,
  removeFromQueue,
  setQueueCount,
  setAllCounts,
  refreshSnaps,
  totalStickers,
  loadQueue,
  loadJob,
  saveJSON,
  loadFlag,
  createJob,
  portion,
  toMark,
  withDone,
  jobFinished,
  dropRecords,
  sinceStart,
  parseLocalInput,
  toLocalInput,
  chunk,
  afterLoadFailure,
  stickerMark,
  afterRowMark,
  markedRow,
  nextPage,
  addPage,
  hasMore,
  printOrder,
  addAllToQueue,
  queueOrder,
  withLength,
  lengthChanged,
  lengthToast,
} from './sticker-queue.js';
import { normalizeLayout, previewParams, sizeText, mmText, stepSample } from './sticker-layout.js';
import { followFetch, fetchMessage } from './fetch-now.js';
import { afterCheck, attentionCounts, attentionToast, conflictText, liveView, needsCheck, saleNote, stopText, swipeEnds, swipeStarts, tapGuard, toastSaysAll, todoText, undoKeptOff, undoNotes, undoneText, withoutOrders } from './availability.js';

const C = window.RTFS;
const S = C.i18n || {};
const KEEP_MS = 7 * 86400000;
const SAME_CODE_MS = 3000;
const API_TIMEOUT_MS = 10000;
const LIVE_TIMEOUT_MS = 8000;
const PDF_TIMEOUT_MS = 60000;
// The live check (0.7.7) speaks the shell's language: a shell this phone saved
// before 0.7.7 has no words for it, and then the app sells as it did then.
const LIVE = 'chkChecking' in S;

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
let card = null; // the open card, see showCard()
let sheetKind = null; // what the open sheet shows: 'card', 'queue', 'job', 'print', 'decide', 'todo' or 'settings'
let sheetGen = 0; // counts every sheet opened and closed: one sliding away is hidden only if no other opened since (0.8.1)
let opening = 0; // a scanned product is on its way to its card
const guard = tapGuard(); // buttons that just changed under the finger
const ownSales = new Set(); // sales whose outcome is being shown by finishSale()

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
async function api(method, path, { params, body, timeout = API_TIMEOUT_MS } = {}) {
  const headers = { 'X-WP-Nonce': nonce, Accept: 'application/json' };
  if (body !== undefined) headers['Content-Type'] = 'application/json';
  const res = await fetchWithTimeout(apiUrl(path, params), {
    method,
    credentials: 'same-origin',
    cache: 'no-store',
    headers,
    body: body === undefined ? undefined : JSON.stringify(body),
  }, timeout);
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

async function send(item) {
  const res = await api('POST', item.type === 'sell' ? 'sell' : 'undo', { body: requestBody(item) });
  // The shop says which mode it is in now (0.7.6): the banner follows a switch without a reload.
  if (res.body && typeof res.body.order_mode === 'boolean' && res.body.order_mode !== !!C.orderMode) {
    C.orderMode = res.body.order_mode;
    renderBanner();
  }
  if (!LIVE && res.body && typeof res.body === 'object') {
    delete res.body.live;
    delete res.body.conflict;
  }
  return res;
}

/**
 * Sends what waits. own: the item whose result the caller shows itself
 * (finishSale(), retryItem()); any other sale the shop did not book is said
 * here (0.7.6): the record was handed over, so the seller must know. Also
 * one that was sold twice, or waits for the seller to decide (0.7.7).
 */
async function sync(own = null) {
  const res = await queue.replay(send, refreshNonce);
  if (res.needsLogin) setLoggedOut(true);
  else if (!res.stopped) setLoggedOut(false);
  sayAttention((res.attention || []).filter((i) => i.id !== own && !ownSales.has(i.id)));
  await refreshCounts();
  if (view === 'today') await renderToday();
  return res;
}

function sayAttention(items) {
  const said = attentionToast(items, t, (i) => displayName(i.summary, i.code));
  if (said) toast(said.main, said.tone, said.sub);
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
  // Sales sent later that the shop did not book, until the seller has seen them on Today (0.7.6);
  // the ones to decide about and the ones sold twice as well (0.7.7).
  const { notSold, decide, double } = attentionCounts(items);
  const bad = $('#failed');
  bad.textContent = [
    decide ? t('decideBanner', decide) : '',
    double ? t('doubleBanner', double) : '',
    failed ? t('failedBanner', failed) : '',
    notSold ? t('notSoldBanner', notSold) : '',
  ].filter(Boolean).join(' · ');
  bad.hidden = bad.textContent === '';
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
  if (name === 'stickers') {
    if (stickers.loaded) renderStickers(); // the queue may have changed from a card
    else loadStickers(true);
  }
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
  // Every address the shop's stickers were printed under (0.7.6); an older shell only knows the current one.
  const parsed = parseScan(text, C.homeUrls || C.homeUrl);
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
  let live = null;
  let offline = false;
  opening++; // no other sheet may come up in the meantime: this card would replace it
  try {
    const res = await apiAuth('GET', `product/${encodeURIComponent(code)}`);
    if (res.status === 200 && res.body) {
      // The live check (0.7.7) is about this moment: it is not kept with the record.
      ({ live = null, ...summary } = res.body);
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
  } finally {
    opening--;
  }
  showCard(code, summary || null, offline, false, live);
}

/**
 * The card of one record. live: the shop's live check when it came with the
 * record (0.7.7); when Discogs still has to be read, or nothing is known yet
 * (a card from Search), the shop is asked beside the card, which never waits
 * for it.
 */
function showCard(code, s, offline, fromSearch, live = null) {
  card = {
    code,
    s,
    offline,
    fromSearch,
    live: LIVE ? live : null,
    waiting: false, // the check is on its way
    check: null, // that check: resolves to whether its answer changed what the card offers
    holding: false, // a tap on Sold waits for it (afterCheck())
    reason: '', // why it did not come
    sell: 'normal', // which buttons the card has (liveView())
    done: false, // sold, or left to the buyer online: the buttons do nothing more
    // One scan id per card: a double tap sends the same id twice, which the
    // queue and the server count once. The buttons also go off at once.
    scanId: uuid(),
  };
  if (LIVE && !offline && s && s.manage_stock && (live || fromSearch) && needsCheck(live)) {
    card.waiting = true;
    card.check = checkCard(card);
  }
  drawCard();
}

/**
 * Asks the shop to look on Discogs and in the webshop, and puts the answer on
 * that card if it is still open. Resolves to whether that changed what the
 * card offers: another price, or other buttons. A grade it followed (0.8.1)
 * is shown too, but does not stop a tap on Sold: the sale is booked at the
 * same price (checkChanges()).
 */
async function checkCard(mine) {
  let live = null;
  let prices = null;
  let grades = null;
  let reason = '';
  try {
    const res = await apiAuth('GET', `check/${encodeURIComponent(mine.code)}`, { timeout: LIVE_TIMEOUT_MS });
    if (res.status === 200 && res.body && res.body.live) ({ live, prices, grades } = res.body);
    else if (res.status >= 500 || res.status === 429) reason = 'no_answer';
    // Anything else: logged out (the banner says so), or a shop without the live check.
  } catch (e) {
    reason = navigator.onLine ? 'no_answer' : 'no_connection';
  }
  if (mine !== card || mine.done) return false; // closed, sold, or another record by now
  mine.waiting = false;
  mine.reason = reason;
  if (live) mine.live = live;
  const { changed, repriced } = checkChanges(mine.s, prices, grades);
  showNewFacts(mine, changed, repriced);
  const v = cardView(mine);
  fillLive($('#card-check'), v);
  if (v.sell === mine.sell) return repriced;
  mine.sell = v.sell;
  guard.arm();
  $('#card-actions').replaceWith(cardActions(mine));
  return true;
}

/**
 * The shop's price moved with the one on Discogs (0.7.7), or its grade did
 * (0.8.1): the card shows what the sale will be booked at, and the grade the
 * sticker will carry; the phone keeps them for an offline card. A new price,
 * or facts that now take more or less room and move the buttons, hold a tap
 * that was on its way to what was there before (guard).
 */
function showNewFacts(mine, changed, repriced) {
  if (!changed) return;
  const { s, fromSearch } = mine;
  Object.assign(s, changed);
  stores.products.put(s);
  const el = $('#card-facts');
  const next = cardFacts(mine, changed);
  const before = el ? el.offsetHeight : 0;
  if (el) el.replaceWith(next);
  if (repriced || (el && next.offsetHeight !== before)) guard.arm();
  if (!fromSearch) return;
  pdfReady.drop((key) => key === pdfKey([s.id])); // the sticker fetched ahead may have the old one
  // Fetched ahead again only for a card still open and not being sold (as in drawCard): a grade alone does not stop a Sold tap.
  // A tap on Sold that waits: fetched once it ends in 'look' and the card stays (soldTap()).
  if (mine !== card || mine.done) return;
  if (mine.holding) mine.refetch = true;
  else prefetchPdf([s.id]);
}

function cardView({ s, live, offline, waiting, reason }) {
  if (!LIVE && offline) return liveView(null, null, {}, t, whenText);
  return liveView(s, live, { offline, waiting, reason }, t, whenText);
}

/** The line of the live check (liveView(), stopText()) in its element. */
function fillLive(el, { tone, title, detail }) {
  el.className = `live live-${tone}`;
  el.hidden = !title;
  el.replaceChildren(h('span', { class: 'live-title' }, title), detail ? h('span', { class: 'live-detail' }, detail) : '');
}

function liveLine(v, props) {
  const el = h('div', props);
  fillLive(el, v);
  return el;
}

/**
 * The card's facts: catalogue number, grades, location, and lines without a
 * label: stock with both prices (0.7.6), and from Search whether the sticker
 * is printed. Drawn again when the live check changed one (showNewFacts()),
 * which is then in bold: changed holds its key. An empty list stays in
 * place, hidden, so it can get facts later.
 */
function cardFacts({ s, offline, fromSearch }, changed = null) {
  const facts = [];
  const bold = (value, ...keys) => (value && changed && keys.some((key) => key in changed) ? h('strong', null, value) : value);
  const fact = (label, value, key) => value && facts.push(h('dt', null, label), h('dd', null, bold(value, key)));
  fact(t('catno'), s.catno);
  fact(t('media'), s.media_condition, 'media_condition');
  fact(t('sleeve'), s.sleeve_condition, 'sleeve_condition');
  fact(t('location'), s.location);
  const line = (value, props = null) => value && facts.push(h('dt', null, ''), h('dd', props, value));
  line(bold(cardPriceLine(s, t), 'shop_price', 'discogs_price'), { id: 'card-prices' });
  if (fromSearch && !offline) line(stickerLine(s, t, C.locale));
  return h('dl', { class: 'facts', id: 'card-facts', hidden: !facts.length }, facts);
}

/** Puts the open card on the screen, again after a change. */
function drawCard() {
  const { code, s, offline, fromSearch } = card;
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
    body.push(cardFacts(card));
  } else {
    body.push(h('h2', { class: 'card-title', id: 'sheet-title' }, t('codeOnly', code)));
  }
  if (offline) body.push(h('p', { class: 'note note-info' }, t('offlineCard')));
  if (fromSearch && s && !offline) {
    // Ready before the tap, so iOS opens its print sheet at once. With the card's
    // check on its way, once it has answered: that check reads Discogs for this
    // record and the PDF then uses that read, instead of a second at the same moment.
    const mine = card;
    const ahead = () => mine === card && !mine.done && !mine.holding && prefetchPdf([s.id]); // not for a record being sold
    if (card.waiting) card.check.then(ahead, ahead);
    else ahead();
    // Discogs price chosen but unknown for this record: say so, as the Stickers list does.
    if (s.sticker_price_fallback) body.push(h('p', { class: 'note note-info' }, t('shopPriceUsed')));
  }
  // Is the record still free (0.7.7), or why there is no Sold button; right above the buttons it is about.
  const v = cardView(card);
  card.sell = v.sell;
  body.push(liveLine(v, { id: 'card-check', 'aria-live': 'polite' }));
  body.push(cardActions(card));
  openSheet(body);
}

/** The card's buttons: Sold, or who gets a record that was sold elsewhere, or none of those. */
function cardActions(mine) {
  const { s, offline, fromSearch } = mine;
  const actions = [];
  if (mine.sell === 'anyway') {
    actions.push(
      ...whoGets(
        () => once(mine, () => leaveOnline(mine)),
        () => once(mine, () => sell(mine, true))
      )
    );
  } else if (mine.sell === 'normal') {
    actions.push(h('button', { class: 'btn btn-primary btn-huge', type: 'button', onclick: () => soldTap(mine) }, t('sold')));
  }
  if (fromSearch && s && !offline) {
    actions.push(h('button', { class: 'btn', type: 'button', onclick: () => printPdf([s.id]) }, t('printSticker')));
    // Print it later with others (0.7.6): the queue in the Stickers tab.
    const queued = inQueue(stickerQueue, s.id);
    actions.push(h('button', { class: 'btn', type: 'button', onclick: () => cardQueue(s, !queued) }, queued ? t('removeFromQueue') : t('addToQueue')));
    // A print cancelled by mistake, or a sticker that never came out (0.7.6).
    const printed = !!s.sticker_printed;
    actions.push(h('button', { class: 'btn', type: 'button', onclick: (e) => markCardSticker(s, !printed, e.currentTarget) }, printed ? t('noStickerAfterAll') : t('hasSticker')));
  }
  actions.push(h('button', { class: 'btn', type: 'button', onclick: closeSheet }, t('cancel')));
  return h('div', { class: 'actions', id: 'card-actions' }, actions);
}

/**
 * Who gets a record that was sold elsewhere (0.7.7): the buyer online
 * (nothing is booked here) or the customer here (booked all the same). Two
 * buttons of the same weight.
 */
function whoGets(online, customer) {
  return [
    h('p', { class: 'who-gets' }, t('whoGets')),
    h('button', { class: 'btn btn-huge btn-online', type: 'button', onclick: online }, t('keepIt')),
    h('button', { class: 'btn btn-huge btn-customer', type: 'button', onclick: customer }, t('sellAnyway')),
  ];
}

/** A card is sold, or not, once: whatever is tapped after that does nothing. */
function once(mine, act) {
  if (mine !== card || mine.done) return;
  mine.done = true;
  cardButtons(false);
  act();
}

function cardButtons(on) {
  for (const b of document.querySelectorAll('#card-actions .btn')) b.disabled = !on;
}

/**
 * Sold. While the card's check is still on its way (0.7.7) the tap waits for
 * it a moment: an answer that changes the price or the buttons books nothing,
 * the card shows it for a new tap. No answer in time, or no connection: the
 * sale goes on as always (afterCheck()).
 */
async function soldTap(mine) {
  if (mine !== card || mine.done || mine.holding) return;
  if (mine.waiting) {
    mine.holding = true;
    cardButtons(false);
    const next = await afterCheck(mine.check);
    mine.holding = false;
    if (next === 'look' && mine === card && !mine.done) {
      cardButtons(true);
      // The card stays: its sticker, dropped by a new price or grade while the tap waited, is fetched ahead again.
      if (mine.refetch) prefetchPdf([mine.s.id]);
      mine.refetch = false;
      return;
    }
  }
  once(mine, () => sell(mine));
}

/** The buyer online gets the record: nothing to book, nothing to send. */
async function leaveOnline({ code, s }) {
  closeSheet();
  toast(t('keptToast'), 'info');
  const asked = undecided(await queue.all(), sale.id, productOf(code, s));
  if (asked) await keepSale(asked.id);
}

function productOf(code, s) {
  return (s && s.id) || codeToId(code);
}

/** Is this record's own card on the screen? */
function onCard(id) {
  return sheetOpen && sheetKind === 'card' && !!(card && card.s && card.s.id === id);
}

function openSheet(nodes, kind = 'card') {
  sheetGen++; // a sheet still sliding away (slideSheetAway()) is not hidden over this one
  sheetOpen = true;
  sheetKind = kind;
  if (kind !== 'card') card = null;
  // A field behind the sheet keeps no focus (0.8.1): iOS would bring its keyboard back over the sheet's buttons, after standby too.
  const focused = document.activeElement;
  if (focused && focused !== document.body && !$('#sheet').contains(focused) && typeof focused.blur === 'function') focused.blur();
  placeSheet(0, false);
  $('#sheet').style.pointerEvents = '';
  $('#sheet-body').replaceChildren(...nodes);
  $('#sheet').hidden = false;
}

function calmMotion() {
  return !!(window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches);
}

/** The sheet moved down y px with a finger (bindSheetSwipe()); 0: in its place. */
function placeSheet(y, animate) {
  const panel = $('#sheet .sheet-card');
  panel.style.transition = animate && !calmMotion() ? 'transform 0.2s ease-out' : 'none';
  panel.style.transform = y > 0 ? `translateY(${y}px)` : '';
}

/**
 * A sheet can be swiped down to close it (0.8.1; shop owner 17-12: a card
 * that would not go away after the phone had been on standby). From its
 * grabber, or anywhere while its content is scrolled to the top, it follows
 * the finger down; let go far or fast enough it closes as a tap beside it
 * does, otherwise it springs back (swipeStarts(), swipeEnds()). Not while a
 * tap on Sold waits for its check, as a tap beside it does not either.
 */
function bindSheetSwipe() {
  const panel = $('#sheet .sheet-card');
  const held = () => !!(card && card.holding);
  let from = null; // where the finger touched: { x, y, at }
  let dragging = false;
  let dy = 0;
  panel.addEventListener('touchstart', (e) => {
    const moved = dragging;
    from = null;
    dragging = false;
    dy = 0;
    if (moved) placeSheet(0, true); // a second finger on the sheet: the swipe ends, the sheet goes back
    if (e.touches.length !== 1 || held()) return;
    if (panel.scrollTop > 0 && !e.target.closest('.grabber')) return; // its content scrolls first
    const touch = e.touches[0];
    from = { x: touch.clientX, y: touch.clientY, at: e.timeStamp };
  }, { passive: true });
  panel.addEventListener('touchmove', (e) => {
    if (!from) return;
    if (e.touches.length !== 1) {
      from = null;
      if (dragging) placeSheet(0, true);
      dragging = false;
      return;
    }
    const touch = e.touches[0];
    dy = touch.clientY - from.y;
    if (!dragging) {
      const dx = touch.clientX - from.x;
      if (!swipeStarts(dx, dy, true)) {
        // Nothing prevented before the sheet goes along: a tap that wobbles (Sold!) or a scroll must stay one (Fable check 17-12).
        if (dy < 0 || Math.abs(dx) > dy) from = null; // scrolling, or sideways: not a swipe
        return;
      }
      dragging = true;
    }
    if (e.cancelable) e.preventDefault(); // the sheet moves, not its content
    placeSheet(Math.max(0, dy), false);
  }, { passive: false });
  const end = (e) => {
    const was = dragging ? from : null;
    from = null;
    dragging = false;
    if (!was) return;
    if (e.type === 'touchend' && !held() && swipeEnds(dy, e.timeStamp - was.at, panel.offsetHeight) === 'close') {
      slideSheetAway(panel.offsetHeight + 40);
      return;
    }
    placeSheet(0, true);
  };
  panel.addEventListener('touchend', end);
  panel.addEventListener('touchcancel', end);
}

function closeSheet() {
  forgetSheet();
  hideSheet();
}

/**
 * A sheet swiped away (0.8.1): closed at once, as a tap beside it closes
 * it, so whatever opens or redraws a sheet meanwhile opens a new one; the
 * panel slides out first (its buttons take no taps then) and is hidden
 * after, unless another sheet opened in the meantime.
 */
function slideSheetAway(by) {
  forgetSheet();
  const gen = sheetGen;
  $('#sheet').style.pointerEvents = 'none';
  placeSheet(by, true);
  setTimeout(() => {
    if (gen === sheetGen) hideSheet();
  }, calmMotion() ? 0 : 200);
}

function forgetSheet() {
  sheetGen++;
  sheetOpen = false;
  sheetKind = null;
  card = null;
  lastCodeAt = Date.now(); // the sleeve is usually still in front of the camera
}

function hideSheet() {
  $('#sheet').hidden = true;
  $('#sheet').style.pointerEvents = '';
  $('#sheet-body').replaceChildren();
  placeSheet(0, false);
  resumeScanning();
}

function resumeScanning() {
  if (view === 'scan' && !sheetOpen) startCamera();
}

/** A storage failure must never pass silently (Fable check 20-11): say so and how to fix it. */
function storageFailed(e) {
  toast(t('storageLost'), 'bad', String((e && (e.message || e.name)) || e));
}

/**
 * Sells the record of a card. A tap with the customer standing there asks
 * the shop to look once more (0.7.7): sold elsewhere, then nothing is booked
 * and the seller decides. force: the seller has decided.
 */
async function sell({ code, s, scanId, offline }, force = false) {
  const item = {
    type: 'sell',
    scanId,
    code,
    productId: productOf(code, s),
    saleId: sale.id,
    summary: slim(s),
  };
  if (force) item.force = true;
  else if (LIVE && !offline) item.ask = true; // without a connection it is always booked
  let id;
  try {
    const asked = undecided(await queue.all(), item.saleId, item.productId);
    if (asked) {
      // Asked before and not answered: this is the answer.
      id = asked.id;
      await queue.force(id);
    } else ({ id } = await queue.enqueue(item));
  } catch (e) {
    closeSheet();
    storageFailed(e);
    return;
  }
  closeSheet();
  await finishSale(id);
}

/** Sends a sale and shows what came of it. */
async function finishSale(id) {
  ownSales.add(id);
  try {
    await sync(id);
    const item = (await queue.all()).find((i) => i.id === id);
    if (!item) return;
    if (item.decide) openDecision(item);
    else showSellResult(item);
    if (toastSaysAll(item)) await seen(item); // its toast just said it
  } finally {
    ownSales.delete(id);
  }
  if (view === 'search') doSearch($('#search-q').value); // show the new stock
}

/** A sheet that comes up by itself: not in place of another one, or of a card on its way. */
function canPopUp() {
  return !sheetOpen && !opening;
}

function popUp(nodes, kind) {
  if (scanner.running) scanner.pause(); // as under a card
  guard.arm(); // whatever the finger was on its way to, it was not this
  openSheet(nodes, kind);
}

/** The shop did not book a sale: sold elsewhere since the card opened. The seller decides now, or under Today. */
function openDecision(item) {
  if (!canPopUp()) {
    sayAttention([item]);
    return;
  }
  const body = answerOf(item);
  let decided = false;
  const decide = (act) => () => {
    if (decided) return;
    decided = true;
    closeSheet();
    act(item.id);
  };
  popUp(
    [
      h('h2', { class: 'card-title', id: 'sheet-title' }, t('stopTitle')),
      h('p', { class: 'card-artist' }, displayName(body.summary || item.summary, t('codeOnly', item.code))),
      liveLine(stopText(body, t, whenText)),
      h('div', { class: 'actions' }, whoGets(decide(keepSale), decide(forceSale))),
    ],
    'decide'
  );
}

/** The buyer online gets the record: nothing is booked here. */
async function keepSale(id) {
  try {
    if (!(await queue.keep(id))) return;
  } catch (e) {
    storageFailed(e);
    return;
  }
  toast(t('keptToast'), 'info');
  await refreshCounts();
  if (view === 'today') await renderToday();
}

/** The customer here gets the record: the same scan again, booked all the same. */
async function forceSale(id) {
  try {
    if (!(await queue.force(id))) return;
  } catch (e) {
    storageFailed(e);
    return;
  }
  await finishSale(id);
}

/** The customer here got the record: what the seller has to cancel by hand. It stays under Today until that is done. */
function showTodo(item, todo) {
  const booked = item.result !== 'already_offline'; // else the shop had taken the copy off for the other buyer
  const name = displayName(answerOf(item).summary || item.summary, t('codeOnly', item.code));
  if (!canPopUp()) {
    toast(booked ? t('resDouble') : t('resAlready'), 'warn', `${name} · ${todo}`);
    return;
  }
  const handled = async () => {
    closeSheet();
    await seen(item);
  };
  popUp(
    [
      h('h2', { class: 'card-title', id: 'sheet-title' }, booked ? t('todoTitle') : t('resAlready')),
      h('p', { class: 'card-artist' }, name),
      liveLine({ tone: 'warn', title: todo, detail: C.canFetch === false ? t('todoTell') : '' }),
      h(
        'div',
        { class: 'actions' },
        h('button', { class: 'btn btn-primary btn-huge', type: 'button', onclick: closeSheet }, t('close')),
        h('button', { class: 'btn', type: 'button', onclick: handled }, t('handled'))
      ),
    ],
    'todo'
  );
}

/** What the shop answered to a sale. */
function answerOf(item) {
  return (item.response && item.response.body) || {};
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
  const todo = todoText(item, t);
  if (todo) {
    showTodo(item, todo);
    return;
  }
  const body = answerOf(item);
  const name = displayName(body.summary || item.summary, item.code);
  const withName = (...parts) => [name, ...parts].filter(Boolean).join(' · ');
  if (item.double) {
    // Booked, and sold elsewhere as well (0.7.7). Nobody paid for an unpaid order yet.
    toast(t('resDouble'), body.conflict && body.conflict.kind === 'unpaid' ? 'warn' : 'bad', withName(conflictText(item, t, whenText)));
    return;
  }
  switch (item.result) {
    case 'sell': {
      const note = saleNote(body, t);
      toast(note.left ? `${t('resSold')} — ${note.left}` : t('resSold'), 'good', withName(note.sub));
      break;
    }
    case 'already_offline':
      toast(t('resAlready'), 'warn', withName(conflictText(item, t, whenText)));
      break;
    case 'duplicate':
      toast(t('resDuplicate'), 'info', name);
      break;
    case 'conflict':
      sayAttention([item]); // decided under Today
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
      if (r.double) return `${t('stSold')} · ${t('stDouble')}`;
      const body = answerOf(r.sell);
      const left = r.sell.result === 'sell' ? saleNote(body, t).left : body.stock > 0 ? t('resLeft', body.stock) : '';
      return left ? `${t('stSold')} · ${left}` : t('stSold');
    }
    case 'decide':
      return t('stDecide');
    case 'kept':
      return t('stKept');
    case 'not_sold':
      return `${t('stNotSold')} · ${r.sell.result === 'unmanaged' ? t('resUnmanaged') : r.sell.result === 'not_found' ? t('notFound') : t('resAlready')}`;
    case 'failed':
      return t('stFailed');
    case 'undo_pending':
      return t('stUndoPending');
    case 'undone':
      return undoneText(r.undo, t);
    case 'undo_failed':
      return r.double ? `${t('stUndoFailed')} · ${t('stDouble')}` : t('stUndoFailed');
    default:
      return '';
  }
}

const UNDOABLE = new Set(['sold', 'pending', 'undo_failed']);
/** A row with an Undo button: a sale that stands, or a record that left for the Discogs buyer's copy and may come back (0.7.7). */
const canUndo = (r) => UNDOABLE.has(r.state) || (r.state === 'not_sold' && leftForDiscogs(r.sell));

/** What a row under Today tells the seller to do about a sale that needs a look. */
function attentionHints(r) {
  if (r.state === 'decide') return [stopText(answerOf(r.sell), t, whenText).title, t('decideHint')];
  return [conflictText(r.sell, t, whenText) || (r.state === 'not_sold' ? t('notSoldCheck') : '')].filter(Boolean);
}

/** The buttons under those words. */
function attentionTools(r) {
  const button = (label, act) => h('button', { class: 'btn btn-small', type: 'button', onclick: act }, label);
  if (r.state !== 'decide') return button(r.double ? t('handled') : t('checked'), () => seen(r.sell));
  // One choice: the first tap puts both buttons off.
  const decide = (act) => (e) => {
    for (const b of e.currentTarget.parentNode.children) b.disabled = true;
    act(r.sell.id);
  };
  return [button(t('keepIt'), decide(keepSale)), button(t('sellAnyway'), decide(forceSale))];
}

async function renderToday() {
  // Today's scans, plus older ones that still wait, failed or need a look: those must stay in sight.
  let all = await queue.all();
  if (C.canFetch === false) all = all.map(withoutOrders);
  const openSales = new Set(all.filter((i) => i.status === 'pending' || i.status === 'failed').map((i) => i.saleId));
  for (const r of saleView(all)) if (r.attention) openSales.add(r.sell.saleId);
  const items = all.filter((i) => sameDay(i.createdAt, Date.now()) || openSales.has(i.saleId));
  const list = $('#today-list');
  const sections = [];
  const nrs = saleNumbers(all);
  for (const g of groupBySale(items)) {
    const rows = saleView(g.items);
    if (!rows.length) continue;
    const open = rows.filter(canUndo).length;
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
      if (r.state === 'undone') hints.push(...undoNotes(undoBody, t));
      if (r.attention) hints.push(...attentionHints(r));
      ul.append(
        h(
          'li',
          { class: `row state-${r.state}${r.attention ? ' attention' : ''}` },
          thumb(r.sell.summary && r.sell.summary.image),
          h(
            'div',
            { class: 'row-main' },
            h('div', { class: 'row-title' }, displayName(r.sell.summary, t('codeOnly', r.sell.code || r.sell.productId))),
            h('div', { class: 'row-sub' }, `${clock(r.sell.createdAt)} · ${stateText(r)}`),
            hints.map((x) => h('div', { class: 'row-hint' }, x)),
            r.attention ? h('div', { class: 'row-tools' }, attentionTools(r)) : null
          ),
          r.state === 'failed' || r.state === 'undo_failed'
            ? h('button', { class: 'btn btn-small', type: 'button', onclick: () => retryItem(r.state === 'failed' ? r.sell.id : r.undo.id) }, t('retry'))
            : null,
          canUndo(r) ? h('button', { class: 'btn btn-small', type: 'button', onclick: () => undoOne(r.sell.scanId, r.state === 'not_sold') }, t('undo')) : null
        )
      );
    }
    sections.push(h('section', { class: 'sale' }, head, ul));
  }
  list.replaceChildren(...(sections.length ? sections : [h('p', { class: 'empty' }, t('todayEmpty'))]));
}

async function retryItem(id) {
  if (!(await queue.retry(id))) return;
  if (id.startsWith('sell:')) {
    await finishSale(id);
    return;
  }
  await sync(id);
  const item = (await queue.all()).find((i) => i.id === id);
  if (item) showUndoResult([item]);
}

/** The seller has seen a sale the shop did not book, or sorted out one sold twice: out of the red pill. */
async function seen(item) {
  if (!item || !item.attention) return;
  try {
    await queue.acknowledge(item.id);
  } catch (e) {
    return; // stays in the pill; the Today row has its own button
  }
  await refreshCounts();
  if (view === 'today') await renderToday();
}

/** back: the record left for the Discogs buyer's copy and came back; it stays off sale, for that buyer. */
async function undoOne(scanId, back = false) {
  if (!window.confirm(t(back ? 'undoBackAsk' : 'undoAsk'))) return;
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
  const notes = undos.flatMap((u) => undoNotes(answerOf(u), t));
  const restored = undos.filter((u) => u.result === 'restore').length;
  const kept = undos.some((u) => undoKeptOff(answerOf(u)));
  toast(restored ? `${t('resRestored')} (${restored})` : kept ? t('undoneKept') : t('resNothing'), notes.length ? 'warn' : 'good', [...new Set(notes)].join(' '));
}

// ------------------------------------------------------------------ search

let searchTimer = 0;
let searchSeq = 0;

/**
 * A search result: label / location · format · stock · shop price (0.7.7),
 * then grading and Discogs price, then whether the sticker is printed
 * (0.7.6), so two copies of the same record can be told apart.
 */
function productRow(s, onclick) {
  return h(
    'li',
    null,
    h(
      'button',
      { class: 'row', type: 'button', onclick },
      thumb(s.image),
      h('div', { class: 'row-main' }, h('div', { class: 'row-title' }, displayName(s, s.code)), searchLines(s, t, C.locale).map((x) => h('div', { class: 'row-sub' }, x))),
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
  const ask = searchAsk(q, showSold, soldShownFor);
  soldShownFor = ask.shownFor; // Show was for those words only
  if (q.length < 2) {
    msg.textContent = q ? t('searchMin') : '';
    ul.replaceChildren();
    showSoldLine(0);
    return;
  }
  try {
    const res = await apiAuth('GET', 'search', { params: ask.params });
    if (mine !== searchSeq) return;
    const answer = res.status === 200 ? searchAnswer(res.body) : null;
    if (!answer) {
      msg.textContent = t('error');
      showSoldLine(0);
      return;
    }
    const found = answer.items;
    msg.textContent = found.length || answer.soldHidden ? '' : t('noResults');
    showSoldLine(answer.soldHidden);
    // A queued record found: the queue gets its fresh snapshot, with when it went up (0.7.9).
    if (found.some((s) => s && inQueue(stickerQueue, s.id))) {
      stickerQueue = refreshSnaps(stickerQueue, found, { keep: true });
      saveQueue();
    }
    ul.replaceChildren(
      ...found.map((s) => {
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
// since (0.7.6): { preset: 'hour'|'today'|'at', from: ms }, only the records put on Discogs since then;
// perRecord: 'one' or 'all' copies per record then; counts: the −/+ of a record on top of that.
// changedPartial (0.7.6): the server stopped counting after its time budget, so there may be more ("12+").
// dropped (0.7.6): rows that left the list in place since its last page (afterRowMark(), nextPage()).
// next (0.7.7): the record "Load more" goes on after, 0 when that was all (addPage(), hasMore()).
const stickers = { loaded: false, busy: false, format: 'LP', missing: true, changed: false, changedCount: 0, changedPartial: false, q: '', page: 0, items: [], total: 0, dropped: 0, next: null, since: null, perRecord: 'all', counts: new Map() };
let stickerTimer = 0;
let stickerSeq = 0;
let countSeq = 0;
/** Since mode loads the whole list, so "Print all" covers it: pages of 100, this many at most (then Load more). */
const SINCE_PAGES = 10;

// The sticker queue and the last print job (0.7.6), kept on this phone for this shop (sticker-queue.js).
const QUEUE_KEY = storageKey('sticker-queue', C.homeUrl);
const JOB_KEY = storageKey('print-job', C.homeUrl);
let stickerQueue = [];
let printJob = null;
let notKeptSaid = false;

function localStore() {
  try {
    return window.localStorage;
  } catch (e) {
    return null; // blocked by the browser
  }
}

/** Saved at every change. A browser that keeps nothing is said once; the queue then lasts until the app closes. */
function keep(key, value) {
  if (saveJSON(localStore(), key, value) || notKeptSaid) return;
  notKeptSaid = true;
  toast(t('queueNotKept'), 'warn');
}

function saveQueue() {
  keep(QUEUE_KEY, stickerQueue);
  renderQueueBar();
}

// Sold records in Search (0.8.1): hidden unless this setting shows them, kept on this phone for this shop.
const SHOW_SOLD_KEY = storageKey('show-sold', C.homeUrl);
let showSold = readShowSold();
// The search whose sold records "Show" brought in: for that search only, until the words change.
let soldShownFor = '';

function readShowSold() {
  return loadFlag(localStore(), SHOW_SOLD_KEY);
}

/** The app's settings (0.8.1), behind the gear: for now whether Search shows sold records. */
function openSettings() {
  const box = h('input', { class: 'switch', type: 'checkbox', role: 'switch', checked: showSold });
  box.addEventListener('change', () => {
    showSold = box.checked;
    saveJSON(localStore(), SHOW_SOLD_KEY, showSold); // not kept: it lasts until the app closes
    const q = $('#search-q').value;
    if (q.trim().length >= 2) doSearch(q);
  });
  openSheet(
    [
      h('h2', { class: 'card-title', id: 'sheet-title' }, t('settings')),
      h('label', { class: 'check switch-row' }, h('span', null, t('showSold')), box),
      h('p', { class: 'muted settings-hint' }, t('showSoldHint')),
      C.canFetch ? h('h3', { class: 'settings-head' }, t('stickerShop')) : null,
      C.canFetch ? h('button', { class: 'btn settings-open', type: 'button', onclick: openStickerSettings }, t('stickerOpen')) : null,
      h('div', { class: 'actions' }, h('button', { class: 'btn', type: 'button', onclick: closeSheet }, t('close'))),
    ].filter(Boolean),
    'settings'
  );
}

/**
 * What is on the sticker (0.8.2), for the whole shop: shop managers only,
 * the server checks that too. Every change asks the server for that sticker
 * as a picture (drawn as the PDF is) once the taps settle; Save keeps it
 * for every phone and every PDF from then on.
 */
let stickerSet = null; // the open sticker settings: { layout, price, sample, samples, url, timer, seq, saving, els }
const PRICE_CHOICES = [
  ['none', 'stickerPriceNone'],
  ['shop', 'stickerPriceShop'],
  ['discogs', 'stickerPriceDiscogs'],
];

async function openStickerSettings() {
  if (stickerSet && stickerSet.url) URL.revokeObjectURL(stickerSet.url);
  const st = { layout: normalizeLayout(null), price: 'none', sample: 0, samples: 1, url: '', timer: 0, seq: 0, saving: false, els: null };
  stickerSet = st;
  const head = h('h2', { class: 'card-title', id: 'sheet-title' }, t('stickerHeading'));
  const close = h('div', { class: 'actions' }, h('button', { class: 'btn', type: 'button', onclick: closeSheet }, t('close')));
  if (!navigator.onLine) {
    openSheet([head, h('p', { class: 'note note-info' }, t('stickerOffline')), close], 'sticker');
    return;
  }
  openSheet([head, h('p', { class: 'muted' }, '…'), close], 'sticker');
  let res = null;
  try {
    res = await apiAuth('GET', 'sticker-layout');
  } catch (e) {
    res = null;
  }
  if (stickerSet !== st || sheetKind !== 'sticker') return;
  if (!res || res.status !== 200 || !res.body) {
    closeSheet();
    toast(navigator.onLine ? t('error') : t('stickerOffline'), 'bad');
    return;
  }
  st.layout = normalizeLayout(res.body.layout);
  st.price = PRICE_CHOICES.some(([v]) => v === res.body.price) ? res.body.price : 'none';
  renderStickerSettings(st);
  loadStickerPreview(st);
}

/** A row of chips of which one is chosen, as "Stickers per record". */
function chipChoice(label, choices, current, onPick) {
  const chips = choices.map(([value, text]) => {
    const chip = h('button', { type: 'button', class: 'chip', role: 'radio', 'aria-checked': String(value === current) }, text);
    chip.addEventListener('click', () => {
      chips.forEach((c) => c.setAttribute('aria-checked', String(c === chip)));
      onPick(value);
    });
    return chip;
  });
  return h('div', { class: 'segmented', role: 'radiogroup', 'aria-label': label }, chips);
}

function renderStickerSettings(st) {
  const changed = () => {
    clearTimeout(st.timer);
    st.timer = setTimeout(() => loadStickerPreview(st), 250);
  };
  const lines = chipChoice(t('stickerTitleLine'), [[1, t('stickerLines1')], [2, t('stickerLines2')]], st.layout.title_lines, (n) => {
    st.layout = { ...st.layout, title_lines: n };
    changed();
  });
  lines.classList.add('sticker-lines');
  lines.hidden = !st.layout.title;
  const sw = (key, label) => {
    const box = h('input', { class: 'switch', type: 'checkbox', role: 'switch', checked: st.layout[key] });
    box.addEventListener('change', () => {
      st.layout = { ...st.layout, [key]: box.checked };
      if (key === 'title') lines.hidden = !box.checked;
      changed();
    });
    return h('label', { class: 'check switch-row' }, h('span', null, label), box);
  };
  const els = {
    img: h('img', { class: 'sticker-img', alt: t('stickerHeading') }),
    size: h('p', { class: 'muted sticker-size' }, '…'),
    count: h('span', { class: 'muted' }, ''),
    prev: h('button', { class: 'btn btn-small', type: 'button', 'aria-label': t('stickerPrev') }, '‹'),
    next: h('button', { class: 'btn btn-small', type: 'button', 'aria-label': t('stickerNext') }, '›'),
    offline: h('p', { class: 'note note-info', hidden: true }, t('stickerOffline')),
    save: h('button', { class: 'btn btn-primary', type: 'button' }, t('stickerSave')),
  };
  st.els = els;
  const step = (dir) => {
    st.sample = stepSample(st.sample, st.samples, dir);
    loadStickerPreview(st);
  };
  els.prev.addEventListener('click', () => step(-1));
  els.next.addEventListener('click', () => step(1));
  els.save.addEventListener('click', () => saveStickerLayout(st));
  const price = chipChoice(t('stickerPrice'), PRICE_CHOICES.map(([v, key]) => [v, t(key)]), st.price, (v) => {
    st.price = v;
    changed();
  });
  openSheet(
    [
      h('h2', { class: 'card-title', id: 'sheet-title' }, t('stickerHeading')),
      h('div', { class: 'sticker-preview' }, els.img),
      els.size,
      h('div', { class: 'sticker-samples' }, els.prev, els.count, els.next),
      els.offline,
      h('div', { class: 'switch-group' }, sw('title', t('stickerTitleLine'))),
      lines,
      h('div', { class: 'switch-group' }, sw('label', t('stickerLabel')), sw('format', t('stickerFormat')), sw('grade', t('stickerGrade')), sw('location', t('stickerLocation'))),
      h('div', { class: 'sticker-price' }, h('span', null, t('stickerPrice')), price),
      h('div', { class: 'actions' }, els.save, h('button', { class: 'btn', type: 'button', onclick: closeSheet }, t('close'))),
    ],
    'sticker'
  );
  stickerOnline(st);
}

/** Without a connection there is no preview and no Save; the screen says so. */
function stickerOnline(st) {
  if (!st.els) return;
  const on = navigator.onLine;
  st.els.offline.hidden = on;
  st.els.save.disabled = !on || st.saving;
}

async function loadStickerPreview(st) {
  if (stickerSet !== st || sheetKind !== 'sticker' || !st.els) return;
  stickerOnline(st);
  if (!navigator.onLine) return;
  const mine = ++st.seq; // a later change wins over a slower answer
  let res = null;
  try {
    res = await apiAuth('GET', 'sticker-preview', { params: previewParams(st.layout, st.price, st.sample) });
  } catch (e) {
    res = null;
  }
  if (stickerSet !== st || mine !== st.seq) return;
  if (!res || res.status !== 200 || !res.body || typeof res.body.svg !== 'string') {
    st.els.size.textContent = navigator.onLine ? t('error') : '';
    stickerOnline(st);
    return;
  }
  const url = URL.createObjectURL(new Blob([res.body.svg], { type: 'image/svg+xml' }));
  if (st.url) URL.revokeObjectURL(st.url);
  st.url = url;
  st.els.img.src = url;
  st.samples = Math.max(1, Number(res.body.samples) || 1);
  st.sample = Math.max(0, Number(res.body.sample) || 0);
  st.els.size.textContent = `${sizeText(res.body.length_mm, C.locale)} · ${t('perRoll', res.body.per_roll)}`;
  st.els.count.textContent = t('stickerSample', st.sample + 1, st.samples);
  st.els.prev.disabled = st.samples < 2;
  st.els.next.disabled = st.samples < 2;
}

async function saveStickerLayout(st) {
  if (st.saving) return;
  if (!navigator.onLine) {
    stickerOnline(st);
    return;
  }
  st.saving = true;
  stickerOnline(st);
  let res = null;
  try {
    res = await apiAuth('POST', 'sticker-layout', { body: { layout: st.layout, price: st.price } });
  } catch (e) {
    res = null;
  }
  st.saving = false;
  if (!res || res.status !== 200 || !res.body || !res.body.layout) {
    stickerOnline(st);
    toast(t('stickerSaveFailed'), 'bad');
    return;
  }
  pdfReady.drop(() => true); // PDFs fetched ahead carry the old sticker
  stickersChanged(); // the Stickers list shows the price each sticker gets now
  toast(t('stickerSaved'), 'good');
  if (stickerSet === st && sheetKind === 'sticker') closeSheet();
}

window.addEventListener('online', () => {
  if (stickerSet && sheetKind === 'sticker') loadStickerPreview(stickerSet);
});
window.addEventListener('offline', () => {
  if (stickerSet && sheetKind === 'sticker') stickerOnline(stickerSet);
});

/** The line under the search field that says how many sold records were left out, with its "Show". */
function showSoldLine(n) {
  $('#search-sold-text').textContent = soldHiddenText(t, n);
  $('#search-sold').hidden = !n;
}

function saveJob() {
  keep(JOB_KEY, printJob);
  renderJobRow();
}

function stickersText(n) {
  return t(n === 1 ? 'stickerOne' : 'stickerMany', n);
}

/** A moment as the app shows it: the time when it is today, else the date and the time. */
function whenText(ms) {
  if (sameDay(ms, Date.now())) return clock(ms);
  try {
    return new Date(ms).toLocaleString(String(C.locale || 'en').replace('_', '-'), { day: '2-digit', month: '2-digit', hour: '2-digit', minute: '2-digit' });
  } catch (e) {
    return new Date(ms).toISOString().slice(0, 16).replace('T', ' ');
  }
}

async function loadStickers(reset) {
  if (reset) {
    stickers.page = 0;
    stickers.items = [];
    stickers.total = 0;
    stickers.dropped = 0;
    stickers.next = null;
  }
  stickers.loaded = true;
  stickers.busy = true;
  renderStickers();
  const mine = ++stickerSeq; // a newer search or filter wins over a slower answer
  try {
    const page = nextPage(stickers, 100);
    const params = { format: stickers.format, missing_sticker: stickers.missing ? '1' : '0', page, per_page: 100 };
    if (stickers.next > 0) params.after = stickers.next;
    if (stickers.since) params.since = new Date(stickers.since.from).toISOString();
    else if (stickers.changed) params.price_changed = '1';
    if (stickers.q.length >= 2) params.q = stickers.q;
    const res = await apiAuth('GET', 'products', { params });
    if (mine !== stickerSeq) return;
    if (res.status !== 200 || !res.body || !Array.isArray(res.body.items)) throw new Error(String(res.status));
    Object.assign(stickers, addPage(stickers, page, res.body));
    if (typeof res.body.changed === 'number') {
      stickers.changedCount = res.body.changed;
      stickers.changedPartial = !!res.body.changed_partial;
    }
    // The "changed price" count on the first page, as a request of its own (0.7.6).
    if (stickers.page === 1 && !stickers.since && !stickers.changed) loadChangedCount();
    res.body.items.forEach((s) => stores.products.put(s));
    // A queued record in this list: the queue shows its fresh price, stock and location.
    if (res.body.items.some((s) => inQueue(stickerQueue, s.id))) {
      stickerQueue = refreshSnaps(stickerQueue, res.body.items);
      saveQueue();
    }
    const more = !!stickers.since && hasMore(stickers) && stickers.page < SINCE_PAGES;
    stickers.busy = more;
    renderStickers();
    if (more) loadStickers(false);
  } catch (e) {
    if (mine !== stickerSeq) return;
    stickers.loaded = false;
    stickers.busy = false;
    // A since list that loaded only in part is not offered as "Print all" (0.7.6).
    Object.assign(stickers, afterLoadFailure(stickers));
    renderStickerCount();
    $('#sticker-list').replaceChildren(h('li', { class: 'muted' }, navigator.onLine ? t('error') : t('needOnline')));
  }
}

/**
 * How many stickers changed price since printing (0.7.3), asked on its own
 * since 0.7.6: on a shop with thousands of priced stickers the count is
 * slow, and a count that fails or comes late must not take the list down.
 */
async function loadChangedCount() {
  const mine = ++countSeq;
  const params = { format: stickers.format, count_only: '1' };
  if (stickers.q.length >= 2) params.q = stickers.q;
  try {
    const res = await apiAuth('GET', 'products', { params });
    if (mine !== countSeq || res.status !== 200 || !res.body || typeof res.body.changed !== 'number') return;
    stickers.changedCount = res.body.changed;
    stickers.changedPartial = !!res.body.changed_partial;
    renderChangedCount();
  } catch (e) {
    /* only a hint: the list stays as it is */
  }
}

/** "Only changed price (12)"; "12+" when the server stopped counting. */
function renderChangedCount() {
  const n = stickers.changedCount;
  $('#changed-row').hidden = !!stickers.since || (!stickers.changed && n === 0);
  $('#changed-count').textContent = n > 0 ? `${n}${stickers.changedPartial ? '+' : ''}` : '';
}

function renderStickers() {
  const since = stickers.since;
  for (const chip of document.querySelectorAll('.chip[data-format]')) chip.setAttribute('aria-checked', String(chip.dataset.format === stickers.format));
  for (const chip of document.querySelectorAll('.chip[data-since]')) chip.setAttribute('aria-checked', String(chip.dataset.since === (since ? since.preset : '')));
  $('#since-at').hidden = !since || since.preset !== 'at';
  const info = $('#since-info');
  info.hidden = !since;
  info.textContent = since ? `${t('sinceFrom', whenText(since.from))} ${t('sinceNote')}` : '';
  const per = $('#per-record');
  per.hidden = !since;
  per.replaceChildren(
    since
      ? perRecordChoice(stickers.perRecord, (rule) => {
          stickers.perRecord = rule;
          stickers.counts.clear();
          renderStickers();
        })
      : ''
  );
  $('#only-missing').checked = stickers.missing && !stickers.changed;
  $('#only-changed').checked = stickers.changed;
  renderChangedCount();
  const ul = $('#sticker-list');
  if (stickers.loaded && stickers.page > 0 && !stickers.items.length) {
    ul.replaceChildren(h('li', { class: 'empty' }, stickers.q.length >= 2 ? t('noResults') : t('listEmpty')));
  } else {
    const queued = new Set(stickerQueue.map((e) => e.id));
    ul.replaceChildren(...stickers.items.map((s) => (since ? sinceRow(s) : tickRow(s, queued.has(s.id)))));
  }
  $('#load-more').hidden = !hasMore(stickers) || stickers.busy;
  renderStickerCount();
  renderJobRow();
}

/** Title, the Stickers line (label / location · format · grading), both prices and the hints of a record. */
function stickerMain(s, extra) {
  const sub = [stickerListLine(s, t, C.locale), extra].filter(Boolean).join(' · ');
  const hints = [s.sticker_price_fallback ? t('shopPriceUsed') : '', s.sticker_price_changed ? t('priceChanged', s.sticker_price_printed) : ''].filter(Boolean);
  return h('div', { class: 'row-main' }, h('div', { class: 'row-title' }, displayName(s, t('codeOnly', s.code || s.id))), sub ? h('div', { class: 'row-sub' }, sub) : null, stickerPrices(s), hints.map((x) => h('div', { class: 'row-hint' }, x)));
}

/** A row to tick: ticked = in the sticker queue, which keeps it through other searches and filters (0.7.6). */
function tickRow(s, queued) {
  const box = h('input', { type: 'checkbox', class: 'select', checked: queued });
  box.addEventListener('change', () => {
    stickerQueue = box.checked ? addToQueue(stickerQueue, snapshot(s)) : removeFromQueue(stickerQueue, s.id);
    saveQueue();
    renderStickerCount();
  });
  return h('li', null, h('label', { class: 'row' }, box, thumb(s.image), stickerMain(s)), rowStickerAction(s));
}

/**
 * "Has a sticker" / "No sticker after all" under a row of the Stickers list
 * (0.7.6, wish 1c). Outside the row's label, so the tap does not tick it.
 */
function rowStickerAction(s) {
  const mark = stickerMark(s);
  return h('div', { class: 'row-actions' }, h('button', { class: 'btn btn-small', type: 'button', onclick: (e) => markRowSticker(s, e.currentTarget) }, t(mark.label)));
}

/**
 * The row's sticker button. A list to tick shows the new mark in place, so
 * the pages loaded with "Load more" stay (0.7.6). A since list loads again
 * as a whole, as does a list with a page loading during the mark: the
 * server may have cut that page before or after the mark.
 */
async function markRowSticker(s, button) {
  const mark = stickerMark(s);
  if (mark.ask && !window.confirm(t('noStickerAsk'))) return;
  button.disabled = true;
  const quiet = !stickers.busy;
  const seq = stickerSeq;
  const done = await markSticker([s.id], mark.printed, false);
  if (!done || !done.ids.includes(s.id)) {
    button.disabled = false;
    return;
  }
  if (view !== 'stickers' || stickers.since || !quiet || stickers.busy || seq !== stickerSeq) {
    stickersChanged();
    return;
  }
  stores.products.put(markedRow(s, done.printed));
  Object.assign(stickers, afterRowMark(stickers, s.id, done.printed));
  renderStickers();
  if (!stickers.changed && s.sticker_price_changed) loadChangedCount();
  if (!stickers.items.length && stickers.total > 0) loadStickers(false);
}

/** Stickers for a record in since mode: its own −/+, else 1 or all copies. */
function sinceCount(s) {
  return stickers.counts.has(s.id) ? stickers.counts.get(s.id) : copiesOf(s, stickers.perRecord);
}

function sinceTotal() {
  return stickers.items.reduce((n, s) => n + sinceCount(s), 0);
}

/** A row in since mode: when it was listed, and − n + (0 leaves it out of this print). */
function sinceRow(s) {
  const listed = Date.parse(s.listed || '');
  const row = h('div', { class: 'row' }, thumb(s.image), stickerMain(s, Number.isNaN(listed) ? '' : t('listedAt', whenText(listed))));
  const n = sinceCount(s);
  row.classList.toggle('row-off', n === 0);
  row.append(
    stepper(n, 0, (next) => {
      stickers.counts.set(s.id, next);
      row.classList.toggle('row-off', next === 0);
      renderStickerCount();
    })
  );
  return h('li', null, row, rowStickerAction(s));
}

/** − n + for the stickers of one record. */
function stepper(value, min, onChange) {
  let n = clampCount(value, min);
  const out = h('output', { class: 'count' }, String(n));
  const less = h('button', { class: 'step', type: 'button', 'aria-label': t('fewer') }, '−');
  const more = h('button', { class: 'step', type: 'button', 'aria-label': t('more') }, '+');
  const show = () => {
    out.textContent = String(n);
    less.disabled = n <= min;
    more.disabled = n >= MAX_COUNT;
  };
  const step = (d) => {
    n = clampCount(n + d, min);
    show();
    onChange(n);
  };
  less.addEventListener('click', (e) => {
    e.preventDefault();
    step(-1);
  });
  more.addEventListener('click', (e) => {
    e.preventDefault();
    step(1);
  });
  show();
  return h('div', { class: 'stepper', role: 'group', 'aria-label': t('perRecord') }, less, out, more);
}

/** "Stickers per record: 1 | All copies". */
function perRecordChoice(current, onPick) {
  const chips = [
    ['one', t('perRecordOne')],
    ['all', t('perRecordAll')],
  ].map(([rule, label]) => h('button', { type: 'button', class: 'chip', role: 'radio', 'aria-checked': String(rule === current), onclick: () => onPick(rule) }, label));
  return h('div', { class: 'per-record' }, h('span', null, t('perRecord')), h('div', { class: 'segmented', role: 'radiogroup', 'aria-label': t('perRecord') }, chips));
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
  const all = $('#select-all');
  const count = $('#sticker-count');
  all.hidden = !!stickers.since;
  if (stickers.since) {
    const shown = stickers.items.length < stickers.total ? t('shownOf', stickers.items.length, stickers.total) : recordsText(stickers.total);
    count.textContent = stickers.total ? `${shown} · ${stickersText(sinceTotal())}` : '';
  } else {
    count.textContent = stickers.total ? t('shownOf', stickers.items.length, stickers.total) : '';
    all.textContent = allChosen() ? t('selectNone') : t('selectAll');
  }
  renderQueueBar();
}

/** The bottom of the Stickers tab: "Print all N" in since mode, else "Queue: N stickers · View · Print · Clear". */
function renderQueueBar() {
  const all = $('#print-all');
  const bar = $('#queue-bar');
  renderSearchQueueBar();
  if (stickers.since) {
    const n = sinceTotal();
    bar.hidden = true;
    all.hidden = false;
    all.textContent = t('printAllN', n);
    all.disabled = n === 0 || stickers.busy;
    return;
  }
  all.hidden = true;
  bar.hidden = stickerQueue.length === 0;
  $('#queue-count').textContent = t('queueN', stickersText(totalStickers(stickerQueue)));
}

/** The bottom of Search (0.7.6): "Queue: N stickers · Print all N · View", so search, add and print go on there. */
function renderSearchQueueBar() {
  const bar = $('#search-queue-bar');
  if (!bar) return; // a shell saved before 0.7.6's rebuild has no such bar
  const n = totalStickers(stickerQueue);
  bar.hidden = stickerQueue.length === 0;
  $('#search-queue-count').textContent = t('queueN', stickersText(n));
  $('#search-queue-print').textContent = t('printAllN', n);
}

/** Every record shown is in the queue. */
function allChosen() {
  return stickers.items.length > 0 && stickers.items.every((s) => inQueue(stickerQueue, s.id));
}

/** Select all: every record shown into the queue; select none: every record shown out of it. The queue prints newest first (queueOrder()). */
function toggleAll() {
  if (allChosen()) {
    const shown = new Set(stickers.items.map((s) => s.id));
    stickerQueue = stickerQueue.filter((e) => !shown.has(e.id));
  } else {
    stickerQueue = addAllToQueue(stickerQueue, stickers.items);
  }
  saveQueue();
  renderStickers();
}

/** "Last hour", "Today", "From…" (a date and time) or "Any time" (0.7.6). */
function setSince(preset) {
  if (!preset) {
    stickers.since = null;
  } else {
    let from = sinceStart(preset);
    const field = $('#since-at');
    if (preset === 'at') {
      if (parseLocalInput(field.value) === null) {
        const d = new Date();
        d.setMinutes(0, 0, 0); // this hour, to change
        field.value = toLocalInput(d.getTime());
      }
      from = parseLocalInput(field.value);
    }
    if (!stickers.since) {
      // "Print everything since": every format, only records without a sticker yet.
      stickers.format = 'all';
      stickers.missing = true;
      stickers.changed = false;
    }
    stickers.since = { preset, from };
    stickers.perRecord = 'all';
    stickers.counts.clear();
  }
  loadStickers(true);
  if (preset === 'at') {
    try {
      $('#since-at').showPicker();
    } catch (e) {
      $('#since-at').focus();
    }
  }
}

// ------------------------------------------------------ queue, print jobs

/** The queue on its own: every record in it, its −/+, "Has a sticker" and Remove. */
function openQueue() {
  const body = [h('h2', { class: 'card-title', id: 'sheet-title' }, t('queueTitle'))];
  const close = h('button', { class: 'btn', type: 'button', onclick: closeSheet }, t('close'));
  if (!stickerQueue.length) {
    body.push(h('p', { class: 'empty' }, t('queueEmpty')), h('div', { class: 'actions' }, close));
    openSheet(body, 'queue');
    return;
  }
  const print = h('button', { class: 'btn btn-primary btn-huge', type: 'button', onclick: () => startJob('queue') });
  const showTotal = () => {
    print.textContent = t('printAllN', totalStickers(stickerQueue));
  };
  body.push(
    perRecordChoice(null, (rule) => {
      stickerQueue = setAllCounts(stickerQueue, rule);
      saveQueue();
      openQueue();
    })
  );
  // In the order it prints: the record listed last first, however it was ticked (0.7.9).
  const rows = queueOrder(stickerQueue).map((e) => {
    const sub = stickerListLine(e.snap, t, C.locale);
    const tools = h(
      'div',
      { class: 'row-tools' },
      stepper(e.count, 1, (n) => {
        stickerQueue = setQueueCount(stickerQueue, e.id, n);
        saveQueue();
        showTotal();
      }),
      h('button', { class: 'btn btn-small', type: 'button', onclick: (ev) => queueHasSticker(e.id, ev.currentTarget) }, t('hasSticker')),
      h('button', { class: 'btn btn-small', type: 'button', onclick: () => leaveQueue(e.id) }, t('remove'))
    );
    return h('li', null, h('div', { class: 'row' }, thumb(e.snap.image), h('div', { class: 'row-main' }, h('div', { class: 'row-title' }, displayName(e.snap, t('codeOnly', e.snap.code || e.id))), sub ? h('div', { class: 'row-sub' }, sub) : null, stickerPrices(e.snap), tools)));
  });
  body.push(h('ul', { class: 'list sheet-list' }, rows));
  showTotal();
  body.push(h('div', { class: 'actions actions-sticky' }, print, h('button', { class: 'btn', type: 'button', onclick: clearQueue }, t('clearQueue')), close));
  keepScroll('queue', () => openSheet(body, 'queue'));
}

/** Re-render a sheet of the same kind without jumping back to its top. */
function keepScroll(kind, render) {
  const card = $('.sheet-card');
  const top = sheetOpen && sheetKind === kind ? card.scrollTop : 0;
  render();
  card.scrollTop = top;
}

function leaveQueue(id) {
  stickerQueue = removeFromQueue(stickerQueue, id);
  saveQueue();
  if (view === 'stickers') renderStickers();
  openQueue();
}

/** "Has a sticker" in the queue (1c): marked like a print, and out of the queue. */
async function queueHasSticker(id, button) {
  button.disabled = true;
  const done = await markSticker([id], true);
  if (!done || !done.ids.includes(id)) {
    button.disabled = false;
    return;
  }
  stickerQueue = removeFromQueue(stickerQueue, id);
  saveQueue();
  if (sheetOpen && sheetKind === 'queue') openQueue();
}

/** Never by itself after a print (a paper jam must not lose the queue): only on purpose. */
function clearQueue() {
  if (!stickerQueue.length || !window.confirm(t('clearQueueAsk'))) return;
  stickerQueue = [];
  saveQueue();
  toast(t('queueCleared'), 'good');
  if (view === 'stickers') renderStickers();
  if (sheetOpen && sheetKind === 'queue') closeSheet();
  else if (sheetOpen && sheetKind === 'job') openJob();
}

/** The card's "Add to sticker queue" / "Remove from sticker queue". */
function cardQueue(s, on) {
  stickerQueue = on ? addToQueue(stickerQueue, snapshot(s)) : removeFromQueue(stickerQueue, s.id);
  saveQueue();
  if (view === 'stickers') renderStickers();
  toast(on ? t('addedToQueue', stickersText(totalStickers(stickerQueue))) : t('removedFromQueue'), 'good');
  if (onCard(s.id)) drawCard();
}

/** A numbered print job out of the queue or the since list, the record listed last first (0.7.9); it replaces the last one. */
function startJob(source) {
  const entries = source === 'since' ? printOrder(stickers.items).map((s) => ({ id: s.id, count: sinceCount(s), snap: snapshot(s) })) : queueOrder(stickerQueue);
  const job = createJob(entries, { source });
  if (!job.ids.length) return;
  if (printJob && !jobFinished(printJob) && !window.confirm(t('jobReplaceAsk', printJob.done, printJob.ids.length))) return;
  printJob = job;
  saveJob();
  openJob();
}

function renderJobRow() {
  const row = $('#job-open');
  row.hidden = !printJob;
  if (!printJob) return;
  const n = printJob.ids.length;
  row.textContent = jobFinished(printJob) ? t('jobRowDone', whenText(printJob.createdAt), n) : t('jobRow', whenText(printJob.createdAt), printJob.done, n);
}

/**
 * The print job (1b', 1f): one numbered line per sticker with its grading,
 * location and prices. Tap the last sticker that came out right, then
 * continue from the next one, or mark everything up to it as printed.
 * sel: the number tapped, or null.
 */
function openJob(sel = null) {
  const job = printJob;
  if (!job || !job.ids.length) {
    closeSheet();
    return;
  }
  const n = job.ids.length;
  const finished = jobFinished(job);
  const status = finished ? t('jobDone', stickersText(n)) : `${job.done ? `${t('jobProgress', job.done, n)} ` : ''}${t('jobHint')}`;
  const list = h(
    'ol',
    { class: 'list job-list' },
    job.ids.map((id, i) => {
      const k = i + 1;
      const snap = job.snaps[String(id)] || { id };
      const sub = jobLine(snap, t);
      return h(
        'li',
        null,
        h(
          'button',
          { type: 'button', class: `row job-line${k <= job.done ? ' is-done' : ''}${k === sel ? ' is-sel' : ''}`, 'aria-pressed': String(k === sel), onclick: () => openJob(k === sel ? null : k) },
          h('span', { class: 'job-nr' }, String(k)),
          h('div', { class: 'row-main' }, h('div', { class: 'row-title' }, displayName(snap, t('codeOnly', snap.code || id))), sub ? h('div', { class: 'row-sub' }, sub) : null)
        )
      );
    })
  );
  const actions = [];
  if (sel !== null) {
    if (sel < n) {
      const rest = portion(job, sel);
      actions.push(h('button', { class: 'btn btn-primary btn-huge', type: 'button', onclick: () => printPortion(sel) }, t('continueFrom', rest.start, stickersText(rest.ids.length))));
      prefetchSoon(rest.ids);
    }
    actions.push(
      h('button', {
        class: 'btn',
        type: 'button',
        onclick: (e) => {
          e.currentTarget.disabled = true;
          markUpTo(sel);
        },
      }, t('upToFine', sel))
    );
  } else if (!finished) {
    const next = portion(job, job.done);
    let label = t('printAllN', n);
    if (job.done > 0) label = t('continueFrom', next.start, stickersText(next.ids.length));
    else if (next.end < n) label = t('printFromTo', next.start, next.end);
    actions.push(h('button', { class: 'btn btn-primary btn-huge', type: 'button', onclick: () => printPortion(job.done) }, label));
    prefetchPdf(next.ids, true); // ready before the tap, so iOS opens its print sheet at once
  } else if (job.source === 'queue' && stickerQueue.length) {
    actions.push(h('button', { class: 'btn btn-primary', type: 'button', onclick: clearQueue }, t('clearQueue')));
  }
  actions.push(h('button', { class: 'btn', type: 'button', onclick: removeJob }, t('jobRemove')));
  actions.push(h('button', { class: 'btn', type: 'button', onclick: closeSheet }, t('close')));
  const body = [h('h2', { class: 'card-title', id: 'sheet-title' }, t('jobTitle', stickersText(n))), h('p', { class: 'job-status muted' }, status)];
  if (lengthChanged(job)) body.push(h('p', { class: 'note note-warn' }, t('lengthChanged', mmText(job.length, C.locale), mmText(job.lengthNow, C.locale))));
  if (n > MAX_PER_PDF && !finished) body.push(h('p', { class: 'note note-info' }, t('portionNote', MAX_PER_PDF)));
  body.push(list, h('div', { class: 'actions actions-sticky' }, actions));
  keepScroll('job', () => openSheet(body, 'job'));
}

/** One PDF from sticker from + 1 on, at most MAX_PER_PDF. */
function printPortion(from) {
  const job = printJob;
  if (!job) return;
  const part = portion(job, from);
  if (!part.ids.length) return;
  printPdf(part.ids, {
    repeats: true,
    title: t('printFromTo', part.start, part.end),
    after: () => askRange(job.id, part),
    gone: jobGone,
    back: () => openJob(),
    onPdf: (blob) => noteLength(job.id, blob),
  });
}

/**
 * The length a print job's PDF said (0.8.2): kept on the job. A length other
 * than the job's previous PDF is said at once (the paper size has to follow);
 * the job screen keeps the note only once stickers of the old length came out.
 */
function noteLength(jobId, blob) {
  if (!printJob || printJob.id !== jobId || !blob || !blob.lengthMm) return;
  const before = printJob.lengthNow;
  printJob = withLength(printJob, blob.lengthMm);
  saveJob();
  const change = lengthToast(before, printJob);
  if (change) toast(t('lengthChanged', mmText(change.from, C.locale), mmText(change.to, C.locale)), 'warn');
}

async function askRange(jobId, part) {
  // Give the print dialog a moment before asking.
  await new Promise((r) => setTimeout(r, 400));
  if (!printJob || printJob.id !== jobId) return;
  if (window.confirm(t('rangeAsk', part.start, part.end))) await markUpTo(part.end);
  else openJob(); // tap the last sticker that came out right
}

/**
 * "Everything up to no. k printed fine": the records all of whose stickers
 * are within 1..k get the mark a confirmed print gives (stickers/printed),
 * in requests of at most 200 records; the job remembers k.
 */
async function markUpTo(k) {
  const job = printJob;
  if (!job) return;
  const ids = toMark(job, k);
  const marked = [];
  if (ids.length) {
    if (!navigator.onLine) {
      toast(t('needOnline'), 'warn');
      openJob(k);
      return;
    }
    try {
      for (const part of chunk(ids, MAX_PER_PDF)) {
        const res = await apiAuth('POST', 'stickers/printed', { body: { ids: part } });
        if (res.status !== 200 || !res.body || !Array.isArray(res.body.ids)) throw new Error(String(res.status));
        marked.push(...part); // what the server left out (gone, or a draft for a helper) has nothing to mark
        noteMarked(res.body.ids, res.body.printed || null);
      }
    } catch (e) {
      if (printJob && printJob.id === job.id) {
        printJob = withDone(job, job.done, marked);
        saveJob();
      }
      toast(t('error'), 'bad');
      openJob(k);
      return;
    }
  }
  if (!printJob || printJob.id !== job.id) return;
  printJob = withDone(job, k, marked);
  saveJob();
  toast(t('markedUpTo', k), 'good');
  if (ids.length) stickersChanged();
  openJob();
}

/** The server marked records: the queue shows their sticker date. */
function noteMarked(ids, printed) {
  const set = new Set(ids);
  if (!stickerQueue.some((e) => set.has(e.id))) return;
  stickerQueue = stickerQueue.map((e) => (set.has(e.id) ? { ...e, snap: { ...e.snap, sticker_printed: printed } } : e));
  saveQueue();
}

/** Records the PDF could not be made for (gone from the shop): out of the job and the queue, the numbers close up. */
function jobGone(ids) {
  if (!printJob) return;
  printJob = dropRecords(printJob, ids);
  if (!printJob.ids.length) printJob = null;
  saveJob();
  stickerQueue = stickerQueue.filter((e) => !ids.includes(e.id));
  saveQueue();
  if (view === 'stickers') renderStickers();
  toast(t('jobGone', recordsText(ids.length)), 'warn');
  if (printJob) openJob();
  else closeSheet();
}

function removeJob() {
  if (printJob && !jobFinished(printJob) && !window.confirm(t('jobRemoveAsk'))) return;
  printJob = null;
  saveJob();
  closeSheet();
}

/**
 * Phones: an installed iOS web app does not share cookies with Safari, so the
 * PDF is fetched here (with the nonce) and handed to the share sheet, which
 * has "Print" (AirPrint). iOS only opens that sheet right after a tap, so the
 * sheet is opened at once when the PDF is already here (a single sticker is
 * fetched while its card is open, a print job's next PDF while the job is
 * shown) or arrives quickly; only when iOS refuses because the fetch took too
 * long does a "Print sticker" button appear for a fresh tap (one tap instead
 * of two). A print job is one PDF per portion of at most 200, not a print
 * per record: fewer AirPrint jobs that can hang.
 * Desktop: open the PDF in a new tab and print from there.
 */
const pdfReady = fetchedAhead(60_000); // by pdfKey(): fetched ahead for the share sheet
let prefetchTimer = 0;

function usesShare() {
  const coarse = window.matchMedia && window.matchMedia('(pointer: coarse)').matches;
  return coarse && !!navigator.canShare;
}

/** repeats (0.7.6): the ids as given, order and copies, one page each (a print job). */
function pdfParams(ids, repeats) {
  const params = { ids: ids.join(','), _wpnonce: nonce };
  if (repeats) params.repeats = '1';
  return params;
}

function pdfKey(ids, repeats) {
  return `${repeats ? 'r:' : ''}${ids.join(',')}`;
}

async function fetchPdf(ids, repeats = false) {
  const pdf = () => fetchWithTimeout(apiUrl('stickers.pdf', pdfParams(ids, repeats)), { credentials: 'same-origin', cache: 'no-store' }, PDF_TIMEOUT_MS);
  let res = await pdf();
  if ((res.status === 401 || res.status === 403) && (await refreshNonce())) res = await pdf();
  if (res.status === 409) {
    // A print job with records that are gone: the server names them (RTFS_Rest::pdf_rows()).
    let body = null;
    try {
      body = await res.json();
    } catch (e) {
      body = null;
    }
    const gone = body && body.data && Array.isArray(body.data.ids) ? body.data.ids.map(Number).filter((id) => id > 0) : [];
    if (gone.length) throw Object.assign(new Error(t('jobGone', recordsText(gone.length))), { gone });
  }
  if (!res.ok) throw new Error(`HTTP ${res.status}`);
  const blob = await res.blob();
  blob.lengthMm = res.headers.get('X-RecordToko-Sticker-Length'); // 0.8.2: "26.0"; null from an older server
  return blob;
}

function prefetchPdf(ids, repeats = false) {
  const key = pdfKey(ids, repeats);
  if (!usesShare() || !navigator.onLine || pdfReady.has(key)) return;
  // One print job's PDF ahead at a time: each is up to 200 pages.
  if (repeats) pdfReady.drop((k) => k.startsWith('r:'));
  pdfReady.put(key, fetchPdf(ids, repeats));
}

/** A tapped number's PDF ahead, once the taps settle: one PDF per choice, not per tap. */
function prefetchSoon(ids) {
  clearTimeout(prefetchTimer);
  prefetchTimer = setTimeout(() => prefetchPdf(ids, true), 600);
}

/**
 * Prints ids as one PDF. repeats: a print job's list as given; title: the
 * fresh-tap sheet's title; after(ids): once the PDF is on its way (default:
 * ask whether it came out right); gone(ids): records the server says are
 * gone; back(): after a cancelled or failed share (default: nothing);
 * onPdf(blob): the PDF is here (0.8.2: a print job keeps its length).
 */
async function printPdf(ids, { repeats = false, title = '', after = askPrinted, gone = null, back = null, onPdf = null } = {}) {
  if (!ids.length) return;
  if (ids.length > MAX_PER_PDF) {
    toast(t('maxStickers', MAX_PER_PDF), 'warn');
    return;
  }
  const failed = (e) => {
    if (e && e.gone && gone) gone(e.gone);
    else toast(t('printFailed', (e && e.message) || e), 'bad');
  };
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
      blob = await fetchPdf(ids, repeats);
    } catch (e) {
      try { tab.close(); } catch (x) { /* already gone */ }
      failed(e);
      return;
    }
    if (onPdf) onPdf(blob);
    const url = URL.createObjectURL(new Blob([blob], { type: 'application/pdf' }));
    try {
      tab.location.href = url;
    } catch (e) {
      tab.location.href = apiUrl('stickers.pdf', pdfParams(ids, repeats));
    }
    setTimeout(() => URL.revokeObjectURL(url), 120000);
    after(ids);
    return;
  }
  const ahead = pdfReady.take(pdfKey(ids, repeats)); // used once: a later print fetches fresh data
  let blob = ahead ? ahead.blob : null;
  if (!blob) {
    try {
      // Still on its way: wait for that fetch instead of starting another.
      blob = ahead && ahead.promise ? await ahead.promise.catch(() => fetchPdf(ids, repeats)) : await fetchPdf(ids, repeats);
    } catch (e) {
      failed(e);
      return;
    }
  }
  if (onPdf) onPdf(blob);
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
      if (back) back();
      return 'done';
    }
    closeSheet();
    after(ids);
    return 'done';
  };
  if ((await share(false)) !== 'again') return;
  openSheet(
    [
      h('h2', { class: 'card-title', id: 'sheet-title' }, title || t('printN', ids.length)),
      h('div', { class: 'actions' }, h('button', { class: 'btn btn-primary btn-huge', type: 'button', onclick: () => share(true) }, t('printSticker')), h('button', { class: 'btn', type: 'button', onclick: () => { closeSheet(); if (back) back(); } }, t('cancel'))),
    ],
    'print'
  );
}

async function askPrinted(ids) {
  // Give the print dialog a moment before asking.
  await new Promise((r) => setTimeout(r, 400));
  if (!window.confirm(t('printedAsk'))) return;
  try {
    const res = await apiAuth('POST', 'stickers/printed', { body: { ids } });
    if (res.status !== 200) throw new Error(String(res.status));
    toast(t('markedPrinted'), 'good');
    if (res.body && Array.isArray(res.body.ids)) noteMarked(res.body.ids, res.body.printed || null);
    stickersChanged();
  } catch (e) {
    toast(t('error'), 'bad');
  }
}

/** Stickers were marked: the lists that show it load again (the Stickers list when it is next opened). */
function stickersChanged() {
  if (view === 'stickers') loadStickers(true);
  else stickers.loaded = false;
  if (view === 'search') doSearch($('#search-q').value);
}

/**
 * "Fetch now" (0.7.7): the shop gets the new Discogs listings right now
 * (fetch-now.js follows it), and the list shows them. Going to another tab
 * meanwhile is fine: the toast says it there too.
 */
async function fetchNow() {
  const button = $('#fetch-now');
  if (button.disabled) return; // one at a time
  if (!navigator.onLine) {
    toast(t('needOnline'), 'warn');
    return;
  }
  button.disabled = true;
  button.textContent = t('fetching');
  try {
    const outcome = await followFetch({
      press: uuid(),
      send: (press) => apiAuth('POST', 'fetch-now', { body: { press } }),
      ask: () => apiAuth('GET', 'fetch-now'),
      wait: (ms) => new Promise((resolve) => setTimeout(resolve, ms)),
      now: Date.now,
    });
    const m = fetchMessage(outcome, t);
    toast(m.text, m.tone, m.sub);
    // Nothing new is worth a look too: the order check may have added records since the list was read.
    if (outcome.result === 'done' || outcome.result === 'lost') stickersChanged();
  } finally {
    button.disabled = false;
    button.textContent = t('fetchNow');
  }
}

/**
 * "Has a sticker" / "No sticker after all" (0.7.6): the same mark as a
 * confirmed print (date, and the price on the sticker), or that mark taken
 * away. Resolves to { ids, printed } for what the server marked, or null
 * after a failure, which a toast has already said. reload false: the
 * caller shows the change itself (a row of the Stickers list).
 */
async function markSticker(ids, printed, reload = true) {
  if (!navigator.onLine) {
    toast(t('needOnline'), 'warn');
    return null;
  }
  try {
    const res = await apiAuth('POST', printed ? 'stickers/printed' : 'stickers/unprinted', { body: { ids } });
    if (res.status !== 200 || !res.body || !Array.isArray(res.body.ids)) throw new Error(String(res.status));
    if (!res.body.ids.length) {
      toast(t('notFound'), 'bad');
      return null;
    }
    toast(printed ? t('markedPrinted') : t('markedNoSticker'), 'good');
    noteMarked(res.body.ids, printed ? res.body.printed || null : null);
    if (reload) stickersChanged();
    return { ids: res.body.ids, printed: printed ? res.body.printed || null : null };
  } catch (e) {
    toast(t('error'), 'bad');
    return null;
  }
}

/** The card's sticker button; the card then shows the new state. */
async function markCardSticker(s, printed, button) {
  if (!printed && !window.confirm(t('noStickerAsk'))) return;
  button.disabled = true;
  const done = await markSticker([s.id], printed);
  if (!done || !done.ids.includes(s.id)) {
    button.disabled = false;
    return;
  }
  const fresh = { ...s, sticker_printed: done.printed };
  stores.products.put(fresh);
  if (!onCard(s.id)) return;
  card.s = fresh;
  drawCard();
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
  $('#pending').addEventListener('click', () => sync());
  $('#failed').addEventListener('click', () => setView('today'));
  bindSheetSwipe();
  $('#settings-open').addEventListener('click', openSettings);
  $('#search-sold-show').addEventListener('click', () => {
    soldShownFor = $('#search-q').value.trim();
    doSearch(soldShownFor);
  });
  // Before any button gets it: a tap meant for the buttons that were here a moment ago.
  $('#sheet').addEventListener('click', (e) => {
    if (!guard.blocked()) return;
    e.stopPropagation();
    e.preventDefault();
  }, true);
  $('#sheet').addEventListener('click', (e) => {
    if (e.target === $('#sheet') && !(card && card.holding)) closeSheet(); // a tap on Sold waits for its check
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
  for (const chip of document.querySelectorAll('.chip[data-format]')) {
    chip.addEventListener('click', () => {
      stickers.format = chip.dataset.format;
      loadStickers(true);
    });
  }
  for (const chip of document.querySelectorAll('.chip[data-since]')) chip.addEventListener('click', () => setSince(chip.dataset.since));
  $('#since-at').addEventListener('change', (e) => {
    const from = parseLocalInput(e.target.value);
    if (from === null || !stickers.since) return;
    stickers.since = { preset: 'at', from };
    stickers.counts.clear();
    loadStickers(true);
  });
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
  const fetchButton = $('#fetch-now');
  if (fetchButton) fetchButton.addEventListener('click', fetchNow);
  $('#queue-view').addEventListener('click', openQueue);
  $('#queue-print').addEventListener('click', () => startJob('queue'));
  const searchPrint = $('#search-queue-print');
  const searchView = $('#search-queue-view');
  if (searchPrint && searchView) {
    searchPrint.addEventListener('click', () => startJob('queue'));
    searchView.addEventListener('click', openQueue);
  }
  $('#queue-clear').addEventListener('click', clearQueue);
  $('#print-all').addEventListener('click', () => startJob('since'));
  $('#job-open').addEventListener('click', () => openJob());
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
  stickerQueue = loadQueue(localStore(), QUEUE_KEY);
  printJob = loadJob(localStore(), JOB_KEY);
  scanner = createScanner($('#video'), onScan);
  await loadSale();
  await queue.prune(KEEP_MS);
  bind();
  renderSearchQueueBar(); // a queue kept from before shows in Search at once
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
