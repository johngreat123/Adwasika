// Super Admin session (platform operators). Uses the same API client, but under the
// /super-admin path the client keeps a separate refresh token (realm "admin"), so the
// developer can be signed in to the console and to a shop at the same time.
import { create } from 'zustand';
import { api, ApiError, refresh, session } from '../lib/api';
import { deviceInfo, resetDevice } from '../lib/device';

export const useAdmin = create((set, get) => ({
  status: 'booting', // booting | signed_out | signed_in
  me: null,
  endedReason: null,

  async boot() {
    session.onEnd((err) => set({ status: 'signed_out', me: null, endedReason: err && err.message }));
    if (!(await session.hasRefresh())) return set({ status: 'signed_out' });
    try {
      await refresh();
      await get().loadMe();
    } catch {
      set({ status: 'signed_out', me: null });
    }
  },

  async loadMe() {
    const r = await api.get('/v1/admin/auth/me');
    set({ me: r.data, status: 'signed_in', endedReason: null });
    return r.data;
  },

  /** Always returns an MFA challenge: mfa_required or mfa_enroll_required (with secret + otpauth_uri). */
  async login(email, password) {
    const body = { email: email.trim(), password };
    try {
      const r = await api.anon('POST', '/v1/admin/auth/login', { ...body, device: await deviceInfo() });
      return r.data;
    } catch (e) {
      // The stored identity is bound to a shop (or was revoked): make a fresh one and retry once.
      if (e instanceof ApiError && ['DEVICE_BELONGS_TO_OTHER_ACCOUNT', 'DEVICE_KEY_MISMATCH', 'DEVICE_REVOKED', 'DEVICE_KEY_REVOKED'].includes(e.code)) {
        await resetDevice();
        const r = await api.anon('POST', '/v1/admin/auth/login', { ...body, device: await deviceInfo() });
        return r.data;
      }
      throw e;
    }
  },

  async mfa(challengeToken, code, backupCode) {
    const r = await api.anon('POST', '/v1/admin/auth/mfa', { challenge_token: challengeToken, code: code || undefined, backup_code: backupCode || undefined });
    return r.data;
  },

  async finish(pair) {
    await session.set(pair);
    await get().loadMe();
  },

  async logout() {
    try { await api.post('/v1/admin/auth/signout', {}, { idem: false }); } catch { /* local sign-out anyway */ }
    await session.clear();
    set({ status: 'signed_out', me: null });
  },
}));
