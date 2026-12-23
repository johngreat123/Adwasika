// Shown instead of the app when the account was created with a temporary password.
import { useState } from 'react';
import { api } from '../lib/api';
import { useAuth } from '../stores/auth';
import { Alert, Button, Input } from '../components/ui';

export default function ChangePassword() {
  const me = useAuth((s) => s.me);
  const logout = useAuth((s) => s.logout);
  const [f, setF] = useState({ current_password: '', new_password: '', confirm: '' });
  const [fe, setFe] = useState({});
  const [error, setError] = useState(null);
  const [busy, setBusy] = useState(false);
  const submit = async (ev) => {
    ev.preventDefault();
    if (f.new_password !== f.confirm) { setFe({ confirm: 'Passwords do not match.' }); return; }
    setBusy(true); setError(null); setFe({});
    try {
      const r = await api.post('/v1/auth/password/change', { current_password: f.current_password, new_password: f.new_password }, { idem: false });
      if (r.data && r.data.access_token) await useAuth.getState().finish(r.data);
      else await useAuth.getState().loadMe();
    } catch (e) {
      setError(e.message);
      if (e.fieldErrors) setFe(e.fieldErrors());
    } finally { setBusy(false); }
  };
  return (
    <div className="grid min-h-screen place-items-center bg-brand-50 px-4">
      <form onSubmit={submit} className="w-full max-w-md space-y-4 rounded-2xl bg-white p-8 shadow-xl">
        <div>
          <h1 className="text-2xl font-bold">Choose your own password</h1>
          <p className="text-sm text-gray-500">Hi {me && me.user.name}, you signed in with a temporary password. Set a new one to continue.</p>
        </div>
        {error && <Alert>{error}</Alert>}
        <Input label="Temporary password" type="password" autoComplete="current-password" value={f.current_password} onChange={(e) => setF({ ...f, current_password: e.target.value })} error={fe.current_password} required />
        <Input label="New password" type="password" autoComplete="new-password" value={f.new_password} onChange={(e) => setF({ ...f, new_password: e.target.value })} error={fe.new_password} required minLength={10} />
        <Input label="Confirm new password" type="password" autoComplete="new-password" value={f.confirm} onChange={(e) => setF({ ...f, confirm: e.target.value })} error={fe.confirm} required />
        <Button type="submit" className="w-full" size="lg" loading={busy}>Save and continue</Button>
        <button type="button" onClick={() => logout()} className="w-full text-sm text-gray-500 hover:underline">Sign out</button>
      </form>
    </div>
  );
}
