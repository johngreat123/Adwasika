// Idle lock for the till. After `minutes` without a key press or touch the screen locks; the same
// cashier unlocks with their password (checked by the server, or offline against the verifier in
// lib/unlock.js). "Switch cashier" signs out so the next person signs in with their own account.
import { useEffect, useRef, useState } from 'react';
import { api, ApiError, request, session } from '../lib/api';
import { checkPinOffline, getTill, pinSignIn } from '../lib/till';
import { isNetworkError } from '../lib/offline';
import { checkUnlockVerifier, saveUnlockVerifier } from '../lib/unlock';
import { Alert, Button } from './ui';
import Icon from './Icon';

const LOCK_KEY = 'saas-pos.till-locked';

export function useTillLock(minutes) {
  const [locked, setLockedState] = useState(() => sessionStorage.getItem(LOCK_KEY) === '1');
  const last = useRef(Date.now());
  const setLocked = (v) => {
    if (v) sessionStorage.setItem(LOCK_KEY, '1'); else sessionStorage.removeItem(LOCK_KEY);
    last.current = Date.now();
    setLockedState(v);
  };
  useEffect(() => {
    const mins = Number(minutes);
    if (!mins || mins <= 0) return undefined;
    const bump = () => { last.current = Date.now(); };
    const events = ['keydown', 'pointerdown', 'touchstart', 'wheel'];
    events.forEach((e) => window.addEventListener(e, bump, { passive: true }));
    const t = setInterval(() => {
      if (!locked && Date.now() - last.current > mins * 60000) setLocked(true);
    }, 10000);
    return () => { events.forEach((e) => window.removeEventListener(e, bump)); clearInterval(t); };
  }, [minutes, locked]);
  return [locked, setLocked];
}

export default function TillLock({ open, user, session: sess, offline, onUnlock, onSwitch }) {
  const [secret, setSecret] = useState('');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState(null);
  const [till, setTill] = useState(null);
  const [usePin, setUsePin] = useState(true);
  const input = useRef(null);
  useEffect(() => { getTill().then(setTill); }, [open]);
  useEffect(() => { if (open) { setSecret(''); setError(null); setTimeout(() => input.current && input.current.focus(), 50); } }, [open, usePin]);
  if (!open) return null;
  const pinMode = Boolean(usePin && till && user.staff_no);
  const wrong = pinMode ? 'PIN is not correct.' : 'Password is not correct.';

  const offlineCheck = async () => {
    const ok = pinMode ? await checkPinOffline(user.staff_no, secret) : await checkUnlockVerifier(user.id, secret);
    if (ok === null) {
      setError(pinMode ? 'This till has no offline PIN check yet. Use your password, connect to the internet, or switch cashier.'
        : 'This till cannot check your password offline yet. Connect to the internet, or switch cashier.');
      return false;
    }
    if (!ok) { setError(wrong); return false; }
    return true;
  };

  const unlock = async (e) => {
    e.preventDefault();
    if (!secret) return;
    setBusy(true); setError(null);
    try {
      let ok;
      if (offline) {
        ok = await offlineCheck();
      } else {
        try {
          if (pinMode && sess && sess.client_type === 'pos') {
            // Till PIN session: the server checks the PIN (rate limited) and renews the session;
            // the old session is signed out so grants do not pile up.
            const old = session.token;
            const pair = await pinSignIn(user.staff_no, secret);
            await session.set(pair);
            if (old) request('POST', '/v1/auth/signout', {}, { token: old, idem: false }).catch(() => {});
          } else if (pinMode) {
            // Back-office session (signed in with a password): never swap it for a till session —
            // check the PIN on the device against the verifiers downloaded for this till.
            ok = await offlineCheck();
            if (!ok) return;
          } else {
            await api.post('/v1/auth/step-up', { password: secret }, { idem: false });
            saveUnlockVerifier(user.id, secret).catch(() => {});
          }
          ok = true;
        } catch (err) {
          if (isNetworkError(err)) ok = await offlineCheck();
          else { setError(err instanceof ApiError && ['STEP_UP_FAILED', 'INVALID_PIN'].includes(err.code) ? wrong : err.message); ok = false; }
        }
      }
      if (ok) onUnlock();
    } finally {
      setBusy(false);
      setSecret('');
    }
  };

  return (
    <div className="fixed inset-0 z-[100] grid place-items-center bg-[#0f4a23]/95 p-4" role="dialog" aria-modal="true" aria-label="Till locked">
      <form onSubmit={unlock} className="w-full max-w-sm rounded-2xl bg-white p-6 text-center shadow-2xl">
        <div className="mx-auto grid h-14 w-14 place-items-center rounded-full bg-brand-50 text-brand"><Icon name="lock" className="h-7 w-7" /></div>
        <h2 className="mt-3 text-xl font-bold text-gray-900">Till locked</h2>
        <p className="mt-1 text-sm text-gray-600">{user.name}{pinMode ? ` (${user.staff_no})` : ''} — enter your {pinMode ? 'PIN' : 'password'} to continue.</p>
        <input
          ref={input}
          type="password"
          inputMode={pinMode ? 'numeric' : undefined}
          maxLength={pinMode ? 6 : 200}
          autoComplete={pinMode ? 'one-time-code' : 'current-password'}
          name={pinMode ? 'till-unlock-pin' : 'password'}
          data-lpignore="true"
          value={secret}
          onChange={(e) => setSecret(pinMode ? e.target.value.replace(/\D/g, '') : e.target.value)}
          className="mt-4 h-12 w-full rounded-lg border border-gray-300 px-3 text-center text-lg tracking-widest focus:border-brand focus:ring-2 focus:ring-brand-200"
          aria-label={pinMode ? 'PIN' : 'Password'}
        />
        {error && <Alert className="mt-3 text-left">{error}</Alert>}
        <Button type="submit" size="lg" loading={busy} className="mt-4 w-full">Unlock</Button>
        {till && user.staff_no && (
          <button type="button" onClick={() => { setUsePin(!usePin); setError(null); }} className="mt-3 block w-full text-sm font-medium text-gray-600 hover:underline">
            {pinMode ? 'Use my password instead' : 'Use my PIN instead'}
          </button>
        )}
        <button type="button" onClick={onSwitch} className="mt-2 text-sm font-semibold text-brand hover:underline">Switch cashier (sign out)</button>
        {offline && <p className="mt-3 text-xs text-amber-700">Offline — sales made after unlocking are queued as usual. Switching cashier needs the internet.</p>}
      </form>
    </div>
  );
}
