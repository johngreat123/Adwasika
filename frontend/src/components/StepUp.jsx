// Step-up re-authentication (Section 3A.5): sensitive actions answer 403 STEP_UP_REQUIRED.
// withStepUp(fn) shows this dialog, confirms password or TOTP, then retries fn once.
import { useState } from 'react';
import { create } from 'zustand';
import { api, ApiError, realm } from '../lib/api';
import { Alert, Button, Input } from './ui';

const useStepUpStore = create((set) => ({ open: false, resolve: null, reject: null, ask: () => new Promise((resolve, reject) => set({ open: true, resolve, reject })), close: () => set({ open: false, resolve: null, reject: null }) }));

export async function withStepUp(fn) {
  try {
    return await fn();
  } catch (e) {
    if (!(e instanceof ApiError) || e.code !== 'STEP_UP_REQUIRED') throw e;
    await useStepUpStore.getState().ask();
    return fn();
  }
}

export function StepUpDialog() {
  const { open, resolve, reject, close } = useStepUpStore();
  const [password, setPassword] = useState('');
  const [code, setCode] = useState('');
  const [error, setError] = useState(null);
  const [busy, setBusy] = useState(false);
  if (!open) return null;
  const cancel = () => { reject(new ApiError(403, { code: 'STEP_UP_CANCELLED', message: 'Cancelled.' })); close(); setPassword(''); setCode(''); setError(null); };
  const submit = async (ev) => {
    ev.preventDefault();
    setBusy(true); setError(null);
    try {
      await api.post(realm === 'admin' ? '/v1/admin/auth/step-up' : '/v1/auth/step-up', code ? { code } : { password }, { idem: false });
      resolve(); close(); setPassword(''); setCode('');
    } catch (e) { setError(e.message); } finally { setBusy(false); }
  };
  return (
    <div className="fixed inset-0 z-50 grid place-items-center bg-black/40 p-4" role="dialog" aria-modal="true" aria-labelledby="stepup-title">
      <form onSubmit={submit} className="w-full max-w-sm space-y-4 rounded-xl bg-white p-6 shadow-xl">
        <div>
          <h2 id="stepup-title" className="text-lg font-bold">Confirm it's you</h2>
          <p className="text-sm text-gray-500">This is a sensitive action. Enter your password or a code from your authenticator app.</p>
        </div>
        {error && <Alert>{error}</Alert>}
        {realm !== 'admin' && <Input label="Password" type="password" autoComplete="current-password" value={password} onChange={(e) => setPassword(e.target.value)} autoFocus />}
        <Input label={realm === 'admin' ? 'Authenticator code' : 'or authenticator code'} inputMode="numeric" maxLength={6} value={code} onChange={(e) => setCode(e.target.value)} />
        <div className="flex gap-2">
          <Button type="button" variant="outline" className="flex-1" onClick={cancel}>Cancel</Button>
          <Button type="submit" className="flex-1" loading={busy} disabled={!password && code.length < 6}>Confirm</Button>
        </div>
      </form>
    </div>
  );
}
