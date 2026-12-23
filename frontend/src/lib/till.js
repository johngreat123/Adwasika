// Registered POS till on this computer.
//
// An owner or manager registers the till once (Settings → Tills & devices → "Register this
// computer"). The server returns a till credential (pos_dv…) bound to this browser's
// non-extractable device key; it is kept in IndexedDB and is useless on any other machine.
// With it:
//   - cashiers sign in with staff number + PIN (POST /v1/auth/pin) — only on a till of their branch;
//   - the till sends a heartbeat every minute (online/offline, queue size);
//   - the till downloads PBKDF2 PIN verifiers so a cashier can unlock their own locked till offline.
//     After 10 wrong offline PINs the verifiers are wiped and the server is told.
import { request, ApiError } from './api';
import { cache, isNetworkError } from './offline';

const KEY = 'till';
const VKEY = 'till:verifiers';
const FKEY = 'till:pin-failures';

export async function getTill() {
  return (await cache.get(KEY).catch(() => null)) || null;
}

export async function saveTill(registration) {
  const rec = {
    credential: registration.device_credential,
    device: registration.device,
    registered_at: new Date().toISOString(),
  };
  await cache.set(KEY, rec);
  syncPinVerifiers().catch(() => {});
  return rec;
}

export async function forgetTill() {
  await cache.del(KEY).catch(() => {});
  await cache.del(VKEY).catch(() => {});
  await cache.del(FKEY).catch(() => {});
}

/** Call a device-authenticated endpoint with the till credential. */
async function tillCall(method, path, data) {
  const till = await getTill();
  if (!till) throw new ApiError(401, { code: 'NOT_A_TILL', message: 'This computer is not registered as a till.' });
  try {
    return await request(method, path, data, { token: till.credential, idem: false });
  } catch (e) {
    if (e instanceof ApiError && ['DEVICE_REVOKED', 'INVALID_TOKEN', 'NOT_A_TILL'].includes(e.code)) {
      await forgetTill();
      throw new ApiError(e.status, { code: e.code, message: 'This till is no longer registered. Ask a manager to register it again.' });
    }
    throw e;
  }
}

/** Server details of this till (name, branch, shop). */
export const tillInfo = () => tillCall('GET', '/v1/devices/current').then((r) => r.data);

/** Staff number + PIN → { status, access_token, refresh_token, user, location_id, permissions } */
export async function pinSignIn(staffNo, pin) {
  const r = await tillCall('POST', '/v1/auth/pin', { staff_no: String(staffNo).trim().toUpperCase(), pin: String(pin) });
  await cache.set(FKEY, 0).catch(() => {});
  return r.data;
}

/** Cashier forgot / locked PIN → ask a manager. Returns { ref, staff_no, status }. */
export async function pinResetRequest(staffNo) {
  const r = await tillCall('POST', '/v1/auth/pin/reset-request', { staff_no: String(staffNo).trim().toUpperCase() });
  return r.data;
}

/** pending | approved | rejected | completed | expired */
export async function pinResetStatus(ref) {
  const r = await tillCall('GET', `/v1/auth/pin/reset-status?ref=${encodeURIComponent(ref)}`);
  return r.data;
}

/** After approval: the cashier's own new PIN (twice). */
export async function pinResetComplete(ref, pin, pinConfirm) {
  const r = await tillCall('POST', '/v1/auth/pin/reset-complete', { ref, pin: String(pin), pin_confirm: String(pinConfirm) });
  return r.data;
}

export function tillHeartbeat(extra = {}) {
  return tillCall('POST', '/v1/devices/heartbeat', { app_version: '1.0.0', ...extra }).catch(() => {});
}

export async function syncPinVerifiers() {
  try {
    const r = await tillCall('GET', '/v1/devices/pin-verifiers');
    await cache.set(VKEY, r.data);
    return r.data;
  } catch (e) {
    if (isNetworkError(e)) return null;
    if (e instanceof ApiError && (e.status === 402 || e.status === 403)) return null; // plan without offline POS
    throw e;
  }
}

const b64 = (s) => Uint8Array.from(atob(s), (c) => c.charCodeAt(0));

/**
 * Check a PIN on the device (no network). true = correct, false = wrong, null = no verifier.
 * Wipes all verifiers after `max_attempts` wrong PINs in a row.
 */
export async function checkPinOffline(staffNo, pin) {
  const set = await cache.get(VKEY).catch(() => null);
  if (!set || !Array.isArray(set.verifiers) || !crypto.subtle) return null;
  const v = set.verifiers.find((x) => x.staff_no === String(staffNo).trim().toUpperCase());
  if (!v) return null;
  const base = await crypto.subtle.importKey('raw', new TextEncoder().encode(String(pin)), 'PBKDF2', false, ['deriveBits']);
  const bits = new Uint8Array(await crypto.subtle.deriveBits({ name: 'PBKDF2', hash: 'SHA-256', salt: b64(v.salt), iterations: v.iterations }, base, 256));
  const want = b64(v.hash);
  let diff = bits.length ^ want.length;
  for (let i = 0; i < Math.min(bits.length, want.length); i++) diff |= bits[i] ^ want[i];
  if (diff === 0) {
    await cache.set(FKEY, 0).catch(() => {});
    return true;
  }
  const fails = ((await cache.get(FKEY).catch(() => 0)) || 0) + 1;
  await cache.set(FKEY, fails).catch(() => {});
  if (fails >= (set.max_attempts || 10)) {
    await cache.del(VKEY).catch(() => {});
    await cache.set(FKEY, 0).catch(() => {});
    tillCall('POST', '/v1/devices/pin-verifiers/wiped', { failed_attempts: fails, staff_no: String(staffNo).trim().toUpperCase() }).catch(() => {});
  }
  return false;
}
