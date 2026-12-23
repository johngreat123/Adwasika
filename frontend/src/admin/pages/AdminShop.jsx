// One shop: profile, subscription, usage, payments, and operator actions
// (approve, suspend, reactivate, extend, change plan, sign everyone out, impersonate).
import { useState } from 'react';
import { Link, useParams } from 'react-router-dom';
import { api } from '../../lib/api';
import { kv } from '../../lib/kv';
import { cedis, dateTime, number } from '../../lib/money';
import { LOCATION_TYPES } from '../../lib/lookups';
import { withStepUp } from '../../components/StepUp';
import { Alert, Badge, Button, Card, Input, PageHeader } from '../../components/ui';
import { Checkbox, ConfirmModal, FormModal, KV, Select, Stat, Table, Textarea, toast, useApi } from '../../components/kit';
import { SHOP_TONE, SUB_TONE } from './AdminShops';

export default function AdminShop() {
  const { id } = useParams();
  const d = useApi(() => api.get(`/v1/admin/shops/${id}`), [id]);
  const plans = useApi(() => api.get('/v1/admin/plans'), []);
  const [modal, setModal] = useState(null);
  const [extend, setExtend] = useState({ days: '14', reason: '' });
  const [plan, setPlan] = useState({ plan_id: '', billing_cycle: 'monthly', reason: '', force: false });
  const [imp, setImp] = useState('');
  const s = d.data;
  const post = async (path, body, msg) => {
    const r = await withStepUp(() => api.post(`/v1/admin/shops/${id}/${path}`, body));
    toast.ok(msg);
    d.reload();
    return r;
  };

  const impersonate = async () => {
    const r = await withStepUp(() => api.post(`/v1/admin/shops/${id}/impersonate`, { reason: imp }));
    // Hand the support session to the shop app in a new tab: the tenant realm reads its
    // refresh token from IndexedDB and the device key is shared, so the proof matches.
    await kv.set('refresh', r.data.refresh_token);
    localStorage.setItem('saas-pos.shop', r.data.shop.slug);
    toast.ok(`Support session started as ${r.data.user.name}`);
    setModal(null);
    setImp('');
    window.open('/dashboard', '_blank', 'noopener');
  };

  if (d.error) return <Alert>{d.error}</Alert>;
  if (!s) return null;
  const sub = s.subscription;
  return (
    <div>
      <PageHeader title={s.name} subtitle={`${s.slug} · joined ${dateTime(s.created_at)}`}
        actions={<Link to="/super-admin/shops"><Button variant="outline">All shops</Button></Link>} />
      <div className="mb-4 flex flex-wrap gap-2">
        <Badge tone={SHOP_TONE[s.status]}>Shop {s.status}</Badge>
        {sub && <Badge tone={SUB_TONE[sub.effective_status]}>{sub.plan} · {sub.effective_status.replace('_', ' ')}</Badge>}
        {s.suspended_reason && <span className="text-sm text-red-600">Suspended: {s.suspended_reason}</span>}
      </div>
      <div className="mb-6 flex flex-wrap gap-2">
        {s.status === 'pending' && <Button onClick={() => setModal('approve')}>Approve shop</Button>}
        {s.status === 'active' && <Button variant="danger" onClick={() => setModal('suspend')}>Suspend shop</Button>}
        {s.status === 'suspended' && <Button onClick={() => setModal('reactivate')}>Reactivate shop</Button>}
        <Button variant="outline" onClick={() => setModal('extend')}>Extend subscription</Button>
        <Button variant="outline" onClick={() => setModal('plan')}>Change plan</Button>
        <Button variant="outline" onClick={() => setModal('revoke')}>Sign out all users</Button>
        {s.status === 'active' && <Button variant="accent" onClick={() => setModal('impersonate')}>Open as owner (support)</Button>}
      </div>

      <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-5">
        <Stat label="Sales (30 days)" value={cedis(s.stats.sales_30d)} tone="gold" />
        <Stat label="Transactions (30 days)" value={number(s.stats.transactions_30d)} />
        <Stat label="Products" value={number(s.stats.products)} />
        <Stat label="Devices" value={number(s.stats.devices)} />
        <Stat label="Active sign-ins" value={number(s.stats.active_sign_ins)} />
      </div>

      <div className="mt-6 grid gap-4 lg:grid-cols-3">
        <Card className="p-5">
          <h2 className="mb-3 font-bold">Business</h2>
          <dl className="grid gap-3">
            <KV label="Email">{s.email}</KV>
            <KV label="Phone">{s.phone}</KV>
            <KV label="Location">{[s.city, s.region].filter(Boolean).join(', ')}</KV>
            <KV label="Owner">{s.owner ? `${s.owner.name} · ${s.owner.email || s.owner.phone}` : '—'}</KV>
            <KV label="Owner last sign-in">{s.owner ? dateTime(s.owner.last_login_at) : '—'}</KV>
          </dl>
        </Card>
        <Card className="p-5">
          <h2 className="mb-3 font-bold">Subscription</h2>
          {sub ? (
            <dl className="grid gap-3">
              <KV label="Plan">{sub.plan} ({sub.billing_cycle})</KV>
              <KV label="Status">{sub.effective_status.replace('_', ' ')}{sub.days_left !== null ? ` · ${sub.days_left} days left` : ''}</KV>
              {sub.trial_ends_at && <KV label="Trial ends">{dateTime(sub.trial_ends_at)}</KV>}
              <KV label="Paid until">{dateTime(sub.current_period_end)}</KV>
              <KV label="Grace ends">{dateTime(sub.grace_ends_at)}</KV>
            </dl>
          ) : <p className="text-sm text-gray-500">No subscription.</p>}
        </Card>
        <Card className="p-5">
          <h2 className="mb-3 font-bold">Plan usage</h2>
          <ul className="space-y-3 text-sm">
            {Object.entries(s.usage).map(([k, u]) => (
              <li key={k}>
                <div className="flex justify-between"><span className="capitalize">{k}</span><b>{u.used} / {u.max ?? '∞'}</b></div>
                <div className="mt-1 h-2 rounded bg-gray-100"><div className="h-2 rounded bg-brand" style={{ width: `${u.max ? Math.min(100, (u.used / u.max) * 100) : 10}%` }} /></div>
              </li>
            ))}
          </ul>
        </Card>
      </div>

      <div className="mt-6 grid gap-4 lg:grid-cols-2">
        <div>
          <h2 className="mb-2 font-bold">Locations</h2>
          <Table rows={s.locations} columns={[
            { key: 'code', label: 'Code' }, { key: 'name', label: 'Name' },
            { key: 'type', label: 'Type', render: (l) => LOCATION_TYPES[l.type] },
            { key: 'is_active', label: '', render: (l) => (l.is_active ? <Badge tone="green">active</Badge> : <Badge>inactive</Badge>) },
          ]} />
        </div>
        <div>
          <h2 className="mb-2 font-bold">Payments</h2>
          <Table rows={s.payments} empty="No payments yet." columns={[
            { key: 'reference', label: 'Reference' },
            { key: 'amount', label: 'Amount', align: 'right', render: (p) => cedis(p.amount) },
            { key: 'status', label: 'Status', render: (p) => <Badge tone={p.status === 'paid' ? 'green' : p.status === 'failed' ? 'red' : 'gold'}>{p.status}</Badge> },
            { key: 'paid_at', label: 'Paid', render: (p) => dateTime(p.paid_at || p.created_at) },
          ]} />
        </div>
      </div>
      <h2 className="mb-2 mt-6 font-bold">Subscription history</h2>
      <Table rows={s.events.map((e, i) => ({ ...e, id: i }))} empty="No events." columns={[
        { key: 'at', label: 'When', render: (e) => dateTime(e.at) },
        { key: 'change', label: 'Change', render: (e) => `${e.from || '—'} → ${e.to}` },
        { key: 'actor_type', label: 'By' },
        { key: 'reason', label: 'Reason' },
      ]} />

      <ConfirmModal open={modal === 'approve'} onClose={() => setModal(null)} title={`Approve ${s.name}?`} confirmLabel="Approve"
        message="The owner can sign in and the trial starts." onConfirm={() => post('approve', {}, 'Shop approved')} />
      <ConfirmModal open={modal === 'suspend'} onClose={() => setModal(null)} danger title={`Suspend ${s.name}?`} confirmLabel="Suspend" askReason
        message="Everyone in the shop is signed out and cannot sign in. Their data is kept." onConfirm={(reason) => post('suspend', { reason }, 'Shop suspended')} />
      <ConfirmModal open={modal === 'reactivate'} onClose={() => setModal(null)} title={`Reactivate ${s.name}?`} confirmLabel="Reactivate" askReason reasonLabel="Reason (optional)"
        onConfirm={(reason) => post('reactivate', { reason: reason || null }, 'Shop reactivated')} />
      <ConfirmModal open={modal === 'revoke'} onClose={() => setModal(null)} danger title="Sign out every user of this shop?" confirmLabel="Sign everyone out" askReason
        onConfirm={(reason) => post('revoke-grants', { reason }, 'All sessions revoked')} />

      <FormModal open={modal === 'extend'} onClose={() => setModal(null)} title="Extend subscription" subtitle="Adds free days to the current period (goodwill, outage credit, manual payment)."
        onSubmit={async () => { await post('extend', { days: Number(extend.days), reason: extend.reason }, `Extended by ${extend.days} days`); setModal(null); }}>
        {(e) => (
          <>
            <Input label="Days" type="number" min={1} max={730} value={extend.days} onChange={(ev) => setExtend({ ...extend, days: ev.target.value })} error={e.days} required />
            <Textarea label="Reason" rows={2} value={extend.reason} onChange={(ev) => setExtend({ ...extend, reason: ev.target.value })} error={e.reason} required minLength={3} />
          </>
        )}
      </FormModal>

      <FormModal open={modal === 'plan'} onClose={() => setModal(null)} title="Change plan"
        subtitle="Downgrades are refused if the shop uses more branches, warehouses or staff than the new plan allows — unless forced."
        onSubmit={async () => { await post('change-plan', { plan_id: Number(plan.plan_id), billing_cycle: plan.billing_cycle, reason: plan.reason, force: plan.force }, 'Plan changed'); setModal(null); }}>
        {(e) => (
          <>
            <Select label="New plan" value={plan.plan_id} onChange={(ev) => setPlan({ ...plan, plan_id: ev.target.value })} error={e.plan_id} required>
              <option value="">Choose…</option>
              {plans.data && plans.data.plans.map((p) => <option key={p.id} value={p.id}>{p.name} — {cedis(p.price_monthly)}/month</option>)}
            </Select>
            <Select label="Billing cycle" value={plan.billing_cycle} onChange={(ev) => setPlan({ ...plan, billing_cycle: ev.target.value })}>
              <option value="monthly">Monthly</option><option value="annual">Annual</option>
            </Select>
            <Textarea label="Reason" rows={2} value={plan.reason} onChange={(ev) => setPlan({ ...plan, reason: ev.target.value })} error={e.reason} required minLength={3} />
            <Checkbox label="Force (allow over-limit downgrade)" checked={plan.force} onChange={(ev) => setPlan({ ...plan, force: ev.target.checked })} />
          </>
        )}
      </FormModal>

      <FormModal open={modal === 'impersonate'} onClose={() => setModal(null)} title="Open shop as owner" submitLabel="Start support session"
        subtitle="Opens the shop back office in a new tab, signed in as the owner for 30 minutes. A red banner is shown and every action is logged with your name."
        onSubmit={impersonate}>
        {(e) => <Textarea label="Reason (shown in the shop's audit log)" rows={2} value={imp} onChange={(ev) => setImp(ev.target.value)} error={e.reason} required minLength={5} placeholder="e.g. Support ticket #123 — owner cannot find stock report" />}
      </FormModal>
    </div>
  );
}
