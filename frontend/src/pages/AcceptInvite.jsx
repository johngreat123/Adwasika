// /accept-invite?token=…&shop=… — a new staff member sets their password (and PIN).
import { useEffect, useState } from 'react';
import { Link, useSearchParams } from 'react-router-dom';
import { api } from '../lib/api';
import { useAuth } from '../stores/auth';
import { Alert, Button, Input, Spinner } from '../components/ui';

export default function AcceptInvite() {
  const [sp] = useSearchParams();
  const token = sp.get('token') || '';
  const [inv, setInv] = useState(null);
  const [error, setError] = useState(null);
  const [f, setF] = useState({ name: '', password: '', confirm: '', pin: '' });
  const [fe, setFe] = useState({});
  const [busy, setBusy] = useState(false);
  const [done, setDone] = useState(null);

  useEffect(() => {
    if (!token) { setError('This link is incomplete. Ask your manager to send the invitation again.'); return; }
    api.anon('GET', `/v1/public/invitations/${encodeURIComponent(token)}`)
      .then((r) => { setInv(r.data); setF((x) => ({ ...x, name: r.data.name || '' })); })
      .catch((e) => setError(e.message));
  }, [token]);

  const submit = async (ev) => {
    ev.preventDefault();
    if (f.password !== f.confirm) { setFe({ confirm: 'Passwords do not match.' }); return; }
    setBusy(true); setError(null); setFe({});
    try {
      const r = await api.anon('POST', '/v1/auth/invite/accept', { token, name: f.name || null, password: f.password, pin: f.pin || null });
      useAuth.getState().setShop(r.data.shop.slug);
      setDone(r.data);
    } catch (e) {
      setError(e.message);
      if (e.fieldErrors) setFe(e.fieldErrors());
    } finally { setBusy(false); }
  };

  return (
    <div className="grid min-h-screen place-items-center bg-brand-50 px-4 py-10">
      <div className="w-full max-w-md rounded-2xl bg-white p-8 shadow-xl">
        {!inv && !error && <div className="grid h-40 place-items-center text-brand"><Spinner /></div>}
        {error && !done && <Alert className="mb-4">{error}</Alert>}
        {done && (
          <div className="space-y-4 text-center">
            <h1 className="text-2xl font-bold">Welcome to {done.shop.name}!</h1>
            <p className="text-sm text-gray-600">Your account is ready. Your staff number is <b>{done.staff_no}</b>.</p>
            <Link to={`/login?shop=${done.shop.slug}`}><Button className="w-full" size="lg">Sign in</Button></Link>
          </div>
        )}
        {inv && !done && (
          <form onSubmit={submit} className="space-y-4">
            <div>
              <p className="text-xs font-bold uppercase tracking-widest text-accent-600">{inv.shop.name}</p>
              <h1 className="text-2xl font-bold">Join as {inv.role}</h1>
              <p className="text-sm text-gray-500">{inv.locations.length ? `At ${inv.locations.map((l) => l.name).join(', ')}. ` : ''}Choose a password to finish setting up your account.</p>
            </div>
            <Input label="Your name" value={f.name} onChange={(e) => setF({ ...f, name: e.target.value })} error={fe.name} required />
            <Input label="Password" type="password" autoComplete="new-password" value={f.password} onChange={(e) => setF({ ...f, password: e.target.value })} error={fe.password} required minLength={10} hint="At least 10 characters. Avoid common passwords." />
            <Input label="Confirm password" type="password" autoComplete="new-password" value={f.confirm} onChange={(e) => setF({ ...f, confirm: e.target.value })} error={fe.confirm} required />
            <Input label="POS PIN (optional)" inputMode="numeric" maxLength={6} value={f.pin} onChange={(e) => setF({ ...f, pin: e.target.value })} error={fe.pin} hint="4–6 digits, used at the till" />
            <Button type="submit" className="w-full" size="lg" loading={busy}>Create my account</Button>
          </form>
        )}
      </div>
    </div>
  );
}
