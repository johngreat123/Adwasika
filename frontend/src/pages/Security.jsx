import { useEffect, useState } from 'react';
import { api, ApiError } from '../lib/api';
import { dateTime, timeAgo } from '../lib/money';
import { useAuth } from '../stores/auth';
import { Alert, Badge, Button, Card, Input, PageHeader, Spinner } from '../components/ui';
import Icon from '../components/Icon';

function describe(g) {
  const ua = (g.device && g.device.user_agent) || g.user_agent || '';
  const browser = /Edg\//.test(ua) ? 'Edge' : /Chrome\//.test(ua) ? 'Chrome' : /Firefox\//.test(ua) ? 'Firefox' : /Safari\//.test(ua) ? 'Safari' : 'Browser';
  const os = /Windows/.test(ua) ? 'Windows' : /Android/.test(ua) ? 'Android' : /iPhone|iPad/.test(ua) ? 'iOS' : /Mac OS/.test(ua) ? 'macOS' : /Linux/.test(ua) ? 'Linux' : '';
  if (g.device && g.device.type === 'pos_till') return g.device.name || 'POS till';
  return `${browser}${os ? ` on ${os}` : ''}`;
}

export default function Security() {
  const me = useAuth((s) => s.me);
  const logout = useAuth((s) => s.logout);
  const [grants, setGrants] = useState(null);
  const [error, setError] = useState(null);
  const [msg, setMsg] = useState(null);
  const [pw, setPw] = useState({ current_password: '', new_password: '' });
  const [pwErr, setPwErr] = useState({});
  const [busy, setBusy] = useState(false);

  const load = () => api.get('/v1/auth/grants').then((r) => setGrants(r.data)).catch((e) => setError(e.message));
  useEffect(() => { load(); }, []);

  const revoke = async (g) => {
    if (g.current) return logout();
    await api.del(`/v1/auth/grants/${g.id}`, null, { idem: false });
    setMsg('That device has been signed out.');
    load();
  };
  const signOutAll = async () => {
    if (!window.confirm('Sign out on every device, including this one?')) return;
    await logout(true);
  };
  const changePassword = async (ev) => {
    ev.preventDefault();
    setBusy(true); setPwErr({}); setError(null); setMsg(null);
    try {
      const r = await api.post('/v1/auth/password/change', pw, { idem: false });
      setPw({ current_password: '', new_password: '' });
      setMsg(`Password changed. ${r.data.other_sessions_signed_out} other sign-in(s) were ended.`);
      load();
    } catch (e) {
      if (e instanceof ApiError) setPwErr(e.fieldErrors());
      setError(e.message);
    } finally { setBusy(false); }
  };

  return (
    <div>
      <PageHeader title="Security & sign-ins" subtitle="Where you are signed in, and how your account is protected" />
      {error && <Alert className="mb-4">{error}</Alert>}
      {msg && <Alert tone="green" className="mb-4">{msg}</Alert>}
      <div className="grid gap-4 xl:grid-cols-3">
        <Card className="p-5 xl:col-span-2">
          <div className="mb-3 flex items-center justify-between">
            <h2 className="font-semibold">Active sign-ins</h2>
            <Button variant="outline" size="sm" onClick={signOutAll}><Icon name="logout" className="h-4 w-4" /> Sign out everywhere</Button>
          </div>
          {!grants && <div className="grid h-24 place-items-center text-brand"><Spinner /></div>}
          <ul className="divide-y divide-gray-100">
            {grants && grants.map((g) => (
              <li key={g.id} className="flex items-center gap-3 py-3">
                <span className="grid h-10 w-10 place-items-center rounded-lg bg-gray-100 text-gray-600"><Icon name="device" /></span>
                <div className="min-w-0 flex-1">
                  <p className="font-medium text-gray-900">{describe(g)} {g.current && <Badge tone="green" className="ml-1">This device</Badge>} {g.client_type === 'pos' && <Badge tone="gold" className="ml-1">Till</Badge>}</p>
                  <p className="text-xs text-gray-500">IP {g.ip || '—'} · last active {timeAgo(g.last_used_at || g.created_at)} · signed in {dateTime(g.created_at)} · expires {dateTime(g.absolute_expires_at)}</p>
                </div>
                <Button variant="ghost" size="sm" onClick={() => revoke(g)}>{g.current ? 'Sign out' : 'Revoke'}</Button>
              </li>
            ))}
          </ul>
        </Card>

        <div className="space-y-4">
          <Card className="p-5">
            <h2 className="font-semibold">Two-step verification</h2>
            <p className="mt-1 text-sm text-gray-600">
              {me && me.user.mfa_enabled ? <><Badge tone="green">On</Badge> An authenticator code is needed when you sign in.</> : <><Badge tone="gray">Off</Badge> Add an authenticator app for stronger protection.</>}
            </p>
            {me && me.user.role.is_owner && <p className="mt-2 text-xs text-gray-500">Required for shop owners.</p>}
          </Card>
          <Card className="p-5">
            <form onSubmit={changePassword} className="space-y-3">
              <h2 className="font-semibold">Change password</h2>
              <Input label="Current password" type="password" autoComplete="current-password" value={pw.current_password} error={pwErr.current_password}
                onChange={(e) => setPw({ ...pw, current_password: e.target.value })} />
              <Input label="New password" type="password" autoComplete="new-password" value={pw.new_password} error={pwErr.new_password}
                hint="At least 10 characters. Avoid common words and your shop name." onChange={(e) => setPw({ ...pw, new_password: e.target.value })} />
              <Button type="submit" loading={busy} disabled={!pw.current_password || !pw.new_password}>Change password</Button>
            </form>
          </Card>
        </div>
      </div>
    </div>
  );
}
