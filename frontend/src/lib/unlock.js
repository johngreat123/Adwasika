// Offline unlock for an idle-locked till. After every successful online password check we keep a
// salted PBKDF2-SHA256 verifier of the password in IndexedDB (never the password itself), so the
// same cashier can unlock the till while the internet is down. Signing out deletes it.
import { cache } from './offline';

const hex = (u8) => Array.from(u8, (b) => b.toString(16).padStart(2, '0')).join('');
const unhex = (h) => new Uint8Array((h.match(/../g) || []).map((x) => parseInt(x, 16)));

const ITER = 150000;
const key = (userId) => `unlock:${userId}`;

async function derive(password, salt, iterations) {
  const base = await crypto.subtle.importKey('raw', new TextEncoder().encode(password), 'PBKDF2', false, ['deriveBits']);
  const bits = await crypto.subtle.deriveBits({ name: 'PBKDF2', hash: 'SHA-256', salt, iterations }, base, 256);
  return new Uint8Array(bits);
}

export async function saveUnlockVerifier(userId, password) {
  if (!userId || !password || !crypto.subtle) return;
  const salt = crypto.getRandomValues(new Uint8Array(16));
  const hash = await derive(password, salt, ITER);
  await cache.set(key(userId), { v: 1, salt: hex(salt), hash: hex(hash), iter: ITER, at: Date.now() });
}

/** true = password matches, false = wrong, null = no verifier on this till */
export async function checkUnlockVerifier(userId, password) {
  const rec = await cache.get(key(userId)).catch(() => null);
  if (!rec || !crypto.subtle) return null;
  const hash = await derive(password, unhex(rec.salt), rec.iter || ITER);
  const want = unhex(rec.hash);
  if (want.length !== hash.length) return false;
  let diff = 0;
  for (let i = 0; i < hash.length; i++) diff |= hash[i] ^ want[i];
  return diff === 0;
}

export function clearUnlockVerifier(userId) {
  return cache.del(key(userId)).catch(() => {});
}
