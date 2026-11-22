/**
 * Recognise this shop's own QR address: <home>/Q/<CODE> (any case, http or
 * https, optional trailing slash). Same rules as QrUrl::codeFromUrl in PHP.
 */

function escapeRe(s) {
  return s.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
}

export function codeToId(code) {
  return /^[0-9a-z]{1,10}$/i.test(code) ? parseInt(code, 36) : NaN;
}

export function parseScan(text, homeUrl) {
  const t = String(text ?? '').trim();
  if (!t) return { error: 'empty' };
  const base = String(homeUrl ?? '')
    .trim()
    .replace(/\/+$/, '')
    .replace(/^[a-z][a-z0-9+.-]*:\/\//i, '')
    .toLowerCase();
  if (!base) return { error: 'foreign' };
  const m = t.toLowerCase().match(new RegExp('^https?://' + escapeRe(base) + '/q/([0-9a-z]{1,10})/?$'));
  if (!m || !(codeToId(m[1]) > 0)) return { error: 'foreign' };
  return { code: m[1].toUpperCase() };
}
