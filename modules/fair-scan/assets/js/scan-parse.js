/**
 * Recognise this shop's own QR address: <home>/Q/<CODE> (any case, http or
 * https, optional trailing slash). Same rules as QrUrl::codeFromUrl in PHP.
 *
 * homes: the shop's address, or every address its stickers were printed
 * under (0.7.6: a shop that moved to another domain, dropped "www." or left
 * a subdirectory keeps its printed stickers). "www." and no "www." count as
 * the same address.
 */

export function codeToId(code) {
  return /^[0-9a-z]{1,10}$/i.test(code) ? parseInt(code, 36) : NaN;
}

/** An address as the stickers are compared: no scheme, no trailing slash, lowercase, no leading "www.". */
export function homeBase(url) {
  return String(url ?? '')
    .trim()
    .replace(/\/+$/, '')
    .replace(/^[a-z][a-z0-9+.-]*:\/\//i, '')
    .toLowerCase()
    .replace(/^www\./, '');
}

export function parseScan(text, homes) {
  const t = String(text ?? '').trim();
  if (!t) return { error: 'empty' };
  const bases = new Set((Array.isArray(homes) ? homes : [homes]).map(homeBase).filter(Boolean));
  const m = t.toLowerCase().match(/^https?:\/\/(.+)\/q\/([0-9a-z]{1,10})\/?$/);
  // Only "www." is dropped from the scanned address: nothing else is loosened.
  if (!m || !bases.has(m[1].replace(/^www\./, '')) || !(codeToId(m[2]) > 0)) return { error: 'foreign' };
  return { code: m[2].toUpperCase() };
}
