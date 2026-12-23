// Offline back-office pages: the last good answer of each read (GET) is kept in IndexedDB,
// keyed by shop + user, so dashboards, lists and reports still open when the internet drops.
// Scope rules (Section 1 isolation): only the signed-in shop+user's entries are ever read;
// signing in as someone else on this browser deletes every other scope's entries; signing out
// deletes this scope's entries. Sign-in, admin, live events and the till catalogue are never cached.
import { create } from 'zustand';

const DB_NAME = 'saas-pos-pages';
const STORE = 'get';
const MAX_AGE_MS = 14 * 86400000;
const MAX_BYTES = 2 * 1024 * 1024;
const SKIP = [/^\/v1\/auth\//, /^\/v1\/admin\//, /^\/v1\/events/, /^\/v1\/catalog\b/, /\/export\b/, /^\/v1\/public\//, /^\/v1\/exports\/\d+\/download/];

let scope = null;
let dbp = null;

/** Banner state: when a page is showing saved data, the time it was saved. */
export const usePageCache = create((set) => ({ staleAt: null, set }));

function open() {
  if (!dbp) {
    dbp = new Promise((resolve, reject) => {
      const r = indexedDB.open(DB_NAME, 1);
      r.onupgradeneeded = () => r.result.createObjectStore(STORE);
      r.onsuccess = () => resolve(r.result);
      r.onerror = () => reject(r.error);
    });
  }
  return dbp;
}

async function tx(mode, fn) {
  const d = await open();
  return new Promise((resolve, reject) => {
    const t = d.transaction(STORE, mode);
    const out = fn(t.objectStore(STORE));
    t.oncomplete = () => resolve(out && 'result' in out ? out.result : undefined);
    t.onerror = () => reject(t.error);
  });
}

const keyOf = (path, params) => {
  const q = params ? Object.keys(params).filter((k) => params[k] !== undefined && params[k] !== '').sort().map((k) => `${k}=${params[k]}`).join('&') : '';
  return `${scope}|${path}${q ? `?${q}` : ''}`;
};

export const cacheable = (method, path) => method === 'GET' && scope !== null && path.startsWith('/v1/') && !SKIP.some((re) => re.test(path));

/** Sign-in: keep only this shop+user's entries (and drop anything older than 14 days). */
export async function setPageScope(next) {
  scope = next || null;
  try {
    const keys = await tx('readonly', (s) => s.getAllKeys());
    const now = Date.now();
    const all = await tx('readonly', (s) => s.getAll());
    const drop = keys.filter((k, i) => !scope || !String(k).startsWith(`${scope}|`) || now - ((all[i] && all[i].ts) || 0) > MAX_AGE_MS);
    if (drop.length) await tx('readwrite', (s) => { drop.forEach((k) => s.delete(k)); return null; });
  } catch { /* private mode / storage disabled: pages just are not cached */ }
}

/** Sign-out: delete this user's saved pages. */
export async function clearPageScope() {
  const old = scope;
  scope = null;
  usePageCache.getState().set({ staleAt: null });
  if (!old) return;
  try {
    const keys = await tx('readonly', (s) => s.getAllKeys());
    const mine = keys.filter((k) => String(k).startsWith(`${old}|`));
    if (mine.length) await tx('readwrite', (s) => { mine.forEach((k) => s.delete(k)); return null; });
  } catch { /* ignore */ }
}

export async function savePage(path, params, json) {
  if (!scope || !json || json.success === false) return;
  try {
    const body = JSON.stringify(json);
    if (body.length > MAX_BYTES) return;
    await tx('readwrite', (s) => s.put({ ts: Date.now(), body }, keyOf(path, params)));
    if (usePageCache.getState().staleAt) usePageCache.getState().set({ staleAt: null });
  } catch { /* quota full: skip */ }
}

/** The saved answer for this read, marked meta.offline = true, or null. */
export async function loadPage(path, params) {
  if (!scope) return null;
  try {
    const row = await tx('readonly', (s) => s.get(keyOf(path, params)));
    if (!row) return null;
    const json = JSON.parse(row.body);
    usePageCache.getState().set({ staleAt: row.ts });
    return { ...json, meta: { ...(json.meta || {}), offline: true, cached_at: new Date(row.ts).toISOString() } };
  } catch {
    return null;
  }
}
