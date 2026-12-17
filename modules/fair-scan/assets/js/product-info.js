/**
 * What the app says about a record in Search, on its card and in the
 * Stickers list (0.7.6): the label with the location behind it (0.7.7),
 * the stock with the shop price behind it, the grading and Discogs price
 * that tell two copies of one record apart, and whether its sticker is
 * printed. Plain text out of a product
 * summary (RTFS_Products::summary()); t is the app's translate function.
 */

/**
 * A print date as the server stores it ("2026-12-08 14:03:00", the shop's
 * own time) as a short date in the app language: "08-12" in Dutch, with the
 * year when it is not this year. The date is read as written, never shifted
 * by the phone's time zone. Anything else is shown as it is.
 */
export function shortDate(value, locale, now = new Date()) {
  const raw = String(value ?? '');
  const m = /^(\d{4})-(\d{2})-(\d{2})/.exec(raw);
  if (!m) return raw;
  const date = new Date(Number(m[1]), Number(m[2]) - 1, Number(m[3]));
  const withYear = date.getFullYear() !== now.getFullYear();
  const options = { day: '2-digit', month: '2-digit' };
  if (withYear) options.year = 'numeric';
  try {
    return date.toLocaleDateString(String(locale || 'en').replace(/_/g, '-'), options);
  } catch (e) {
    return `${m[3]}-${m[2]}${withYear ? `-${m[1]}` : ''}`;
  }
}

/** "Shop € 15,99": the price kept on one line (the server sends plain spaces, which the sticker font needs). */
function price(t, key, value) {
  return value ? t(key, String(value).replace(/ /g, '\u00a0')) : '';
}

function line(parts) {
  return parts.filter(Boolean).join(' · ');
}

/** "In stock: 1 · Shop € 17,50": the stock, then the shop price (wish 2). */
export function stockLine(s, t) {
  return line([s.manage_stock ? t('inStock', s.stock) : t('resUnmanaged'), price(t, 'shopPrice', s.shop_price)]);
}

/**
 * "Joe Gibbs / Box 12": the label with the seller's own Discogs location
 * behind it on the same line (0.7.7), where the cat no stood. Without a
 * label (a record not imported, or saved on the phone before 0.7.7) the cat
 * no stands in its place; a location alone says what it is.
 */
export function placeLine(s, t) {
  const head = s.label || s.catno || '';
  if (!s.location) return head;
  return head ? `${head} / ${s.location}` : t('locationIs', s.location);
}

/** "VG+ / VG · Discogs € 17,50": what tells two copies of one record apart (the location is on the place line). */
export function copyLine(s, t) {
  return line([s.grade, price(t, 'discogsPrice', s.discogs_price)]);
}

/** "Sticker printed 08-12" or "No sticker yet". */
export function stickerLine(s, t, locale, now) {
  return s.sticker_printed ? t('stickerPrinted', shortDate(s.sticker_printed, locale, now)) : t('noStickerYet');
}

/** The lines under a search result's title; empty lines are left out. */
export function searchLines(s, t, locale, now) {
  return [line([placeLine(s, t), (s.formats || []).join(', '), stockLine(s, t)]), copyLine(s, t), stickerLine(s, t, locale, now)].filter(Boolean);
}

/**
 * A Search answer (0.8.1): { items, soldHidden } — the records, and how many
 * sold ones the shop left out (the app's setting hides them). Before 0.8.1
 * the answer was the bare list. null when it is neither (an error).
 */
export function searchAnswer(body) {
  if (Array.isArray(body)) return { items: body, soldHidden: 0 };
  if (!body || !Array.isArray(body.items)) return null;
  const n = Number(body.sold_hidden);
  return { items: body.items, soldHidden: Number.isInteger(n) && n > 0 ? n : 0 };
}

/** "3 sold records not shown"; the shop counts up to 21, which reads "20+". '' for none. */
export function soldHiddenText(t, n) {
  if (!n) return '';
  if (n > 20) return t('soldHiddenMany', '20+');
  return n === 1 ? t('soldHiddenOne', n) : t('soldHiddenMany', n);
}

/**
 * The Search request (0.8.1): sold=1 when the setting shows sold records, or
 * when Show was tapped for these very words (shownFor); otherwise the shop
 * leaves them out and counts them. Show is for those words only: any other
 * search, an emptied field too, forgets it (shownFor '' after).
 */
export function searchAsk(q, showSold, shownFor) {
  const kept = shownFor && shownFor === q ? shownFor : '';
  return { params: { q, sold: showSold || kept ? 1 : 0 }, shownFor: kept };
}

/** The card's line across its facts: "In stock: 1 · Shop € 15,99 · Discogs € 17,50"; '' when there is nothing to say. */
export function cardPriceLine(s, t) {
  const known = s.manage_stock && s.stock !== null && s.stock !== undefined;
  return line([known ? t('inStock', s.stock) : '', price(t, 'shopPrice', s.shop_price), price(t, 'discogsPrice', s.discogs_price)]);
}

/**
 * The prices on a card that the live check found to be different by now
 * (0.7.7): { shop_price?, discogs_price? }, or null when all is as shown.
 */
export function newPrices(s, prices) {
  return changedOf(s, prices, ['shop_price', 'discogs_price']);
}

/**
 * The grades on a card that the live check found to be different by now
 * (0.8.1: it may have followed Discogs): { media_condition?, sleeve_condition?, grade? },
 * or null when all is as shown.
 */
export function newGrades(s, grades) {
  return changedOf(s, grades, ['media_condition', 'sleeve_condition', 'grade']);
}

/**
 * What the live check's answer changes on a card (0.8.1). changed: every
 * price and grade that differs from what the card shows, or null; repriced:
 * whether a price is among them. Only a price changes what a sale is booked
 * at, so only a price stops a tap on Sold that waits for the answer; a grade
 * is shown, in bold, and the sale goes on.
 */
export function checkChanges(s, prices, grades) {
  const priced = newPrices(s, prices);
  const changed = { ...priced, ...newGrades(s, grades) };
  return { changed: Object.keys(changed).length ? changed : null, repriced: !!priced };
}

/** The values among keys that differ from what s has; null when none does. */
function changedOf(s, values, keys) {
  if (!s) return null;
  const changed = Object.entries(values || {}).filter(([key, value]) => keys.includes(key) && (s[key] ?? null) !== (value ?? null));
  return changed.length ? Object.fromEntries(changed) : null;
}

/** The line under a title in the Stickers list: label / location · format · grading · sticker date. */
export function stickerListLine(s, t, locale, now) {
  return line([
    placeLine(s, t),
    (s.formats || []).join(', '),
    s.grade,
    s.sticker_printed ? t('printedOn', shortDate(s.sticker_printed, locale, now)) : '',
  ]);
}

/** A line of the print-job overview and the queue (1f): grading · location · shop price · Discogs price. */
export function jobLine(s, t) {
  return line([s.grade, s.location ? t('locationIs', s.location) : '', price(t, 'shopPrice', s.shop_price), price(t, 'discogsPrice', s.discogs_price)]);
}
