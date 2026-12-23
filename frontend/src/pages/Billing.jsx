// Subscription & billing: current plan, usage against plan limits, renew / upgrade with
// MoMo or card, payment history. Always reachable — even when the subscription has expired
// (every other page then answers 402 and sends the owner here).
import { useEffect, useState } from 'react';
import { useSearchParams } from 'react-router-dom';
import { api } from '../lib/api';
import { useAuth } from '../stores/auth';
import { cedis, dateTime } from '../lib/money';
import { FormModal, Modal, Select, Table, Textarea, toast, useApi } from '../components/kit';
import { withStepUp } from '../components/StepUp';
import { Alert, Badge, Button, Card, Input, PageHeader } from '../components/ui';

const STATUS = {
  trial: ['blue', 'Free trial'], active: ['green', 'Active'], grace: ['gold', 'Grace period'], pending_payment: ['gold', 'Waiting for payment'],
  expired: ['red', 'Expired'], suspended: ['red', 'Suspended'], cancelled: ['gray', 'Cancelled'],
};
const PAY_TONE = { paid: 'green', pending: 'gold', initiated: 'gold', failed: 'red', cancelled: 'gray', refunded: 'gray' };
const limit = (n) => (n === null || n === undefined ? 'Unlimited' : n);

export default function Billing() {
  const b = useApi(() => api.get('/v1/billing'), []);
  const loadMe = useAuth((s) => s.loadMe);
  const [params, setParams] = useSearchParams();
  const [checkout, setCheckout] = useState(null); // { plan, cycle }
  const [cancel, setCancel] = useState(false);
  const [history, setHistory] = useState(false);
  const [checking, setChecking] = useState(null);

  // Back from the payment page (?ref=...): confirm the payment with the gateway.
  useEffect(() => {
    const ref = params.get('ref') || params.get('reference');
    if (!ref) return;
    setParams({}, { replace: true });
    verify(ref);
  }, []); // eslint-disable-line react-hooks/exhaustive-deps

  async function verify(ref) {
    setChecking(ref);
    try {
      const r = await api.post(`/v1/billing/payments/${ref}/verify`, {});
      if (r.data.status === 'paid') toast.ok(r.message || 'Payment confirmed'); else toast.error(r.message || `Payment ${r.data.status}`);
      await b.reload();
      loadMe().catch(() => {});
    } catch (e) { toast.error(e.message); } finally { setChecking(null); }
  }

  const d = b.data;
  if (!d) return (<><PageHeader title="Subscription" />{b.error ? <Alert>{b.error}</Alert> : <p className="text-sm text-gray-500">Loading…</p>}</>);
  const s = d.subscription;
  const [tone, label] = STATUS[s.status] || ['gray', s.status];
  const ends = s.status === 'trial' ? s.trial_ends_at : s.status === 'grace' ? s.grace_ends_at : s.current_period_end;
  const usage = [['Branches', d.usage.branches, d.plan.max_branches], ['Warehouses', d.usage.warehouses, d.plan.max_warehouses], ['Active users', d.usage.users, d.plan.max_users]];

  return (
    <>
      <PageHeader title="Subscription" subtitle="Your plan, renewals and payments"
        actions={<Button variant="outline" onClick={() => setHistory(true)}>Payment history</Button>} />

      {!s.usable && <Alert className="mb-4">Your subscription is not active, so the shop is locked. Renew below to unlock selling and every page.</Alert>}
      {s.status === 'grace' && <Alert tone="gold" className="mb-4">Your plan has ended. You have until {dateTime(s.grace_ends_at)} to renew before the shop is locked.</Alert>}
      {checking && <Alert tone="blue" className="mb-4">Checking payment {checking}…</Alert>}

      <div className="mb-6 grid gap-4 lg:grid-cols-3">
        <Card className="p-5 lg:col-span-2">
          <div className="flex flex-wrap items-start justify-between gap-3">
            <div>
              <p className="text-xs font-semibold uppercase text-gray-500">Current plan</p>
              <p className="text-2xl font-extrabold">{d.plan.name} <Badge tone={tone}>{label}</Badge></p>
              <p className="text-sm text-gray-600">
                {cedis(s.billing_cycle === 'annual' ? d.plan.price_annual : d.plan.price_monthly)} / {s.billing_cycle === 'annual' ? 'year' : 'month'}
                {ends && <> · {s.status === 'trial' ? 'trial ends' : s.cancelled_at ? 'ends' : s.status === 'grace' ? 'locks' : 'renews'} {dateTime(ends)}</>}
                {s.days_left !== null && s.days_left !== undefined && <> ({s.days_left} days)</>}
              </p>
              {s.cancelled_at && <p className="mt-1 text-sm text-accent-700">Cancelled — it will not renew.</p>}
            </div>
            <div className="flex gap-2">
              <Button onClick={() => setCheckout({ plan: d.plan, cycle: s.billing_cycle || 'monthly' })}>{s.status === 'trial' || s.status === 'pending_payment' ? 'Pay now' : 'Renew'}</Button>
              {s.status === 'active' && !s.cancelled_at && <Button variant="ghost" onClick={() => setCancel(true)}>Cancel renewal</Button>}
            </div>
          </div>
          <div className="mt-5 grid gap-4 sm:grid-cols-3">
            {usage.map(([n, used, max]) => (
              <div key={n}>
                <div className="flex justify-between text-sm"><span>{n}</span><span className="font-semibold">{used} / {limit(max)}</span></div>
                <div className="mt-1 h-2 overflow-hidden rounded-full bg-gray-100">
                  <div className={`h-full ${max !== null && used >= max ? 'bg-accent' : 'bg-brand'}`} style={{ width: `${max ? Math.min(100, (100 * used) / max) : 8}%` }} />
                </div>
              </div>
            ))}
          </div>
        </Card>
        <Card className="p-5">
          <p className="text-xs font-semibold uppercase text-gray-500">Recent payments</p>
          {!d.recent_payments.length && <p className="mt-2 text-sm text-gray-500">No payments yet.</p>}
          <ul className="mt-2 space-y-2 text-sm">
            {d.recent_payments.map((p) => (
              <li key={p.id} className="flex items-center justify-between gap-2">
                <span><span className="font-medium">{p.plan}</span> · {dateTime(p.created_at)}</span>
                <span className="flex items-center gap-2">
                  {cedis(p.amount)} <Badge tone={PAY_TONE[p.status]}>{p.status}</Badge>
                  {['pending', 'initiated'].includes(p.status) && <button type="button" className="text-xs font-semibold text-brand" onClick={() => verify(p.reference)}>Check</button>}
                </span>
              </li>
            ))}
          </ul>
        </Card>
      </div>

      <h2 className="mb-3 text-lg font-bold">Plans</h2>
      <div className="grid gap-4 md:grid-cols-3">
        {d.plans.map((p) => {
          const current = p.id === d.plan.id;
          const tooSmall = (p.max_branches !== null && d.usage.branches > p.max_branches) || (p.max_warehouses !== null && d.usage.warehouses > p.max_warehouses)
            || (p.max_users !== null && d.usage.users > p.max_users);
          return (
            <Card key={p.id} className={`flex flex-col p-5 ${current ? 'ring-2 ring-brand' : ''}`}>
              <p className="text-lg font-bold">{p.name} {current && <Badge tone="green">your plan</Badge>}</p>
              <p className="text-sm text-gray-500">{p.description}</p>
              <p className="mt-3 text-3xl font-extrabold">{cedis(p.price_monthly)}<span className="text-sm font-normal text-gray-500"> / month</span></p>
              <p className="text-xs text-gray-500">or {cedis(p.price_annual)} / year{p.annual_free_months ? ` — ${p.annual_free_months} months free` : ''}</p>
              <ul className="my-4 flex-1 space-y-1 text-sm">
                <li>✓ {limit(p.max_branches)} branches</li>
                <li>✓ {limit(p.max_warehouses)} warehouses</li>
                <li>✓ {limit(p.max_users)} users</li>
                <li>✓ Offline tills, cash &amp; MoMo</li>
                <li>✓ Warehouse credit accounts</li>
              </ul>
              {tooSmall
                ? <p className="text-xs text-red-600">You use more branches, warehouses or users than this plan allows.</p>
                : <Button variant={current ? 'outline' : 'primary'} onClick={() => setCheckout({ plan: p, cycle: 'monthly' })}>{current ? 'Renew this plan' : 'Switch to ' + p.name}</Button>}
            </Card>
          );
        })}
      </div>

      <CheckoutModal value={checkout} gateway={d.gateway} onClose={() => setCheckout(null)} />
      <FormModal open={cancel} danger title="Cancel automatic renewal" subtitle="You keep the plan until the end of the period you paid for." onClose={() => setCancel(false)} submitLabel="Cancel renewal"
        onSubmit={async () => { const r = await withStepUp(() => api.post('/v1/billing/cancel', { reason: cancel.reason || 'No reason given' })); toast.ok(r.message); setCancel(false); b.reload(); }}>
        <Textarea label="Why are you leaving? (helps us improve)" onChange={(e) => setCancel({ reason: e.target.value })} />
      </FormModal>
      <HistoryModal open={history} onClose={() => setHistory(false)} onVerify={verify} />
    </>
  );
}

function CheckoutModal({ value, gateway, onClose }) {
  const [cycle, setCycle] = useState('monthly');
  const [channel, setChannel] = useState('momo');
  const [network, setNetwork] = useState('mtn');
  const [phone, setPhone] = useState('');
  useEffect(() => { if (value) setCycle(value.cycle || 'monthly'); }, [value]);
  if (!value) return null;
  const p = value.plan;
  const amount = cycle === 'annual' ? p.price_annual : p.price_monthly;
  async function submit() {
    const r = await api.post('/v1/billing/checkout', { plan_id: p.id, billing_cycle: cycle, channel, momo_network: channel === 'momo' ? network : null, payer_phone: channel === 'momo' ? phone : null });
    // The gateway page (Paystack, or the built-in test page) sends the owner back to /billing?ref=...
    window.location.assign(r.data.authorization_url);
  }
  return (
    <FormModal open title={`Pay for ${p.name}`} subtitle={gateway === 'mock' ? 'Test mode: no real money is charged.' : 'You will be sent to the secure payment page.'} onClose={onClose} onSubmit={submit} submitLabel={`Pay ${cedis(amount)}`}>
      {(err) => (
        <>
          <div className="grid grid-cols-2 gap-2">
            {[['monthly', `Monthly · ${cedis(p.price_monthly)}`], ['annual', `Yearly · ${cedis(p.price_annual)}`]].map(([k, l]) => (
              <button key={k} type="button" onClick={() => setCycle(k)} className={`rounded-lg border px-3 py-3 text-sm font-semibold ${cycle === k ? 'border-brand bg-brand-50 text-brand' : 'border-gray-300'}`}>{l}</button>
            ))}
          </div>
          <Select label="Pay with" value={channel} onChange={(e) => setChannel(e.target.value)} error={err.channel}>
            <option value="momo">Mobile Money</option>
            <option value="card">Card</option>
          </Select>
          {channel === 'momo' && (
            <div className="grid grid-cols-2 gap-3">
              <Select label="Network" value={network} onChange={(e) => setNetwork(e.target.value)} error={err.momo_network}>
                <option value="mtn">MTN MoMo</option><option value="telecel">Telecel Cash</option><option value="at">AT Money</option>
              </Select>
              <Input label="MoMo number" placeholder="024 000 0000" value={phone} onChange={(e) => setPhone(e.target.value)} error={err.payer_phone} required />
            </div>
          )}
        </>
      )}
    </FormModal>
  );
}

function HistoryModal({ open, onClose, onVerify }) {
  const h = useApi(() => (open ? api.get('/v1/billing/payments') : Promise.resolve({ data: null })), [open]);
  return (
    <Modal open={open} wide title="Payment history" onClose={onClose}>
      <Table loading={h.loading} error={h.error} rows={h.data} empty="No payments yet." columns={[
        { key: 'created_at', label: 'Date', render: (p) => dateTime(p.created_at) },
        { key: 'reference', label: 'Reference' },
        { key: 'plan', label: 'Plan', render: (p) => `${p.plan} · ${p.billing_cycle}` },
        { key: 'channel', label: 'Paid with', render: (p) => `${p.channel}${p.momo_network ? ` (${p.momo_network.toUpperCase()})` : ''}` },
        { key: 'status', label: 'Status', render: (p) => <>
          <Badge tone={PAY_TONE[p.status]}>{p.status}</Badge>
          {['pending', 'initiated'].includes(p.status) && <button type="button" className="ml-2 text-xs font-semibold text-brand" onClick={() => onVerify(p.reference)}>Check</button>}
        </> },
        { key: 'amount', label: 'Amount', align: 'right', render: (p) => cedis(p.amount) },
      ]} />
    </Modal>
  );
}
