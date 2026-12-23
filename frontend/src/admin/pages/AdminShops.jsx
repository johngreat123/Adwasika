import { useMemo, useState } from 'react';
import { useNavigate, useSearchParams } from 'react-router-dom';
import { api } from '../../lib/api';
import { dateTime, timeAgo } from '../../lib/money';
import { cedis } from '../../lib/money';
import { withStepUp } from '../../components/StepUp';
import { Badge, Button, Input, PageHeader } from '../../components/ui';
import { FormModal, Pager, SearchBox, Select, Table, toast, useApi, useDebounced } from '../../components/kit';
import Icon from '../../components/Icon';

export const SHOP_TONE = { pending: 'gold', active: 'green', suspended: 'red', closed: 'gray' };
export const SUB_TONE = { trial: 'blue', pending_payment: 'gold', active: 'green', grace: 'gold', expired: 'red', suspended: 'red', cancelled: 'gray' };

export default function AdminShops() {
  const nav = useNavigate();
  const [sp] = useSearchParams();
  const [q, setQ] = useState('');
  const [status, setStatus] = useState(sp.get('status') || '');
  const [sub, setSub] = useState('');
  const [page, setPage] = useState(1);
  const dq = useDebounced(q);
  const params = useMemo(() => ({ q: dq || undefined, status: status || undefined, subscription: sub || undefined, page, per_page: 25 }), [dq, status, sub, page]);
  const list = useApi(() => api.get('/v1/admin/shops', params), [params]);
  const [creating, setCreating] = useState(false);
  return (
    <div>
      <PageHeader title="Shops" subtitle="Every business on the platform"
        actions={<Button onClick={() => setCreating(true)}><Icon name="plus" className="h-4 w-4" /> New shop</Button>} />
      <NewShop open={creating} onClose={() => setCreating(false)} onDone={(shop) => { setCreating(false); list.reload(); nav(`/super-admin/shops/${shop.id}`); }} />
      <div className="mb-3 flex flex-wrap gap-2">
        <SearchBox value={q} onChange={(v) => { setQ(v); setPage(1); }} placeholder="Search name, slug, email, phone" className="w-full sm:w-72" />
        <select className="h-10 rounded-lg border border-gray-300 bg-white px-3 text-sm" value={status} onChange={(e) => { setStatus(e.target.value); setPage(1); }}>
          <option value="">Any shop status</option>
          {Object.keys(SHOP_TONE).map((s) => <option key={s} value={s}>{s}</option>)}
        </select>
        <select className="h-10 rounded-lg border border-gray-300 bg-white px-3 text-sm" value={sub} onChange={(e) => { setSub(e.target.value); setPage(1); }}>
          <option value="">Any subscription</option>
          {Object.keys(SUB_TONE).map((s) => <option key={s} value={s}>{s.replace('_', ' ')}</option>)}
        </select>
      </div>
      <Table loading={list.loading} error={list.error} rows={list.data} onRowClick={(s) => nav(`/super-admin/shops/${s.id}`)} empty="No shops match."
        columns={[
          { key: 'name', label: 'Shop', render: (s) => <div><p className="font-semibold">{s.name}</p><p className="text-xs text-gray-500">{s.slug} · {s.city || '—'}</p></div> },
          { key: 'owner', label: 'Owner', render: (s) => (s.owner ? <div><p>{s.owner.name}</p><p className="text-xs text-gray-500">{s.owner.email || s.owner.phone}</p></div> : '—') },
          { key: 'status', label: 'Status', render: (s) => <Badge tone={SHOP_TONE[s.status]}>{s.status}</Badge> },
          { key: 'plan', label: 'Plan', render: (s) => (s.subscription ? s.subscription.plan : '—') },
          { key: 'sub', label: 'Subscription', render: (s) => (s.subscription ? <Badge tone={SUB_TONE[s.subscription.effective_status]}>{s.subscription.effective_status.replace('_', ' ')}{s.subscription.days_left !== null ? ` · ${s.subscription.days_left}d` : ''}</Badge> : '—') },
          { key: 'last', label: 'Owner last seen', render: (s) => (s.owner ? timeAgo(s.owner.last_login_at) : '—') },
          { key: 'created_at', label: 'Joined', render: (s) => dateTime(s.created_at) },
        ]} />
      <Pager meta={list.meta} onPage={setPage} />
    </div>
  );
}

const BLANK = { shop_name: '', slug: '', owner_name: '', email: '', phone: '', password: '', plan_id: '', billing_cycle: 'monthly', city: '', region: '', branch_name: '', tin: '' };

/** Open a shop on behalf of a business (phone sales, migrations). It starts on the plan's trial like a self-registration. */
function NewShop({ open, onClose, onDone }) {
  const [f, setF] = useState(BLANK);
  const plans = useApi(() => (open ? api.get('/v1/admin/plans') : Promise.resolve({ data: null })), [open]);
  const set = (k) => (e) => setF((x) => ({ ...x, [k]: e.target.value }));
  const list = (plans.data && plans.data.plans) || [];
  return (
    <FormModal open={open} onClose={() => { setF(BLANK); onClose(); }} title="Open a new shop" subtitle="The owner gets an e-mail with the sign-in link. They must change the password and set up two-step sign-in." submitLabel="Create shop" wide
      onSubmit={async () => {
        const body = Object.fromEntries(Object.entries(f).map(([k, v]) => [k, typeof v === 'string' && v.trim() === '' ? null : (typeof v === 'string' ? v.trim() : v)]));
        body.plan_id = Number(f.plan_id) || null;
        if (body.slug) body.slug = body.slug.toLowerCase();
        const r = await withStepUp(() => api.post('/v1/admin/shops', body));
        toast.ok(`${r.data.name} created`);
        setF(BLANK);
        onDone(r.data);
      }}>
      {(err) => (
        <div className="grid gap-4 sm:grid-cols-2">
          <Input label="Shop name" value={f.shop_name} onChange={set('shop_name')} error={err.shop_name} required />
          <Input label="Shop ID (optional)" hint="Used to sign in, e.g. kofi-mart. Made from the name if empty." value={f.slug} onChange={set('slug')} error={err.slug} />
          <Input label="Owner name" value={f.owner_name} onChange={set('owner_name')} error={err.owner_name} required />
          <Input label="Owner e-mail" type="email" value={f.email} onChange={set('email')} error={err.email} required />
          <Input label="Owner phone" placeholder="024 123 4567" value={f.phone} onChange={set('phone')} error={err.phone} required />
          <Input label="Temporary password" type="text" hint="At least 10 characters. Share it privately." value={f.password} onChange={set('password')} error={err.password} required />
          <Select label="Plan" value={f.plan_id} onChange={set('plan_id')} error={err.plan_id} required>
            <option value="">Choose a plan…</option>
            {list.map((p) => <option key={p.id} value={p.id}>{p.name} — {cedis(p.price_monthly)}/month</option>)}
          </Select>
          <Select label="Billing" value={f.billing_cycle} onChange={set('billing_cycle')} error={err.billing_cycle}>
            <option value="monthly">Monthly</option>
            <option value="annual">Annual</option>
          </Select>
          <Input label="First branch name" placeholder="Main branch" value={f.branch_name} onChange={set('branch_name')} error={err.branch_name} />
          <Input label="City" value={f.city} onChange={set('city')} error={err.city} />
          <Input label="Region" value={f.region} onChange={set('region')} error={err.region} />
          <Input label="TIN (optional)" value={f.tin} onChange={set('tin')} error={err.tin} />
        </div>
      )}
    </FormModal>
  );
}
