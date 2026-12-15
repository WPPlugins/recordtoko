/**
 * "Fetch now" in the Stickers tab (0.7.7): sends one press to the shop,
 * follows it until it is done, and says what came of it. The shop does the
 * work on its own time (it may take minutes when Discogs is slow), so a
 * connection that drops, or a request that times out, costs nothing: the
 * same press sent again is the same fetch there. Pure: the requests, the
 * clock and the texts are handed in.
 */

/** How long between two questions. */
export const POLL_MS = 3000;
/** After this long the app stops waiting; what came in shows in the list either way. */
export const LIMIT_MS = 180000;
/** How often a press that gets no answer is sent. */
export const TRIES = 4;

/** What an answer without a usable body means: nothing yet (null), or the end of it. */
function refusal(status) {
  if (status === 401 || status === 403) return { result: 'denied' };
  // A busy host (5xx, 429) or a request that took too long: try again. The rest stays as it is.
  return status >= 500 || status === 429 || status === 408 ? null : { result: 'failed' };
}

/**
 * One press, until its outcome: the shop's answer (RecordToko_Fetch_Now::press()),
 * or { result } 'offline', 'failed', 'denied' or 'lost' (nobody knows what came of it).
 *
 * send(press) and ask() resolve to { status, body } and throw without a connection.
 */
export async function followFetch({ press, send, ask, wait, now }) {
  const began = now();
  let running = false;
  for (let tries = 1; !running; tries++) {
    let why = 'failed';
    try {
      const res = await send(press);
      if (res.status === 200 && res.body && res.body.press === press) {
        if (res.body.state === 'done') return res.body;
        running = true;
        break;
      }
      const end = refusal(res.status);
      if (end) return end;
    } catch (e) {
      why = 'offline';
    }
    if (tries >= TRIES) return { result: why };
    await wait(POLL_MS);
  }
  for (;;) {
    await wait(POLL_MS);
    try {
      const res = await ask();
      if (res.status === 200 && res.body) {
        if (res.body.press !== press) return { result: 'lost' }; // a newer press took its place
        if (res.body.state === 'done') return res.body;
      } else {
        const end = refusal(res.status);
        if (end) return end;
      }
    } catch (e) {
      /* no connection right now: the shop goes on without us */
    }
    // After the question, not before: a phone that slept through it asks once more.
    if (now() - began > LIMIT_MS) return { result: 'lost' };
  }
}

/** Why nothing was fetched, in a sentence. */
const REASONS = new Map([
  ['error', (t) => t('fetchError')],
  ['rate', (t) => t('fetchRate')],
  ['refused', (t) => t('fetchRefused')],
  ['busy', (t) => t('fetchBusy')],
  ['soon', (t, o) => t('fetchSoon', o.wait)],
  ['lost', (t) => t('fetchSlow')],
  ['offline', (t) => t('needOnline')],
  ['no_token', (t) => t('fetchNoToken')],
  ['pull_off', (t) => t('fetchPullOff')],
  ['account', (t) => t('fetchAccount')],
  ['practice', (t) => t('fetchPractice')],
  ['no_import', (t) => t('fetchNoImport')],
  ['import_running', (t) => t('fetchImportRunning')],
  ['brake', (t) => t('fetchBrake')],
]);

/** The toast for an outcome: { text, tone, sub }. Anything to act on is 'warn', which stays longer. */
export function fetchMessage(outcome, t) {
  if (outcome.result !== 'done') {
    const reason = REASONS.get(outcome.result);
    if (reason) return { text: reason(t, outcome), tone: 'warn', sub: '' };
    return { text: outcome.result === 'denied' ? t('loggedOut') : t('error'), tone: 'bad', sub: '' };
  }
  const { added = 0, failed = 0, waiting = 0, too_new: tooNew = 0, settling = 0 } = outcome;
  const sub = [];
  if (failed > 0) sub.push(t('fetchFailed', failed));
  if (waiting > 0) sub.push(t('fetchMore', waiting));
  if (tooNew > 0) sub.push(t('fetchTooNew'));
  if (settling > 0) sub.push(t('fetchSettling'));
  if (added === 0 && failed > 0) return { text: sub.shift(), tone: 'bad', sub: sub.join(' ') };
  const text = added === 0 ? t('fetchNone') : added === 1 ? t('fetchedOne', 1) : t('fetchedMany', added);
  return { text, tone: sub.length ? 'warn' : added > 0 ? 'good' : 'info', sub: sub.join(' ') };
}
