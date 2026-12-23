// Offline till engine.
//
//  - Catalogue cache: products + tax rules for the till's branch live in IndexedDB and in
//    memory, refreshed by delta (/v1/catalog?since_version=N). Scanning and pricing never
//    need the network.
//  - Outbox: a sale that cannot reach the server is stored with its client_uuid and a
//    provisional receipt number (OFF-xxxx-0001). The sync loop uploads the outbox in batches
//    (/v1/sync/sales) whenever the browser is online: every 20 s, on the 'online' event,
//    and right after each sale. client_uuid makes every upload idempotent, so a sale whose
//    response was lost is never charged twice.
//  - Status store (zustand) drives the online/offline banner and the "N waiting to sync" chip.
import { create } from 'zustand';
import { api, ApiError } from './api';
import { uuid } from './b64';
import { emitChange } from './live';

const DB_NAME = 'saas-pos-offline';
const VERSION = 1;
let dbp = null;

function db() {
  if (!dbp) {
    dbp = new Promise((resolve, reject) => {
      const r = indexedDB.open(DB_NAME, VERSION);
      r.onupgradeneeded = () => {
        const d = r.result;
        if (!d.objectStoreNames.contains('products')) d.createObjectStore('products');
        if (!d.objectStoreNames.contains('meta')) d.createObjectStore('meta');
        if (!d.objectStoreNames.contains('outbox')) d.createObjectStore('outbox', { keyPath: 'client_uuid' });
      };
      r.onsuccess = () => resolve(r.result);
      r.onerror = () => reject(r.error);
    });
  }
  return dbp;
}

async function run(store, mode, fn) {
  const d = await db();
  return new Promise((resolve, reject) => {
    const t = d.transaction(store, mode);
    const s = t.objectStore(store);
    const req = fn(s);
    t.oncomplete = () => resolve(req && 'result' in req ? req.result : undefined);
    t.onerror = () => reject(t.error);
    t.onabort = () => reject(t.error);
  });
}

const idb = {
  get: (store, key) => run(store, 'readonly', (s) => s.get(key)),
  put: (store, value, key) => run(store, 'readwrite', (s) => (key === undefined ? s.put(value) : s.put(value, key))),
  del: (store, key) => run(store, 'readwrite', (s) => s.delete(key)),
  all: (store) => run(store, 'readonly', (s) => s.getAll()),
  putMany: (store, entries) => run(store, 'readwrite', (s) => { entries.forEach(([k, v]) => s.put(v, k)); return null; }),
  delMany: (store, keys) => run(store, 'readwrite', (s) => { keys.forEach((k) => s.delete(k)); return null; }),
};

// ------------------------------------------------------------------ status store
export const useOffline = create((set) => ({
  online: typeof navigator === 'undefined' ? true : navigator.onLine,
  serverReachable: true,
  pending: 0,
  rejected: 0,
  syncing: false,
  lastSyncAt: null,
  lastError: null,
  catalogAt: null,
  catalogCount: 0,
  set: (patch) => set(patch),
}));

export const isOffline = () => { const s = useOffline.getState(); return !s.online || !s.serverReachable; };

export function isNetworkError(e) {
  return e instanceof ApiError ? (e.status === 0 || e.status === 502 || e.status === 503 || e.status === 504) : true;
}

// ------------------------------------------------------------------ catalogue
const mem = { key: null, byId: new Map(), byCode: new Map(), tax: null, version: 0 };

function index(p) {
  mem.byId.set(p.id, p);
  [p.barcode, p.sku, p.plu_code].filter(Boolean).forEach((c) => mem.byCode.set(String(c).toUpperCase(), p.id));
}

async function loadMemory(key) {
  if (mem.key === key) return;
  mem.key = key; mem.byId = new Map(); mem.byCode = new Map(); mem.tax = null; mem.version = 0;
  const meta = await idb.get('meta', `cat:${key}`);
  if (!meta) return;
  mem.tax = meta.tax; mem.version = meta.version;
  const rows = await idb.get('products', `cat:${key}`);
  (rows || []).forEach(index);
  useOffline.getState().set({ catalogAt: meta.at, catalogCount: mem.byId.size });
}

/** Download changes since the cached version. Works offline (keeps the cache). */
export async function syncCatalog(shopSlug, locationId) {
  const key = `${shopSlug}:${locationId}`;
  await loadMemory(key);
  try {
    const r = await api.get('/v1/catalog', { since_version: mem.version || 0, location_id: locationId });
    const d = r.data;
    if (d.full) { mem.byId = new Map(); mem.byCode = new Map(); }
    d.products.forEach(index);
    (d.removed_ids || []).forEach((id) => {
      const p = mem.byId.get(id);
      if (p) [p.barcode, p.sku, p.plu_code].filter(Boolean).forEach((c) => mem.byCode.delete(String(c).toUpperCase()));
      mem.byId.delete(id);
    });
    mem.tax = d.tax; mem.version = d.catalog_version;
    const at = new Date().toISOString();
    await idb.put('products', [...mem.byId.values()], `cat:${key}`);
    await idb.put('meta', { version: mem.version, tax: mem.tax, at, categories: d.categories }, `cat:${key}`);
    useOffline.getState().set({ catalogAt: at, catalogCount: mem.byId.size, serverReachable: true });
  } catch (e) {
    if (!isNetworkError(e)) throw e;
    useOffline.getState().set({ serverReachable: false });
  }
  return { count: mem.byId.size, tax: mem.tax };
}

export const catalog = {
  ready: () => mem.byId.size > 0 && mem.tax !== null,
  tax: () => mem.tax,
  byCode: (code) => { const id = mem.byCode.get(String(code || '').trim().toUpperCase()); return id ? mem.byId.get(id) : null; },
  byId: (id) => mem.byId.get(id) || null,
  /** Every product on this till, by name (for the tap-to-add product grid). */
  all: () => [...mem.byId.values()].sort((a, b) => a.name.localeCompare(b.name)),
  /** Category names that have at least one product, by name. */
  categories: () => [...new Set([...mem.byId.values()].map((p) => p.category).filter(Boolean))].sort((a, b) => a.localeCompare(b)),
  search(q, limit = 12) {
    const s = String(q || '').trim().toLowerCase();
    if (!s) return [];
    const out = [];
    for (const p of mem.byId.values()) {
      if (p.name.toLowerCase().includes(s) || (p.sku || '').toLowerCase().includes(s) || (p.barcode || '').toLowerCase().includes(s)) {
        out.push(p);
        if (out.length >= limit) break;
      }
    }
    return out;
  },
  /** Lower the cached stock after an offline sale so the cashier sees a sensible number. */
  consume(lines) {
    lines.forEach((l) => {
      const p = mem.byId.get(l.product_id);
      if (p && p.stock !== undefined) p.stock = String(Number(p.stock) - Number(l.qty));
    });
  },
};

// ------------------------------------------------------------------ outbox
async function nextRef() {
  let dev = await idb.get('meta', 'device_tag');
  if (!dev) { dev = uuid().slice(0, 4).toUpperCase(); await idb.put('meta', dev, 'device_tag'); }
  const n = ((await idb.get('meta', 'offline_seq')) || 0) + 1;
  await idb.put('meta', n, 'offline_seq');
  return `OFF-${dev}-${String(n).padStart(4, '0')}`;
}

// The shop signed in on this browser. Offline sales and catalogues of any other shop that used
// this computer stay stored (they may hold unsynced money) but are never listed or counted here.
let activeShop = null;

async function refreshCounts() {
  const all = await idb.all('outbox');
  const mine = all.filter((x) => activeShop && x.shop === activeShop);
  useOffline.getState().set({ pending: mine.filter((x) => x.status === 'pending').length, rejected: mine.filter((x) => x.status === 'rejected').length });
  return all;
}

/**
 * Called when a shop signs in on this browser. Deletes other shops' cached catalogues (they can
 * be re-downloaded) so one shop's prices and stock are never left on a computer another shop uses.
 */
export async function setActiveShop(slug) {
  activeShop = slug || null;
  if (activeShop) {
    const d = await db();
    const keys = await new Promise((resolve, reject) => {
      const r = d.transaction('products', 'readonly').objectStore('products').getAllKeys();
      r.onsuccess = () => resolve(r.result || []);
      r.onerror = () => reject(r.error);
    });
    const others = keys.filter((k) => typeof k === 'string' && k.startsWith('cat:') && !k.startsWith(`cat:${activeShop}:`));
    if (others.length) {
      await idb.delMany('products', others);
      await idb.delMany('meta', others);
    }
    if (mem.key && !mem.key.startsWith(`${activeShop}:`)) {
      mem.key = null; mem.byId = new Map(); mem.byCode = new Map(); mem.tax = null; mem.version = 0;
    }
  }
  await refreshCounts();
}

/** Store a sale for later upload. Returns the provisional receipt number. */
export async function queueSale(payload, shopSlug) {
  const ref = payload.client_ref || (await nextRef());
  await idb.put('outbox', {
    client_uuid: payload.client_uuid, shop: shopSlug, status: 'pending', created_at: new Date().toISOString(), attempts: 0,
    payload: { ...payload, client_ref: ref, offline_created_at: payload.offline_created_at || new Date().toISOString() },
  });
  await refreshCounts();
  return ref;
}

export const outbox = {
  /** Offline sales of the signed-in shop only. */
  list: async () => (await idb.all('outbox')).filter((x) => activeShop && x.shop === activeShop),
  discard: async (id) => { await idb.del('outbox', id); await refreshCounts(); },
  retry: async (id) => { const x = await idb.get('outbox', id); if (x) { x.status = 'pending'; x.error = null; await idb.put('outbox', x); } await refreshCounts(); },
};

let syncing = null;

/** Upload pending offline sales (only for the signed-in shop). */
export function syncOutbox(shopSlug) {
  if (syncing) return syncing;
  if (shopSlug && shopSlug !== activeShop) activeShop = shopSlug;
  syncing = (async () => {
    const all = (await refreshCounts()).filter((x) => x.status === 'pending' && x.shop === shopSlug)
      .sort((a, b) => a.created_at.localeCompare(b.created_at));
    if (!all.length) return { synced: 0 };
    useOffline.getState().set({ syncing: true });
    let synced = 0;
    try {
      for (let i = 0; i < all.length; i += 50) {
        const batch = all.slice(i, i + 50);
        const r = await api.post('/v1/sync/sales', { sales: batch.map((x) => x.payload) });
        const done = [];
        for (const res of r.data.results) {
          const item = batch.find((x) => x.client_uuid === res.client_uuid);
          if (!item) continue;
          if (res.status === 'synced' || res.status === 'duplicate') { done.push(item.client_uuid); synced++; } else {
            item.attempts += 1;
            item.error = res.message;
            item.code = res.code;
            if (res.retry === false || item.attempts >= 10) item.status = 'rejected';
            await idb.put('outbox', item);
          }
        }
        if (done.length) await idb.delMany('outbox', done);
      }
      useOffline.getState().set({ lastSyncAt: new Date().toISOString(), lastError: null, serverReachable: true });
      if (synced) emitChange('/v1/sales');
    } catch (e) {
      useOffline.getState().set({ lastError: e.message, serverReachable: !isNetworkError(e) });
    } finally {
      useOffline.getState().set({ syncing: false });
      await refreshCounts();
    }
    return { synced };
  })().finally(() => { syncing = null; });
  return syncing;
}

// ------------------------------------------------------------------ background loop
let started = false;
export function startSyncLoop(getShop) {
  if (started) return;
  started = true;
  const tick = () => { const s = getShop(); if (s && navigator.onLine) syncOutbox(s).catch(() => {}); };
  window.addEventListener('online', () => { useOffline.getState().set({ online: true, serverReachable: true }); tick(); });
  window.addEventListener('offline', () => useOffline.getState().set({ online: false }));
  setInterval(tick, 20000);
  refreshCounts().catch(() => {});
  tick();
}

/** Remember the last good /auth/me and shift so the till can open with no network. */
export const cache = {
  get: (k) => idb.get('meta', `cache:${k}`),
  set: (k, v) => idb.put('meta', v, `cache:${k}`),
  del: (k) => idb.del('meta', `cache:${k}`),
};
