// Customers, credit accounts and debts.
//
// Credit is a WAREHOUSE service: the warehouse sells on credit (pay later) from the POS screen
// and collects the money here. Branch tills never sell on credit and never take debt payments.
import { useMemo, useState } from 'react';
import { api } from '../lib/api';
import { uuid } from '../lib/b64';
import { useAuth } from '../stores/auth';
import { cedis, dateTime, number } from '../lib/money';
import { pesewasToString, toPesewas } from '../lib/pricing';
import { withStepUp } from '../components/StepUp';
import { Checkbox, FormModal, KV, Modal, Pager, SearchBox, Select, Stat, Table, Tabs, Textarea, toast, useApi, useDebounced } from '../components/kit';
import { Alert, Badge, Button, Input, PageHeader } from '../components/ui';

const PAY_METHOD = { cash: 'Cash', momo: 'MoMo', card: 'Card', bank: 'Bank', reversal: 'Refund / void', write_off: 'Written off' };
const money = (p) => pesewasToString(Math.max(0, p || 0));

export default function Customers() {
  const me = useAuth((s) => s.me);
  const perms = (me && me.permissions) || [];
  const can = (p) => p.split('|').some((x) => perms.includes(x));
  const [tab, setTab] = useState('customers');
  const tabs = [
    { value: 'customers', label: 'Customers' },
    ...(can('debt.view') ? [{ value: 'debts', label: 'Open debts' }, { value: 'payments', label: 'Debt payments' }] : []),
    ...(can('debt.view|report.financial') ? [{ value: 'ageing', label: 'Ageing' }] : []),
  ];
  return (
    <>
      <PageHeader title="Customers" subtitle="Customer accounts, loyalty and warehouse credit. Tills take cash and MoMo; credit is handled by the warehouse." />
      <Tabs tabs={tabs} value={tab} onChange={setTab} />
      {tab === 'customers' && <CustomerList can={can} />}
      {tab === 'debts' && <DebtList />}
      {tab === 'payments' && <PaymentList />}
      {tab === 'ageing' && <Ageing />}
    </>
  );
}

/* ================================================================== customers */
function CustomerList({ can }) {
  const [q, setQ] = useState('');
  const dq = useDebounced(q, 300);
  const [owing, setOwing] = useState(false);
  const [page, setPage] = useState(1);
  const [edit, setEdit] = useState(null); // {} new | customer
  const [detail, setDetail] = useState(null);
  const params = useMemo(() => ({ q: dq || undefined, owing: owing ? 1 : undefined, page, per_page: 25 }), [dq, owing, page]);
  const list = useApi(() => api.get('/v1/customers', params), [params]);
  const sum = (list.meta && list.meta.summary) || {};
  return (
    <>
      <div className="mb-4 grid gap-3 sm:grid-cols-3">
        <Stat label="Customers" value={number(sum.customers || 0)} />
        <Stat label="Owe the warehouse" value={number(sum.owing || 0)} sub="Customers with a balance" />
        <Stat label="Total credit outstanding" value={cedis(sum.total_debt || 0)} tone={sum.total_debt ? 'gold' : undefined} />
      </div>
      <div className="mb-3 flex flex-wrap items-center gap-3">
        <SearchBox className="w-full max-w-sm" value={q} onChange={(v) => { setQ(v); setPage(1); }} placeholder="Name, phone or email" />
        <label className="flex items-center gap-2 text-sm"><input type="checkbox" checked={owing} onChange={(e) => { setOwing(e.target.checked); setPage(1); }} className="rounded text-brand" /> Only customers who owe</label>
        {can('customer.manage') && <Button className="ml-auto" onClick={() => setEdit({})}>Add customer</Button>}
      </div>
      <Table loading={list.loading} error={list.error} rows={list.data} onRowClick={(r) => setDetail(r.id)} empty="No customers yet."
        columns={[
          { key: 'name', label: 'Name', render: (r) => <span className="font-semibold">{r.name}</span> },
          { key: 'phone', label: 'Phone', render: (r) => r.phone_display || r.phone },
          { key: 'sales_count', label: 'Visits', align: 'right' },
          { key: 'total_spent', label: 'Spent', align: 'right', render: (r) => cedis(r.total_spent) },
          { key: 'loyalty_points', label: 'Points', align: 'right', render: (r) => number(r.loyalty_points) },
          { key: 'credit_limit', label: 'Credit limit', align: 'right', render: (r) => (r.credit_limit ? cedis(r.credit_limit) : <span className="text-gray-400">none</span>) },
          { key: 'debt_balance', label: 'Owes', align: 'right', render: (r) => (r.debt_balance > 0 ? <span className="font-semibold text-accent-700">{cedis(r.debt_balance)}</span> : '—') },
          { key: 'last_visit', label: 'Last visit', render: (r) => (r.last_visit ? dateTime(r.last_visit) : '—') },
        ]} />
      <Pager meta={list.meta} onPage={setPage} />
      <CustomerForm customer={edit} can={can} onClose={() => setEdit(null)} onSaved={() => { setEdit(null); list.reload(); }} />
      <CustomerDetail id={detail} can={can} onClose={() => setDetail(null)} onEdit={(c) => { setDetail(null); setEdit(c); }} />
    </>
  );
}

function CustomerForm({ customer, can, onClose, onSaved }) {
  const isNew = customer && !customer.id;
  const [f, setF] = useState({});
  const open = Boolean(customer);
  const val = (k, d = '') => (f[k] !== undefined ? f[k] : customer && customer[k] !== undefined && customer[k] !== null ? customer[k] : d);
  const set = (k) => (e) => setF({ ...f, [k]: e.target.type === 'checkbox' ? e.target.checked : e.target.value });
  const canCredit = can('debt.write_off|settings.manage');
  const close = () => { setF({}); onClose(); };
  const limit = f.credit_limit !== undefined ? f.credit_limit : customer && customer.credit_limit ? money(customer.credit_limit) : '';

  async function submit() {
    const body = {
      name: val('name'), phone: val('phone'), email: val('email') || null, address: val('address') || null, notes: val('notes') || null,
      marketing_consent: Boolean(val('marketing_consent', false)),
      ...(canCredit ? { credit_limit: limit === '' ? '0.00' : money(toPesewas(limit)) } : {}),
    };
    if (isNew && canCredit && f.opening_debt) body.opening_debt = money(toPesewas(f.opening_debt));
    if (isNew) await api.post('/v1/customers', body);
    else await api.patch(`/v1/customers/${customer.id}`, { ...body, row_version: customer.row_version });
    toast.ok('Customer saved');
    setF({});
    onSaved();
  }

  return (
    <FormModal open={open} title={isNew ? 'Add customer' : `Edit ${customer && customer.name}`} onClose={close} onSubmit={submit}>
      {(err) => (
        <>
          <Input label="Full name or business name" value={val('name')} onChange={set('name')} error={err.name} required />
          <div className="grid grid-cols-2 gap-3">
            <Input label="Phone" placeholder="024 000 0000" value={val('phone')} onChange={set('phone')} error={err.phone} required />
            <Input label="Email (optional)" type="email" value={val('email')} onChange={set('email')} error={err.email} />
          </div>
          <Input label="Address (optional)" value={val('address')} onChange={set('address')} error={err.address} />
          {canCredit ? (
            <div className="grid grid-cols-2 gap-3">
              <Input label="Warehouse credit limit (₵)" hint="0 = cash customer only" inputMode="decimal" value={limit} onChange={set('credit_limit')} error={err.credit_limit} />
              {isNew && <Input label="Opening balance owed (₵)" hint="Debt carried over from before" inputMode="decimal" value={f.opening_debt || ''} onChange={set('opening_debt')} error={err.opening_debt} />}
            </div>
          ) : <p className="text-xs text-gray-500">Only a manager can give a customer warehouse credit.</p>}
          <Textarea label="Notes" value={val('notes')} onChange={set('notes')} rows={2} />
          <Checkbox label="Customer agrees to receive SMS offers" checked={Boolean(val('marketing_consent', false))} onChange={set('marketing_consent')} />
        </>
      )}
    </FormModal>
  );
}

function CustomerDetail({ id, can, onClose, onEdit }) {
  const me = useAuth((s) => s.me);
  const c = useApi(() => (id ? api.get(`/v1/customers/${id}`) : Promise.resolve({ data: null })), [id]);
  const debts = useApi(() => (id && can('debt.view') ? api.get(`/v1/customers/${id}/debts`) : Promise.resolve({ data: null })), [id]);
  const loyalty = useApi(() => (id ? api.get(`/v1/customers/${id}/loyalty`) : Promise.resolve({ data: null })), [id]);
  const [pay, setPay] = useState(false);
  const [writeOff, setWriteOff] = useState(false);
  const [tab, setTab] = useState('debts');
  const x = c.data;
  const d = debts.data;
  const warehouses = ((me && me.locations) || []).filter((l) => l.type !== 'branch');
  const reload = () => { c.reload(); debts.reload(); };

  return (
    <>
      <Modal open={Boolean(id)} wide title={x ? x.name : 'Customer'} subtitle={x ? `${x.phone_display || x.phone || ''}${x.email ? ` · ${x.email}` : ''}` : ''} onClose={onClose}
        footer={x && <>
          {can('customer.manage') && <Button variant="outline" onClick={() => onEdit(x)}>Edit</Button>}
          {can('debt.write_off') && x.debt_balance > 0 && <Button variant="ghost" onClick={() => setWriteOff(true)}>Write off</Button>}
          {can('debt.collect') && x.debt_balance > 0 && <Button onClick={() => setPay(true)} disabled={!warehouses.length} title={warehouses.length ? '' : 'Debt payments are taken at a warehouse you work at'}>Receive payment</Button>}
        </>}>
        {c.error && <Alert>{c.error}</Alert>}
        {x && (
          <div className="space-y-4">
            <dl className="grid grid-cols-2 gap-3 sm:grid-cols-5">
              <KV label="Owes">{x.debt_balance > 0 ? <span className="font-bold text-accent-700">{cedis(x.debt_balance)}</span> : 'Nothing'}</KV>
              <KV label="Credit limit">{x.credit_limit ? cedis(x.credit_limit) : 'No credit'}</KV>
              <KV label="Loyalty points">{number(x.loyalty_points)}</KV>
              <KV label="Visits">{x.sales_count}</KV>
              <KV label="Total spent">{cedis(x.total_spent)}</KV>
            </dl>
            {x.credit_limit > 0 && (
              <div>
                <div className="h-2 overflow-hidden rounded-full bg-gray-100">
                  <div className={x.debt_balance > x.credit_limit ? 'h-full bg-red-500' : 'h-full bg-accent'} style={{ width: `${Math.min(100, (100 * x.debt_balance) / x.credit_limit)}%` }} />
                </div>
                <p className="mt-1 text-xs text-gray-500">{cedis(Math.max(0, x.credit_limit - x.debt_balance))} of credit still available at the warehouse.</p>
              </div>
            )}
            {!warehouses.length && x.debt_balance > 0 && can('debt.collect') && <Alert tone="blue">Credit payments are received at a warehouse. You are not assigned to one.</Alert>}
            <Tabs value={tab} onChange={setTab} tabs={[{ value: 'debts', label: 'Debts' }, { value: 'payments', label: 'Payments' }, { value: 'loyalty', label: 'Loyalty' }]} />
            {tab === 'debts' && (
              <Table rows={d ? d.debts : null} loading={debts.loading} empty="No credit sales." columns={[
                { key: 'sale_no', label: 'Sale', render: (r) => r.sale_no || r.note || 'Opening balance' },
                { key: 'created_at', label: 'Date', render: (r) => dateTime(r.created_at) },
                { key: 'due_date', label: 'Due', render: (r) => <>{r.due_date}{r.overdue && <Badge tone="red" className="ml-2">{r.days_overdue} days late</Badge>}</> },
                { key: 'amount', label: 'Amount', align: 'right', render: (r) => cedis(r.amount) },
                { key: 'outstanding', label: 'Outstanding', align: 'right', render: (r) => (r.outstanding > 0 ? <b>{cedis(r.outstanding)}</b> : <Badge tone="green">paid</Badge>) },
              ]} />
            )}
            {tab === 'payments' && (
              <Table rows={d ? d.payments : null} loading={debts.loading} empty="No payments yet." columns={[
                { key: 'created_at', label: 'Date', render: (r) => dateTime(r.created_at) },
                { key: 'method', label: 'Method', render: (r) => `${PAY_METHOD[r.method] || r.method}${r.momo_network ? ` (${r.momo_network.toUpperCase()})` : ''}` },
                { key: 'reference', label: 'Reference' },
                { key: 'received_by', label: 'Received by' },
                { key: 'amount', label: 'Amount', align: 'right', render: (r) => cedis(r.amount) },
              ]} />
            )}
            {tab === 'loyalty' && (
              <Table rows={loyalty.data ? loyalty.data.history : null} loading={loyalty.loading} empty="No points yet." columns={[
                { key: 'type', label: 'Type' },
                { key: 'sale_no', label: 'Sale' },
                { key: 'points', label: 'Points', align: 'right', render: (r) => (r.points > 0 ? `+${r.points}` : r.points) },
                { key: 'balance_after', label: 'Balance', align: 'right' },
              ]} />
            )}
          </div>
        )}
      </Modal>
      <PayDebt open={pay} customer={x} warehouses={warehouses} debts={d ? d.debts.filter((r) => r.outstanding > 0) : []} onClose={() => setPay(false)}
        onDone={() => { setPay(false); reload(); }} />
      <WriteOff open={writeOff} customer={x} onClose={() => setWriteOff(false)} onDone={() => { setWriteOff(false); reload(); }} />
    </>
  );
}

function PayDebt({ open, customer, warehouses, debts, onClose, onDone }) {
  const [f, setF] = useState({});
  const [key, setKey] = useState(uuid);
  const set = (k) => (e) => setF({ ...f, [k]: e.target.value });
  const method = f.method || 'cash';
  const close = () => { setF({}); onClose(); };
  async function submit() {
    const body = {
      amount: money(toPesewas(f.amount || '0')), method, location_id: Number(f.location_id || (warehouses[0] && warehouses[0].id)), client_uuid: key,
      momo_network: method === 'momo' ? f.momo_network || 'mtn' : null, reference: f.reference || null, note: f.note || null, debt_id: f.debt_id ? Number(f.debt_id) : null,
    };
    const r = await api.post(`/v1/customers/${customer.id}/debt-payments`, body, { idem: key });
    toast.ok(`Payment of ${cedis(toPesewas(body.amount))} recorded. Balance now ${cedis(r.data.balance)}.`);
    setF({}); setKey(uuid());
    onDone();
  }
  if (!customer) return null;
  return (
    <FormModal open={open} title={`Receive payment from ${customer.name}`} subtitle={`Owes ${cedis(customer.debt_balance)}. The oldest debts are paid first.`} onClose={close} onSubmit={submit} submitLabel="Record payment">
      {(err) => (
        <>
          <div className="grid grid-cols-2 gap-3">
            <Input label="Amount (₵)" inputMode="decimal" value={f.amount || ''} onChange={set('amount')} error={err.amount} required autoFocus />
            <Select label="Received at" value={f.location_id || (warehouses[0] && warehouses[0].id) || ''} onChange={set('location_id')} error={err.location_id}>
              {warehouses.map((w) => <option key={w.id} value={w.id}>{w.name}</option>)}
            </Select>
          </div>
          <div className="flex gap-2">
            {[['cash', 'Cash'], ['momo', 'MoMo'], ['bank', 'Bank'], ['card', 'Card']].map(([k, l]) => (
              <button key={k} type="button" onClick={() => setF({ ...f, method: k })} className={`flex-1 rounded-lg border px-3 py-2 text-sm font-semibold ${method === k ? 'border-brand bg-brand text-white' : 'border-gray-300'}`}>{l}</button>
            ))}
          </div>
          <button type="button" className="text-sm font-semibold text-brand" onClick={() => setF({ ...f, amount: money(customer.debt_balance) })}>Pay the full balance ({cedis(customer.debt_balance)})</button>
          {method === 'momo' && (
            <Select label="MoMo network" value={f.momo_network || 'mtn'} onChange={set('momo_network')}>
              <option value="mtn">MTN MoMo</option><option value="telecel">Telecel Cash</option><option value="at">AT Money</option>
            </Select>
          )}
          {method !== 'cash' && <Input label="Transaction reference" value={f.reference || ''} onChange={set('reference')} error={err.reference} />}
          {debts.length > 1 && (
            <Select label="Apply to" value={f.debt_id || ''} onChange={set('debt_id')} hint="Leave as oldest first unless the customer asks otherwise">
              <option value="">Oldest debts first</option>
              {debts.map((d) => <option key={d.id} value={d.id}>{d.sale_no || 'Opening balance'} · {cedis(d.outstanding)} due {d.due_date}</option>)}
            </Select>
          )}
          <Input label="Note (optional)" value={f.note || ''} onChange={set('note')} />
        </>
      )}
    </FormModal>
  );
}

function WriteOff({ open, customer, onClose, onDone }) {
  const [amount, setAmount] = useState('');
  const [reason, setReason] = useState('');
  async function submit() {
    await withStepUp(() => api.post(`/v1/customers/${customer.id}/debt-write-off`, { amount: money(toPesewas(amount)), reason, client_uuid: uuid() }));
    toast.ok('Debt written off');
    setAmount(''); setReason('');
    onDone();
  }
  if (!customer) return null;
  return (
    <FormModal open={open} danger title={`Write off debt — ${customer.name}`} subtitle="Use only for money that will never be collected. You will confirm your password." onClose={onClose} onSubmit={submit} submitLabel="Write off">
      {(err) => (
        <>
          <Input label="Amount (₵)" inputMode="decimal" value={amount} onChange={(e) => setAmount(e.target.value)} error={err.amount} required />
          <button type="button" className="text-sm font-semibold text-brand" onClick={() => setAmount(money(customer.debt_balance))}>Whole balance ({cedis(customer.debt_balance)})</button>
          <Textarea label="Reason" value={reason} onChange={(e) => setReason(e.target.value)} error={err.reason} required minLength={5} />
        </>
      )}
    </FormModal>
  );
}

/* ================================================================== debts */
function DebtList() {
  const [q, setQ] = useState('');
  const dq = useDebounced(q, 300);
  const [overdue, setOverdue] = useState(false);
  const [page, setPage] = useState(1);
  const params = useMemo(() => ({ q: dq || undefined, overdue: overdue ? 1 : undefined, page, per_page: 25 }), [dq, overdue, page]);
  const list = useApi(() => api.get('/v1/debts', params), [params]);
  return (
    <>
      <div className="mb-3 flex flex-wrap items-center gap-3">
        <SearchBox className="w-full max-w-sm" value={q} onChange={(v) => { setQ(v); setPage(1); }} placeholder="Customer or sale number" />
        <label className="flex items-center gap-2 text-sm"><input type="checkbox" checked={overdue} onChange={(e) => { setOverdue(e.target.checked); setPage(1); }} className="rounded text-brand" /> Overdue only</label>
      </div>
      <Table loading={list.loading} error={list.error} rows={list.data} empty="No open debts. Everyone has paid."
        columns={[
          { key: 'customer', label: 'Customer', render: (r) => <span className="font-semibold">{r.customer}</span> },
          { key: 'sale_no', label: 'Sale', render: (r) => r.sale_no || 'Opening balance' },
          { key: 'created_at', label: 'Date', render: (r) => dateTime(r.created_at) },
          { key: 'due_date', label: 'Due', render: (r) => <>{r.due_date}{r.overdue && <Badge tone="red" className="ml-2">{r.days_overdue}d late</Badge>}</> },
          { key: 'amount', label: 'Amount', align: 'right', render: (r) => cedis(r.amount) },
          { key: 'outstanding', label: 'Outstanding', align: 'right', render: (r) => <b>{cedis(r.outstanding)}</b> },
        ]} />
      <Pager meta={list.meta} onPage={setPage} />
    </>
  );
}

function PaymentList() {
  const [page, setPage] = useState(1);
  const [method, setMethod] = useState('');
  const params = useMemo(() => ({ method: method || undefined, page, per_page: 25 }), [method, page]);
  const list = useApi(() => api.get('/v1/debt-payments', params), [params]);
  return (
    <>
      <div className="mb-3 w-56">
        <Select value={method} onChange={(e) => { setMethod(e.target.value); setPage(1); }} aria-label="Method">
          <option value="">All methods</option>
          {Object.entries(PAY_METHOD).map(([k, v]) => <option key={k} value={k}>{v}</option>)}
        </Select>
      </div>
      <Table loading={list.loading} error={list.error} rows={list.data} empty="No debt payments yet."
        columns={[
          { key: 'created_at', label: 'Date', render: (r) => dateTime(r.created_at) },
          { key: 'customer', label: 'Customer', render: (r) => <span className="font-semibold">{r.customer}</span> },
          { key: 'method', label: 'Method', render: (r) => `${PAY_METHOD[r.method] || r.method}${r.momo_network ? ` (${r.momo_network.toUpperCase()})` : ''}` },
          { key: 'reference', label: 'Reference' },
          { key: 'received_by', label: 'Received by' },
          { key: 'amount', label: 'Amount', align: 'right', render: (r) => cedis(r.amount) },
        ]} />
      <Pager meta={list.meta} onPage={setPage} />
    </>
  );
}

function Ageing() {
  const a = useApi(() => api.get('/v1/debts/ageing'), []);
  const b = (a.data && a.data.buckets) || {};
  const cols = [['current', 'Not yet due'], ['d1_30', '1–30 days'], ['d31_60', '31–60 days'], ['d61_90', '61–90 days'], ['d90_plus', 'Over 90 days']];
  return (
    <>
      <div className="mb-4 grid gap-3 sm:grid-cols-3 lg:grid-cols-6">
        <Stat label="Total owed" value={cedis((a.data && a.data.total) || 0)} />
        {cols.map(([k, l]) => <Stat key={k} label={l} value={cedis(b[k] || 0)} tone={k === 'd90_plus' && b[k] ? 'red' : k !== 'current' && b[k] ? 'gold' : undefined} />)}
      </div>
      <Table loading={a.loading} error={a.error} rows={a.data ? a.data.customers : null} rowKey="customer_id" empty="Nobody owes anything."
        columns={[
          { key: 'customer', label: 'Customer', render: (r) => <span className="font-semibold">{r.customer}</span> },
          ...cols.map(([k, l]) => ({ key: k, label: l, align: 'right', render: (r) => (r[k] ? cedis(r[k]) : '—') })),
          { key: 'total', label: 'Total', align: 'right', render: (r) => <b>{cedis(r.total)}</b> },
        ]} />
    </>
  );
}
