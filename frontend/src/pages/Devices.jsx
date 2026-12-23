import { useEffect, useState } from 'react';
import { api } from '../lib/api';
import { timeAgo } from '../lib/money';
import { Alert, Badge, Button, Card, PageHeader, Spinner } from '../components/ui';
import { withStepUp } from '../components/StepUp';
import { FormModal, Select } from '../components/kit';
import { Input } from '../components/ui';
import { useAuth } from '../stores/auth';
import { forgetTill, getTill, saveTill } from '../lib/till';

const STATUS_TONE = { active: 'green', pending_pairing: 'gold', revoked: 'red' };

export default function Devices() {
  const [rows, setRows] = useState(null);
  const [error, setError] = useState(null);
  const [msg, setMsg] = useState(null);
  const load = () => api.get('/v1/devices').then((r) => setRows(r.data)).catch((e) => setError(e.message));
  useEffect(() => { load(); }, []);
  const me = useAuth((s) => s.me);
  const [till, setTill] = useState(null);
  const [registering, setRegistering] = useState(false);
  const [form, setForm] = useState({ name: '', location_id: '', pair_device_id: '' });
  useEffect(() => { getTill().then(setTill); }, []);
  const branches = ((me && me.locations) || []).filter((l) => l.type === 'branch' && l.is_active);
  const pending = (rows || []).filter((d) => d.status === 'pending_pairing' && (!form.location_id || String(d.location_id) === String(form.location_id)));

  const revoke = async (d) => {
    const reason = window.prompt(`Why are you revoking "${d.name || 'this device'}"? It will be signed out everywhere.`);
    if (!reason) return;
    setError(null);
    try {
      await withStepUp(() => api.post(`/v1/devices/${d.id}/revoke`, { reason }));
      setMsg('Device revoked.');
      load();
    } catch (e) { if (e.code !== 'STEP_UP_CANCELLED') setError(e.message); }
  };

  return (
    <div>
      <PageHeader title="Tills & devices" subtitle="POS tills are registered from the till itself while signed in as an owner or manager."
        actions={!till && <Button onClick={() => { setForm({ name: '', location_id: branches[0] ? String(branches[0].id) : '', pair_device_id: '' }); setRegistering(true); }}>Register this computer as a till</Button>} />
      {till && (
        <Alert tone="green" className="mb-4">
          This computer is the till <b>{till.device && till.device.name}</b>. Cashiers sign in here with their staff number and PIN (sign out, then choose "Cashier PIN sign-in").
          <button type="button" className="ml-2 font-semibold underline" onClick={async () => { if (window.confirm('Stop using this computer as a till on this browser? Revoke it below as well if it is being retired.')) { await forgetTill(); setTill(null); } }}>Stop using as till</button>
        </Alert>
      )}
      <FormModal open={registering} onClose={() => setRegistering(false)} title="Register this computer as a till" submitLabel="Register till"
        subtitle="Do this on the till computer itself. Cashiers assigned to the branch can then sign in here with their PIN."
        onSubmit={async () => {
          const body = { name: form.name.trim(), location_id: Number(form.location_id) || null, pair_device_id: form.pair_device_id ? Number(form.pair_device_id) : null };
          const r = await withStepUp(() => api.post('/v1/devices/register', body));
          setTill(await saveTill(r.data));
          setRegistering(false);
          setMsg(r.message || 'Till registered.');
          load();
        }}>
        {(err) => (
          <div className="space-y-4">
            <Select label="Branch" value={form.location_id} onChange={(e) => setForm({ ...form, location_id: e.target.value, pair_device_id: '' })} error={err.location_id}>
              <option value="">Choose a branch…</option>
              {branches.map((b) => <option key={b.id} value={b.id}>{b.name}</option>)}
            </Select>
            {pending.length > 0 && (
              <Select label="Pair with a till that was set up in advance (optional)" value={form.pair_device_id}
                onChange={(e) => { const d = pending.find((x) => String(x.id) === e.target.value); setForm({ ...form, pair_device_id: e.target.value, name: d ? d.name : form.name }); }} error={err.pair_device_id}>
                <option value="">No — register as a new till</option>
                {pending.map((d) => <option key={d.id} value={d.id}>{d.name}</option>)}
              </Select>
            )}
            <Input label="Till name" placeholder="e.g. Accra Till 2" value={form.name} onChange={(e) => setForm({ ...form, name: e.target.value })} error={err.name} />
          </div>
        )}
      </FormModal>
      {error && <Alert className="mb-4">{error}</Alert>}
      {msg && <Alert tone="green" className="mb-4">{msg}</Alert>}
      {!rows && !error && <div className="grid h-40 place-items-center text-brand"><Spinner /></div>}
      {rows && (
        <Card className="overflow-x-auto">
          <table className="w-full text-left text-sm">
            <thead className="border-b border-gray-100 text-xs uppercase text-gray-500">
              <tr><th className="px-4 py-3">Device</th><th className="px-4 py-3">Type</th><th className="px-4 py-3">Branch</th><th className="px-4 py-3">Status</th><th className="px-4 py-3">Last seen</th><th className="px-4 py-3">Sign-ins</th><th className="px-4 py-3" /></tr>
            </thead>
            <tbody className="divide-y divide-gray-100">
              {rows.map((d) => (
                <tr key={d.id}>
                  <td className="px-4 py-3 font-medium">{d.name || d.platform || 'Browser'} {d.is_current && <Badge tone="green">This device</Badge>}</td>
                  <td className="px-4 py-3">{d.type === 'pos_till' ? 'POS till' : d.type}</td>
                  <td className="px-4 py-3">{d.location_name || '—'}</td>
                  <td className="px-4 py-3"><Badge tone={STATUS_TONE[d.status]}>{d.status.replace('_', ' ')}</Badge>{d.type === 'pos_till' && d.status === 'active' && <Badge tone={d.online ? 'green' : 'gray'} className="ml-1">{d.online ? 'online' : 'offline'}</Badge>}</td>
                  <td className="px-4 py-3 text-gray-600">{timeAgo(d.last_heartbeat_at || d.registered_at || d.created_at)}</td>
                  <td className="px-4 py-3">{d.active_grants}</td>
                  <td className="px-4 py-3 text-right">{d.status !== 'revoked' && !d.is_current && <Button variant="ghost" size="sm" onClick={() => revoke(d)}>Revoke</Button>}</td>
                </tr>
              ))}
            </tbody>
          </table>
        </Card>
      )}
    </div>
  );
}
