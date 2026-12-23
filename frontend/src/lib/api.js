// API client: bearer access token (memory only), X-Device-Proof on every request,
// Idempotency-Key on mutations (kept across retries), single-flight refresh shared by
// all tabs through the Web Locks API, clock-skew correction from X-Server-Time.
import axios from 'axios';
import { kv } from './kv';
import { makeProof, setServerTime } from './device';
import { uuid } from './b64';
import { emitChange } from './live';
import { cacheable, loadPage, savePage } from './pagecache';

export class ApiError extends Error {
  constructor(status, body) {
    super((body && body.message) || (status === 0 ? 'Cannot reach the server. Check your connection.' : 'Something went wrong.'));
    this.status = status;
    this.code = (body && body.code) || (status === 0 ? 'NETWORK_ERROR' : 'UNKNOWN');
    this.errors = (body && body.errors) || null;
    this.data = (body && body.data) || null;
    this.requestId = body && body.request_id;
  }
  /** Field errors as { field: message } for forms. */
  fieldErrors() {
    const out = {};
    if (this.errors && typeof this.errors === 'object') {
      for (const [k, v] of Object.entries(this.errors)) out[k] = Array.isArray(v) ? v[0] : String(v);
    }
    return out;
  }
}

const http = axios.create({ baseURL: '/api', timeout: 30000, transformRequest: [(d) => d], validateStatus: () => true });

let accessToken = null;
let accessExpiresAt = 0;
let refreshTimer = null;
let onSessionEnd = () => {};
let refreshing = null;

// Two separate apps share this client: the tenant back office and the Super Admin console
// (/super-admin/*). Each keeps its own refresh token so signing into one never ends the other.
export const realm = typeof window !== 'undefined' && window.location.pathname.startsWith('/super-admin') ? 'admin' : 'tenant';
const REFRESH_KEY = realm === 'admin' ? 'refresh_sa' : 'refresh';

export const session = {
  get token() { return accessToken; },
  onEnd(fn) { onSessionEnd = fn; },
  async set(pair) {
    accessToken = pair.access_token;
    accessExpiresAt = Date.now() + (pair.expires_in || 600) * 1000;
    if (pair.refresh_token) await kv.set(REFRESH_KEY, pair.refresh_token);
    clearTimeout(refreshTimer);
    // Refresh proactively one minute before the 10-minute access token expires.
    refreshTimer = setTimeout(() => refresh().catch(() => {}), Math.max(10, (pair.expires_in || 600) - 60) * 1000);
  },
  async clear() {
    accessToken = null;
    accessExpiresAt = 0;
    clearTimeout(refreshTimer);
    await kv.del(REFRESH_KEY);
  },
  hasRefresh: async () => Boolean(await kv.get(REFRESH_KEY)),
};

const TERMINAL = new Set(['REFRESH_TOKEN_REUSED', 'INVALID_REFRESH_TOKEN', 'REFRESH_EXPIRED', 'SESSION_REVOKED', 'DEVICE_KEY_REVOKED', 'DEVICE_REVOKED', 'ACCOUNT_DISABLED']);

async function doRefresh() {
  const run = async () => {
    const rt = await kv.get(REFRESH_KEY);
    if (!rt) throw new ApiError(401, { code: 'SESSION_EXPIRED', message: 'Please sign in.' });
    // If another tab rotated the token while we waited for the lock, the server's 10 s
    // grace window returns the same new pair; outside it, we sign in again.
    const res = await raw('POST', '/v1/auth/refresh', { refresh_token: rt }, { token: null, ath: rt });
    await session.set(res.data);
    return res.data;
  };
  if (navigator.locks && navigator.locks.request) return navigator.locks.request(`saas-pos-refresh-${realm}`, run);
  return run();
}

export function refresh() {
  if (!refreshing) {
    refreshing = doRefresh()
      .catch(async (e) => {
        if (e instanceof ApiError && (e.status === 401 || TERMINAL.has(e.code))) {
          await session.clear();
          onSessionEnd(e);
        }
        throw e;
      })
      .finally(() => { refreshing = null; });
  }
  return refreshing;
}

async function raw(method, path, data, opt = {}) {
  const body = data === undefined || data === null ? '' : JSON.stringify(data);
  const token = 'token' in opt ? opt.token : accessToken;
  const headers = { Accept: 'application/json' };
  if (body !== '') headers['Content-Type'] = 'application/json';
  if (token) headers.Authorization = `Bearer ${token}`;
  if (opt.idem) headers['Idempotency-Key'] = opt.idem;
  if (opt.override) headers['X-Override-Token'] = opt.override; // manager approval (single use)
  headers['X-Device-Proof'] = await makeProof(method, path, body, 'ath' in opt ? opt.ath : token);
  let res;
  try {
    res = await http.request({ method, url: path, data: body === '' ? undefined : body, headers, params: opt.params, signal: opt.signal });
  } catch (e) {
    if (axios.isCancel(e)) throw e;
    throw new ApiError(0, null);
  }
  if (res.headers['x-server-time']) setServerTime(res.headers['x-server-time']);
  const json = typeof res.data === 'object' ? res.data : null;
  if (res.status >= 200 && res.status < 300) return json || { success: true, data: null };
  const err = new ApiError(res.status, json);
  if (err.code === 'DEVICE_PROOF_STALE' && err.data && err.data.server_time) setServerTime(err.data.server_time);
  throw err;
}

const MUTATION = new Set(['POST', 'PUT', 'PATCH', 'DELETE']);

/**
 * request('GET', '/v1/dashboard', null, { params })
 * Mutations get an Idempotency-Key automatically (same key on every retry of this call).
 */
export async function request(method, path, data, opt = {}) {
  method = method.toUpperCase();
  const o = { ...opt };
  if (MUTATION.has(method) && !o.idem && o.idem !== false) o.idem = uuid();
  if (o.idem === false) delete o.idem;
  if (accessToken && Date.now() > accessExpiresAt - 5000 && !('token' in o)) {
    await refresh().catch(() => {});
  }
  const cache = cacheable(method, path) && !('token' in o);
  // Offline back-office: no network at all → answer from the saved copy at once.
  if (cache && typeof navigator !== 'undefined' && navigator.onLine === false) {
    const saved = await loadPage(path, o.params);
    if (saved) return saved;
  }
  let attempt = 0;
  for (;;) {
    try {
      const res = await raw(method, path, data, o);
      if (MUTATION.has(method)) emitChange(path);
      if (cache) savePage(path, o.params, res);
      return res;
    } catch (e) {
      attempt++;
      if (cache && e instanceof ApiError && (e.status === 0 || e.status >= 502) && attempt > 2) {
        const saved = await loadPage(path, o.params);
        if (saved) return saved;
      }
      if (!(e instanceof ApiError) || attempt > 3) throw e;
      if (e.code === 'DEVICE_PROOF_STALE' && attempt === 1) continue; // clock corrected above
      if (e.status === 401 && (e.code === 'TOKEN_EXPIRED' || e.code === 'INVALID_TOKEN') && !('token' in o) && attempt === 1) {
        await refresh();
        continue;
      }
      // Network errors and 502/503/504: back off and retry with the SAME idempotency key.
      if ((e.status === 0 || e.status === 502 || e.status === 503 || e.status === 504) && (o.idem || method === 'GET')) {
        await new Promise((r) => setTimeout(r, 400 * 2 ** (attempt - 1) + Math.random() * 200));
        continue;
      }
      throw e;
    }
  }
}

export const api = {
  get: (path, params, opt = {}) => request('GET', path, null, { ...opt, params }),
  post: (path, data, opt) => request('POST', path, data ?? {}, opt),
  put: (path, data, opt) => request('PUT', path, data ?? {}, opt),
  patch: (path, data, opt) => request('PATCH', path, data ?? {}, opt),
  del: (path, data, opt) => request('DELETE', path, data, opt),
  /** Unauthenticated call (login, MFA, public pages). Still carries a device proof. */
  anon: (method, path, data, opt = {}) => raw(method.toUpperCase(), path, data, { ...opt, token: null }),
};

async function authHeaders(method, path) {
  if (accessToken && Date.now() > accessExpiresAt - 5000) await refresh().catch(() => {});
  const h = { Accept: 'application/json' };
  if (accessToken) h.Authorization = `Bearer ${accessToken}`;
  // Multipart bodies and downloads sign an empty body hash (the server hashes the raw body, which PHP leaves empty for multipart).
  h['X-Device-Proof'] = await makeProof(method, path, '', accessToken);
  return h;
}

async function blobError(res) {
  let json = null;
  try { json = JSON.parse(await res.data.text()); } catch { /* not JSON */ }
  return new ApiError(res.status, json);
}

/** Upload one file as multipart/form-data: api.upload('/v1/expenses/5/receipt', file, { note }) */
export async function upload(path, file, fields = {}) {
  const fd = new FormData();
  fd.append('file', file);
  Object.entries(fields).forEach(([k, v]) => { if (v !== undefined && v !== null) fd.append(k, v); });
  const headers = await authHeaders('POST', path);
  headers['Idempotency-Key'] = uuid();
  let res;
  try {
    res = await http.request({ method: 'POST', url: path, data: fd, headers, transformRequest: [(d) => d] });
  } catch {
    throw new ApiError(0, null);
  }
  if (res.status >= 200 && res.status < 300) { emitChange(path); return res.data; }
  throw new ApiError(res.status, typeof res.data === 'object' ? res.data : null);
}

/** Fetch a protected file (CSV, PDF, receipt image) and either save it or open it in a new tab. */
export async function download(path, params, { open = false, fallbackName = 'download' } = {}) {
  const headers = await authHeaders('GET', path);
  let res;
  try {
    res = await http.request({ method: 'GET', url: path, params, headers, responseType: 'blob' });
  } catch {
    throw new ApiError(0, null);
  }
  if (res.status >= 400) throw await blobError(res);
  const cd = res.headers['content-disposition'] || '';
  const m = /filename\*?=(?:UTF-8'')?"?([^";]+)"?/i.exec(cd);
  const name = m ? decodeURIComponent(m[1]) : fallbackName;
  const url = URL.createObjectURL(res.data);
  if (open) {
    window.open(url, '_blank', 'noopener');
  } else {
    const a = document.createElement('a');
    a.href = url;
    a.download = name;
    document.body.appendChild(a);
    a.click();
    a.remove();
  }
  setTimeout(() => URL.revokeObjectURL(url), 60000);
  return name;
}

api.upload = upload;
api.download = download;
