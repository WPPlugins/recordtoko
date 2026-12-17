/**
 * Is the record still free (0.7.7): what the card, the toasts and Today say
 * about the shop's live check, and which buttons the card gets. Pure: t is
 * the app's translate function, when(ms) writes a moment the way the app
 * shows it ("14:02"). The shop sends the facts (RTFS_Live::show(),
 * SaleDecision); everything here only puts them into words, and whatever it
 * does not know (an older or newer shop) never holds up a sale.
 */

import { saleView } from './queue.js';

/** Buttons that changed under the finger: taps in this time (ms) belong to the old ones. */
export const TAP_GUARD_MS = 700;
/** How long (ms) a tap on Sold waits for the card's check that is still on its way (afterCheck()). */
export const SOLD_WAIT_MS = 3000;

const dot = (...parts) => parts.filter(Boolean).join(' · ');

/** Does the card still have to ask the shop to look on Discogs (check/)? */
export function needsCheck(live) {
  return !live || !!(live.discogs && live.discogs.state === 'pending');
}

/** Why Discogs was not checked, for the brackets in chkUnchecked. */
function why(reason, t) {
  switch (reason) {
    case 'no_connection':
      return t('whyNoConnection');
    case 'busy':
      return t('whyBusy');
    case 'token':
      return t('whyToken');
    case 'paused':
      return t('whyPaused');
    case 'no_token':
      return t('whyNoToken');
    default:
      return t('whyNoAnswer');
  }
}

/** "Order 1234 · 14:02", "Since 14:02" (no order number for a helper), or nothing. */
function orderLine(order, at, t, when) {
  if (!at) return '';
  return order ? t('chkOrderLine', order, when(at * 1000)) : t('chkSinceLine', when(at * 1000));
}

/** The other sale of the last copy, as the card and the question to the seller name it. */
function stop({ source, kind, order, at, autoBook }, t, when) {
  if (source === 'webshop') {
    const line = orderLine(order, at, t, when);
    return kind === 'paid'
      ? { tone: 'bad', title: t('chkPaid'), detail: line }
      : { tone: 'warn', title: t('chkPaying'), detail: dot(line, t('chkWaitSub')) };
  }
  let title = t('chkSold');
  if (at) title = order ? t('chkSoldAt', when(at * 1000), order) : t('chkSoldTime', when(at * 1000));
  return { tone: 'bad', title, detail: autoBook === false ? t('chkNoAutoBook') : t('chkSoldSub') };
}

function stopOf(live, t, when) {
  const shop = live.webshop || {};
  const discogs = live.discogs || {};
  return live.cause === 'webshop'
    ? stop({ source: 'webshop', kind: shop.state, order: shop.order, at: shop.since }, t, when)
    : stop({ source: 'discogs', order: discogs.order, at: discogs.order_at, autoBook: discogs.auto_book }, t, when);
}

/** What took the last copy of a record that is sold out. */
function lastSale(last, t, when) {
  if (last && last.source === 'webshop' && last.at) return soldInShop(last, t, when);
  return last && last.source === 'discogs' ? t('notSoldDiscogs') : '';
}

function soldInShop({ order, at }, t, when) {
  return order ? t('chkSoldWebshop', when(at * 1000), order) : t('chkSoldWebshopTime', when(at * 1000));
}

/**
 * The card's line about the live check.
 *
 * @param s    the record (a product summary), or null when only its code is known
 * @param live the shop's live check, or null: an older shop, or not asked yet
 * @param ctx  { offline: no connection, waiting: check/ is on its way,
 *               reason: 'no_answer' | 'no_connection' when it did not come }
 * @returns {{tone: string, title: string, detail: string, sell: string}}
 *   tone: checking, ok, muted, note, warn, bad, unknown, or none (no line).
 *   sell: normal (the Sold button), anyway (ask who gets the record), none (nothing to sell)
 */
export function liveView(s, live, { offline = false, waiting = false, reason = '' } = {}, t, when) {
  const line = (tone, title, detail = '', sell = 'normal') => ({ tone, title, detail, sell });
  if (offline) return line('muted', t('offlineNoCheck'));
  if (!live) {
    if (s && !s.manage_stock) return line('warn', t('resUnmanaged'), '', 'none');
    if (s && !(s.stock > 0)) return line('warn', t('resAlready'), '', 'none');
    if (waiting) return line('checking', t('chkChecking'));
    return reason ? line('unknown', t('chkUnchecked', why(reason, t))) : line('none', '');
  }

  const shop = live.webshop || {};
  const discogs = live.discogs || {};
  if (live.stock === null || live.stock === undefined) return line('warn', t('resUnmanaged'), '', 'none');
  if (live.stock <= 0) return line('warn', t('resAlready'), lastSale(shop.last_sale, t, when), 'none');

  if (live.level === 'stop') {
    const { tone, title, detail } = stopOf(live, t, when);
    return line(tone, title, detail, 'anyway');
  }
  if (live.level === 'warn') {
    if (live.cause === 'webshop') return line('note', t('chkUnpaid'), orderLine(shop.order, shop.since, t, when));
    if (discogs.unbooked >= 1) return line('note', t('chkSplit', live.left));
    if (discogs.state === 'sold') return line('note', t('chkSoldNotFound'));
    if (discogs.state === 'gone') return line('note', t('chkGone'));
    if (discogs.state === 'offline') return line('note', t('chkOfflineSoldOut', discogs.status));
  }
  if (discogs.state === 'pending' && waiting) return line('checking', t('chkChecking'));

  // Discogs was not checked: why, unless this shop does not check at all.
  const pending = discogs.state === 'pending';
  const unchecked = pending || (discogs.state === 'unchecked' && discogs.reason !== 'off')
    ? t('chkUnchecked', why(pending ? reason : discogs.reason, t))
    : '';
  if (live.level === 'info') {
    if (live.cause === 'webshop') return line('muted', t('chkHeldSome', shop.claimed, live.stock), unchecked);
    if (discogs.state === 'sold') return line('muted', discogs.split ? t('chkSplitWaiting') : t('chkSoldBooked'));
    if (discogs.state === 'offline') return line('muted', t('chkOffline', discogs.status));
    if (discogs.state === 'blocked') return line('muted', t('chkBlocked', discogs.status));
    if (discogs.state === 'for_sale') return line('muted', t('chkFewer', discogs.copies, live.stock));
  }
  const noShop = shop.checked === false ? t('chkWebshopUnchecked') : '';
  if (unchecked) return line('unknown', unchecked, noShop);
  if (noShop) return line('unknown', noShop);
  if (live.level !== 'none') return line('none', '');
  if (discogs.state === 'for_sale') return line('ok', t('chkOk'));
  if (discogs.state === 'none' || discogs.state === 'unchecked') return line('ok', t('chkOkShop'));
  return line('none', '');
}

/**
 * Why the shop did not book a sale and asks the seller (result 'conflict'):
 * { tone, title, detail }. body is the shop's answer.
 */
export function stopText(body, t, when) {
  const { live, conflict } = body || {};
  if (live && live.level === 'stop') return stopOf(live, t, when);
  if (conflict) return stop(conflict, t, when);
  return { tone: 'bad', title: t('stDecide'), detail: '' };
}

/**
 * What the toast of a booked sale adds: left, how many copies can still be
 * sold here, and sub, that Discogs was not checked.
 */
export function saleNote(body, t) {
  const { stock, live } = body || {};
  const discogs = (live && live.discogs) || {};
  let left = '';
  // The live check is from just before this sale; a copy sold on Discogs stays in the stock until the shop reads its orders.
  if (stock > 0) left = discogs.unbooked >= 1 && live.left >= 1 ? t('resLeftSplit', live.left - 1) : t('resLeft', stock);
  const unchecked = discogs.state === 'unchecked' && ['no_answer', 'busy', 'token', 'paused'].includes(discogs.reason);
  return { left, sub: unchecked ? t('resNotChecked') : '' };
}

/** The shop's answer to a sale, and what it clashes with. */
function conflictIn(item) {
  const body = (item && item.response && item.response.body) || {};
  return body.conflict && typeof body.conflict === 'object' ? body.conflict : null;
}

const BOOKED = new Set(['sell', 'duplicate']);
const isOnline = (c) => c.source === 'discogs' || c.source === 'webshop';

/** The order of the buyer online, which the seller cancels by hand. */
function cancelText({ source, order }, t) {
  if (source === 'webshop') return order ? t('todoShop', order) : t('todoShopNoNr');
  return order ? t('todoDiscogs', order) : t('todoDiscogsNoNr');
}

/**
 * What the seller still has to do by hand after choosing the customer here
 * over the buyer online; '' for any other sale. Also when the shop took the
 * copy off for that buyer before the choice reached it.
 */
export function todoText(item, t) {
  const c = conflictIn(item);
  if (!c || !isOnline(c)) return '';
  const chosen = BOOKED.has(item.result) ? c.acked === true : item.result === 'already_offline' && item.force === true;
  return chosen ? cancelText(c, t) : '';
}

/**
 * What a sale in the queue clashed with and what to do about it: the toast
 * after it and its row under Today. '' when the shop did not say.
 */
export function conflictText(item, t, when) {
  const c = conflictIn(item);
  if (!c) return '';
  const todo = todoText(item, t);
  if (todo) return todo;
  if (BOOKED.has(item.result)) {
    if (c.source === 'webshop') return c.order ? t('doubleShopNr', c.order) : t('doubleShop');
    return c.source === 'discogs' ? (c.order ? t('doubleDiscogs', c.order) : t('doubleDiscogsNoNr')) : '';
  }
  if (item.result !== 'already_offline') return '';
  if (c.source === 'fair') return t('notSoldFair');
  if (!isOnline(c)) return '';
  // A fresh tap (ask) is told at once, with the record still in hand: who was first is a matter of seconds.
  if (!item.ask) {
    if (c.after_scan === true) return `${t('notSoldFairFirst', when(item.createdAt))} ${cancelText(c, t)}`;
    if (c.after_scan === false && c.source === 'webshop') return t('notSoldWebFirst', when(c.at * 1000));
  }
  return lastSale(c, t, when);
}

/** Why a sale needs the seller's eye: 'not_sold', 'decide', 'double', or null. */
export function attentionKind(item) {
  if (!item || item.type !== 'sell' || item.attention !== true) return null;
  if (item.decide) return 'decide';
  return item.double ? 'double' : 'not_sold';
}

/**
 * Did the toast after a sale say all there is to say? Not when the buyer is
 * online (the seller has an order to look at), nor for a sale that is still
 * to be decided or was sold twice: those stay under Today.
 */
export function toastSaysAll(item) {
  const c = conflictIn(item);
  return attentionKind(item) === 'not_sold' && !(c && isOnline(c));
}

/** How many of each wait for the seller, for the red pill; a sale that was undone waits for nothing. */
export function attentionCounts(items) {
  const n = { notSold: 0, decide: 0, double: 0 };
  for (const { sell, attention } of saleView(items)) {
    if (!attention) continue;
    const kind = attentionKind(sell);
    n[kind === 'not_sold' ? 'notSold' : kind]++;
  }
  return n;
}

/**
 * One toast for the sales that came back from the queue and need a look
 * (the most urgent kind first), or null. name(item): the record's name.
 */
export function attentionToast(items, t, name) {
  const of = (kind) => items.filter((i) => attentionKind(i) === kind);
  const names = (list) => list.map(name).join(', ');
  const [decide, double, gone] = [of('decide'), of('double'), of('not_sold')];
  const said = [
    decide.length ? [t('conflictToast', names(decide)), ''] : null,
    double.length ? [t('doubleToast', double.length), names(double)] : null,
    gone.length ? [t('notSoldToast', gone.length), names(gone)] : null,
  ].filter(Boolean);
  if (!said.length) return null;
  return { main: said[0][0], tone: 'bad', sub: said.length > 1 ? dot(...said.slice(1).map((x) => x[0])) : said[0][1] };
}

/**
 * A sale as a helper at the stall may see it: without order numbers. The
 * shop sends a helper none, but the queue belongs to the phone, and the shop
 * manager may have sold with it before.
 */
export function withoutOrders(item) {
  if (!item.response || !item.response.body) return item;
  const copy = JSON.parse(JSON.stringify(item)); // plain data, and no structuredClone() on older phones
  const { conflict, live } = copy.response.body;
  for (const part of [conflict, live && live.discogs, live && live.webshop, live && live.webshop && live.webshop.last_sale]) {
    if (part && part.order) part.order = null;
  }
  return copy;
}

/** What an undo leaves the seller to know. body: the shop's answer to it. */
export function undoNotes(body, t) {
  const { hint, message } = body || {};
  const notes = [];
  if (hint === 'raise_discogs_qty') notes.push(t('raiseDiscogs'));
  if (hint === 'order_closed') notes.push(t('orderClosed'));
  if (hint === 'discogs_buyer') notes.push(t('discogsBuyers'));
  if (hint === 'discogs_cancelled') notes.push(t('discogsCancelled'));
  if (message) notes.push(message);
  return notes;
}

/**
 * Did the undo leave the record off sale (0.7.7)? Its copy is the Discogs
 * buyer's (discogs_buyer), or that Discogs order was cancelled since and the
 * seller puts it back on sale (discogs_cancelled). body: the shop's answer.
 */
export function undoKeptOff(body) {
  const hint = body && body.hint;
  return hint === 'discogs_buyer' || hint === 'discogs_cancelled';
}

/** A sale that was undone, under Today: is the record on sale again? */
export function undoneText(undo, t) {
  if (undo.result !== 'nothing') return t('stUndone');
  const body = (undo.response && undo.response.body) || {};
  return undoKeptOff(body) ? t('undoneKept') : dot(t('stUndone'), t('resNothing'));
}

/**
 * Buttons that change while a finger is on its way down (the check comes in
 * just as the seller taps Sold): arm() when they change, and blocked() says
 * for a moment that a tap was not meant for them.
 */
export function tapGuard(ms = TAP_GUARD_MS, now = () => Date.now()) {
  let since = null;
  return {
    arm() {
      since = now();
    },
    blocked() {
      if (since === null) return false;
      const past = now() - since;
      return past >= 0 && past < ms;
    },
  };
}

/** How far (px) a finger moves down before it takes a sheet along instead of tapping. */
export const SWIPE_START_PX = 10;

/**
 * Swiping a sheet down closes it (0.8.1). Does a finger that moved dx, dy
 * from where it touched take the sheet along: down more than sideways, from
 * the top of the sheet (its grabber, or its content scrolled to the top;
 * otherwise it scrolls that content back up first).
 */
export function swipeStarts(dx, dy, atTop) {
  return atTop && dy > SWIPE_START_PX && dy > Math.abs(dx);
}

/**
 * Where a sheet let go after dy px down in ms goes: 'close' past a quarter
 * of its height (at most 120 px) or after a quick flick, else 'back'.
 */
export function swipeEnds(dy, ms, height) {
  const far = dy > Math.min(120, height / 4);
  const flick = dy > 30 && dy / Math.max(ms, 1) > 0.5;
  return far || flick ? 'close' : 'back';
}

/**
 * A tap on Sold while the card's check (check/) is still on its way (0.7.7).
 * That check can move the shop price with the one on Discogs, or find the
 * record sold elsewhere: booked at once, the sale would go by a price the
 * card did not show. So the tap waits for the answer, at most ms, and
 * resolves to 'look' when the answer changed what the card offers (another
 * price, other buttons): nothing is booked, the seller sees it and taps
 * again. Otherwise 'book', also when the answer does not come in time or the
 * check breaks (no connection, a slow shop): the sale is booked, or queued,
 * as always. Sold never waits on the network for longer.
 *
 * @param {Promise<boolean>|null} check resolves to whether the answer changed the card; null: no check on its way
 * @returns {Promise<'book'|'look'>}
 */
export function afterCheck(check, ms = SOLD_WAIT_MS) {
  if (!check) return Promise.resolve('book');
  return new Promise((resolve) => {
    const late = setTimeout(() => resolve('book'), ms);
    const done = (next) => {
      clearTimeout(late);
      resolve(next);
    };
    Promise.resolve(check).then(
      (changed) => done(changed === true ? 'look' : 'book'),
      () => done('book')
    );
  });
}
