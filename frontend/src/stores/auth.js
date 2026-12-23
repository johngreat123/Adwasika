// Session state. Access token lives only in memory (lib/api.js); the refresh token is in
// IndexedDB next to the non-extractable device key it is bound to. No cookies, no localStorage tokens.
import { create } from 'zustand';
import { api, session, refresh, ApiError } from '../lib/api';
import { deviceInfo, resetDevice } from '../lib/device';
import { cache, setActiveShop } from '../lib/offline';
import { getTill } from '../lib/till';
import { clearPageScope, setPageScope } from '../lib/pagecache';

const pageScope = (me) => (me && me.shop && me.user ? `${me.shop.slug}:${me.user.id}` : null);
import { saveUnlockVerifier, clearUnlockVerifier } from '../lib/unlock';

const SHOP_KEY = 'saas-pos.shop';

export const useAuth = create((set, get) => ({
  status: 'booting', // booting | signed_out | signed_in
  me: null,
  shopSlug: localStorage.getItem(SHOP_KEY) || '',
  endedReason: null,

  setShop(slug) {
    const s = (slug || '').trim().toLowerCase();
    localStorage.setItem(SHOP_KEY, s);
    set({ shopSlug: s });
  },

  offlineSession: false,

  async boot() {
    session.onEnd((err) => {
      cache.del('me').catch(() => {});
      set({ status: 'signed_out', me: null, endedReason: err && err.message, offlineSession: false });
    });
    if (!(await session.hasRefresh())) return set({ status: 'signed_out' });
    if (!get().onlineHooked) {
      set({ onlineHooked: true });
      // Coming back online after an offline start: get a fresh access token and profile.
      window.addEventListener('online', () => { if (get().offlineSession) get().reconnect(); });
    }
    try {
      await refresh();
      await get().loadMe();
    } catch (e) {
      // No network: open the till with the last known profile (sales queue until we reconnect).
      const cached = e instanceof ApiError && e.status !== 0 ? null : await cache.get('me').catch(() => null);
      if (cached) { await setPageScope(pageScope(cached)); set({ status: 'signed_in', me: cached, offlineSession: true }); setActiveShop(cached.shop && cached.shop.slug).catch(() => {}); }
      else set({ status: 'signed_out', me: null });
    }
  },

  async reconnect() {
    try {
      await refresh();
      await get().loadMe();
    } catch {
      /* still offline; the next 'online' event tries again */
    }
  },

  async loadMe() {
    const res = await api.get('/v1/auth/me');
    await setPageScope(pageScope(res.data)); // before pages mount, so their first reads are saved
    set({ me: res.data, status: 'signed_in', endedReason: null, offlineSession: false });
    cache.set('me', res.data).catch(() => {});
    setActiveShop(res.data.shop && res.data.shop.slug).catch(() => {});
    return res.data;
  },

  /** Returns the server result: status ok | mfa_required | mfa_enroll_required. */
  async login({ shop, identifier, password, captchaToken }) {
    get().setShop(shop);
    const body = { shop: get().shopSlug, identifier: identifier.trim(), password, device: await deviceInfo(), captcha_token: captchaToken || undefined };
    let res;
    try {
      res = await api.anon('POST', '/v1/auth/login', body);
    } catch (e) {
      if (e instanceof ApiError && e.code === 'DEVICE_BELONGS_TO_OTHER_ACCOUNT') {
        await resetDevice();
        res = await api.anon('POST', '/v1/auth/login', { ...body, device: await deviceInfo() });
      } else {
        throw e;
      }
    }
    if (res.data.status === 'ok') {
      await get().finish(res.data);
      const uid = get().me && get().me.user.id;
      saveUnlockVerifier(uid, password).catch(() => {});
    }
    return res.data;
  },

  async mfa({ challengeToken, code, backupCode }) {
    const res = await api.anon('POST', '/v1/auth/mfa', { challenge_token: challengeToken, code: code || undefined, backup_code: backupCode || undefined });
    await get().finish(res.data);
    return res.data;
  },

  async finish(pair) {
    await session.set(pair);
    await get().loadMe();
  },

  async logout(all = false) {
    const uid = get().me && get().me.user && get().me.user.id;
    if (uid) await clearUnlockVerifier(uid);
    sessionStorage.removeItem('saas-pos.till-locked');
    try {
      await api.post(all ? '/v1/auth/signout-all' : '/v1/auth/signout', {}, { idem: false });
    } catch {
      /* signing out locally anyway */
    }
    await session.clear();
    await cache.del('me').catch(() => {});
    // A shared back-office computer must not show the next person which shop used it last.
    // A registered till keeps its shop: it only ever serves that one shop.
    if (!(await getTill())) { localStorage.removeItem(SHOP_KEY); set({ shopSlug: '' }); }
    await setActiveShop(null).catch(() => {});
    await clearPageScope();
    set({ status: 'signed_out', me: null });
  },

  can(perm) {
    const me = get().me;
    if (!me) return false;
    const perms = me.permissions || [];
    return perm.split('|').some((p) => perms.includes(p));
  },
}));

/** Hook: usePermission('report.sales|pos.sell') */
export const usePermission = (perm) => useAuth((s) => {
  const perms = (s.me && s.me.permissions) || [];
  return perm.split('|').some((p) => perms.includes(p));
});
