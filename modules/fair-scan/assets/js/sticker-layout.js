/**
 * What is on the sticker (0.8.2), for the screen under the gear: the
 * switches as the server keeps them (StickerLayout in PHP), what the
 * preview asks for, and the size line. Pure: no DOM, no network.
 */

/** The sticker of before 0.8.2: title on one line and the grading. */
export const LAYOUT_DEFAULTS = Object.freeze({ title: true, title_lines: 1, label: false, format: false, grade: true, location: false });

const SWITCHES = ['title', 'label', 'format', 'grade', 'location'];
const PRICES = ['none', 'shop', 'discogs'];

/** The switches out of what the server or storage gave; anything unknown is the default, only true is on. */
export function normalizeLayout(raw) {
  const src = raw !== null && typeof raw === 'object' && !Array.isArray(raw) ? raw : {};
  const out = { ...LAYOUT_DEFAULTS };
  for (const key of SWITCHES) {
    if (key in src) out[key] = src[key] === true;
  }
  out.title_lines = Number(src.title_lines) === 2 ? 2 : 1;
  return out;
}

/** The query of GET sticker-preview: switches as 1/0, the price, which example. */
export function previewParams(layout, price, sample) {
  const l = normalizeLayout(layout);
  const bit = (on) => (on ? 1 : 0);
  return {
    title: bit(l.title),
    title_lines: l.title_lines,
    label: bit(l.label),
    format: bit(l.format),
    grade: bit(l.grade),
    location: bit(l.location),
    price: PRICES.includes(price) ? price : 'none',
    sample: Math.max(0, Math.trunc(Number(sample)) || 0),
  };
}

/** A length as the app shows it: "30,4" (Dutch) or "30.4"; a whole length without ",0". */
export function mmText(lengthMm, locale) {
  const n = Math.round(Number(lengthMm) * 10) / 10;
  const text = Number.isInteger(n) ? String(n) : n.toFixed(1);
  return String(locale || '').toLowerCase().startsWith('nl') ? text.replace('.', ',') : text;
}

/** "29 × 30,4 mm" in the app language. */
export function sizeText(lengthMm, locale) {
  return `29 × ${mmText(lengthMm, locale)} mm`;
}

/** The next example, round: ‹ on the first goes to the last. */
export function stepSample(i, n, dir) {
  if (!(n > 0)) return 0;
  return (((Math.trunc(i) + (dir < 0 ? -1 : 1)) % n) + n) % n;
}
