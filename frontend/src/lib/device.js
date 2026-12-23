// Device identity (Section 3A.4): a WebCrypto ECDSA P-256 key pair created once per browser,
// private key NON-extractable, kept in IndexedDB. Every API request carries an
// X-Device-Proof signed with it, so a stolen bearer token is useless on another machine.
import { kv } from './kv';
import { bytesToB64, bytesToB64url, strToB64url, sha256B64url, uuid } from './b64';

// The Super Admin console (/super-admin/*) and the shop back office are separate accounts on
// the server: a device row belongs either to one shop or to the platform. Each realm therefore
// keeps its OWN key pair, so signing into a shop never breaks the developer login (and vice versa).
const DEVICE_KEY = typeof window !== 'undefined' && window.location.pathname.startsWith('/super-admin') ? 'device_sa' : 'device';

let cached = null;
let clockOffset = 0; // server time - local time, seconds

export function setServerTime(serverSeconds) {
  const s = Number(serverSeconds);
  if (Number.isFinite(s) && s > 1e9) clockOffset = s - Math.floor(Date.now() / 1000);
}
export const serverNow = () => Math.floor(Date.now() / 1000) + clockOffset;

async function createIdentity() {
  const pair = await crypto.subtle.generateKey({ name: 'ECDSA', namedCurve: 'P-256' }, false, ['sign', 'verify']);
  const spki = await crypto.subtle.exportKey('spki', pair.publicKey);
  const identity = { uuid: uuid(), privateKey: pair.privateKey, publicKey: pair.publicKey, spki: bytesToB64(spki), createdAt: Date.now() };
  await kv.set(DEVICE_KEY, identity);
  return identity;
}

export async function getDevice() {
  if (cached) return cached;
  let d = await kv.get(DEVICE_KEY);
  if (!d || !d.privateKey) d = await createIdentity();
  cached = d;
  return d;
}

/** Throw the identity away (server said it belongs to another account / was revoked). */
export async function resetDevice() {
  cached = null;
  await kv.del(DEVICE_KEY);
  return getDevice();
}

export async function deviceInfo(extra = {}) {
  const d = await getDevice();
  return {
    uuid: d.uuid,
    public_key: d.spki,
    type: 'browser',
    platform: (navigator.userAgentData && navigator.userAgentData.platform) || navigator.platform || 'web',
    app_version: '1.0.0',
    ...extra,
  };
}

/**
 * X-Device-Proof: b64url(payload).b64url(signature over the first segment).
 * htu is "/api" + the path from /v1 (query string excluded), exactly what the server checks.
 */
export async function makeProof(method, path, body, token) {
  const d = await getDevice();
  const payload = {
    htm: method.toUpperCase(),
    htu: '/api' + path.split('?')[0],
    iat: serverNow(),
    jti: uuid().replace(/-/g, ''),
    ath: token ? await sha256B64url(token) : '',
    bh: await sha256B64url(body || ''),
  };
  const p64 = strToB64url(JSON.stringify(payload));
  const sig = await crypto.subtle.sign({ name: 'ECDSA', hash: 'SHA-256' }, d.privateKey, new TextEncoder().encode(p64));
  return `${p64}.${bytesToB64url(sig)}`;
}
