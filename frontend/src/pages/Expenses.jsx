// Expenses: branches record spending (fuel, ECG, repairs) with an optional receipt photo;
// someone else approves or rejects it (maker-checker). Approved expenses feed the P&L report.
import { useState } from 'react';
import { api } from '../lib/api';
import { uuid } from '../lib/b64';
import { useAuth, usePermission } from '../stores/auth';
import { cedis, dateTime } from '../lib/money';
import { ConfirmModal, FormModal, KV, Modal, Pager, SearchBox, Select, Stat, Table, Tabs, Textarea, toast, useApi, useDebounced } from '../components/kit';
import { Alert, Badge, Button, Input, PageHeader } from '../components/ui';
import { withStepUp } from '../components/StepUp';
import Icon from '../components/Icon';

const TONE = { pending: 'gold', approved: 'green', rejected: 'red', void: 'gray' };
const today = () => new Date().toISOString().slice(0, 10);
const monthStart = () => `${today().slice(0, 8)}01`;

function ExpenseForm({ open, onClose, onSaved, categories }) {
  const me = useAuth((s) => s.me);
  const locs = (me && me.locations) || [];
  const blank = { location_id: '', category_id: '', amount: '', expense_date: today(), payee: '', payment_method: 'cash', reference: '', description: '' };
  const [f, setF] = useState(blank);
  const [file, setFile] = useState(null);
  const [clientUuid, setClientUuid] = useState(uuid);
  const set = (k) => (e) => setF({ ...f, [k]: e.target.value });
  const close = () => { setF(blank); setFile(null); setClientUuid(uuid()); onClose(); };
  const submit = async () => {
    const r = await api.post('/v1/expenses', {
      ...f, location_id: Number(f.location_id || (locs[0] && locs[0].id)), category_id: Number(f.category_id),
      payee: f.payee || null, reference: f.reference || null, description: f.description || null, client_uuid: clientUuid,
    });
    if (file) {
      try { await api.upload(`/v1/expenses/${r.data.id}/receipt`, file); } catch (e) { toast.error(`Saved, but the receipt photo failed: ${e.message}`); }
    }
    toast.ok('Expense recorded — waiting for approval');
    close(); onSaved();
  };
  return (
    <FormModal open={open} title="Record an expense" subtitle="It needs approval by someone else before it counts in profit." onClose={close} onSubmit={submit} submitLabel="Record expense">
      {(err) => (
        <div className="grid gap-3 sm:grid-cols-2">
          <Select label="Branch / warehouse" value={f.location_id} onChange={set('location_id')} error={err.location_id}>
            {locs.map((l) => <option key={l.id} value={l.id}>{l.name}</option>)}
          </Select>
          <Select label="Category" value={f.category_id} onChange={set('category_id')} error={err.category_id} required>
            <option value="">Choose…</option>
            {categories.map((c) => <option key={c.id} value={c.id}>{c.name}</option>)}
          </Select>
          <Input label="Amount (₵)" inputMode="decimal" value={f.amount} onChange={set('amount')} error={err.amount} required />
          <Input label="Date" type="date" max={today()} value={f.expense_date} onChange={set('expense_date')} error={err.expense_date} required />
          <Input label="Paid to" value={f.payee} onChange={set('payee')} error={err.payee} placeholder="e.g. ECG, Shell Spintex" />
          <Select label="Paid by" value={f.payment_method} onChange={set('payment_method')} error={err.payment_method}>
            <option value="cash">Cash</option><option value="momo">MoMo</option><option value="bank">Bank</option><option value="cheque">Cheque</option><option value="card">Card</option>
          </Select>
          <Input label="Reference / receipt no." value={f.reference} onChange={set('reference')} error={err.reference} />
          <label className="block text-sm">
            <span className="mb-1 block font-medium text-gray-700">Receipt photo (optional)</span>
            <input type="file" accept="image/*,application/pdf" capture="environment" onChange={(e) => setFile(e.target.files[0] || null)} className="block w-full text-sm" />
          </label>
          <div className="sm:col-span-2"><Textarea label="What was it for?" rows={2} value={f.description} onChange={set('description')} error={err.description} /></div>
        </div>
      )}
    </FormModal>
  );
}

function ExpenseDetail({ id, onClose, onChanged }) {
  const me = useAuth((s) => s.me);
  const canApprove = usePermission('expense.approve');
  const canCreate = usePermission('expense.create');
  const d = useApi(() => (id ? api.get(`/v1/expenses/${id}`) : Promise.resolve({ data: null })), [id]);
  const [rej, setRej] = useState(false);
  const [voiding, setVoiding] = useState(false);
  const [busy, setBusy] = useState(false);
  const e = d.data;
  const reload = () => { d.reload(); onChanged(); };
  const mine = e && me && e.created_by_id === me.user.id;
  const approve = async () => {
    setBusy(true);
    try { await api.post(`/v1/expenses/${e.id}/approve`); toast.ok('Expense approved'); reload(); } catch (err) { toast.error(err.message); } finally { setBusy(false); }
  };
  const upload = async (file) => {
    if (!file) return;
    try { await api.upload(`/v1/expenses/${e.id}/receipt`, file); toast.ok('Receipt attached'); reload(); } catch (err) { toast.error(err.message); }
  };
  return (
    <>
      <Modal open={Boolean(id)} title={e ? `${cedis(e.amount)} · ${e.category}` : 'Expense'} subtitle={e ? `${e.location} · ${e.expense_date}` : ''} onClose={onClose}
        footer={e && canApprove && (
          <>
            {e.status === 'approved' && <Button variant="outline" onClick={() => setVoiding(true)}>Void</Button>}
            {e.status === 'pending' && <Button variant="outline" disabled={mine} onClick={() => setRej(true)}>Reject</Button>}
            {e.status === 'pending' && <Button loading={busy} disabled={mine} title={mine ? 'Someone else must approve your own expense' : ''} onClick={approve}>Approve</Button>}
          </>
        )}>
        {d.error && <Alert>{d.error}</Alert>}
        {e && (
          <div className="space-y-4">
            {mine && e.status === 'pending' && <Alert tone="blue">You recorded this expense, so another approver must approve it.</Alert>}
            <dl className="grid gap-3 sm:grid-cols-2">
              <KV label="Status"><Badge tone={TONE[e.status]}>{e.status}</Badge></KV>
              <KV label="Paid to">{e.payee}</KV>
              <KV label="Paid by">{e.payment_method}</KV>
              <KV label="Reference">{e.reference}</KV>
              <KV label="Recorded by">{`${e.created_by} · ${dateTime(e.created_at)}`}</KV>
              <KV label={e.status === 'rejected' ? 'Rejected by' : 'Approved by'}>{e.approved_by ? `${e.approved_by} · ${dateTime(e.approved_at)}` : null}</KV>
            </dl>
            {e.description && <p className="text-sm text-gray-700">{e.description}</p>}
            {e.rejection_reason && <Alert>{e.rejection_reason}</Alert>}
            {e.has_receipt ? (
              <Button size="sm" variant="outline" onClick={() => api.download(`/v1/expenses/${e.id}/receipt`, null, { open: true }).catch((err) => toast.error(err.message))}>View receipt</Button>
            ) : canCreate && e.status === 'pending' && (
              <label className="inline-block cursor-pointer rounded-lg border border-dashed border-gray-300 px-3 py-1.5 text-sm text-gray-600 hover:bg-gray-50">
                Attach receipt photo
                <input type="file" accept="image/*,application/pdf" capture="environment" className="hidden" onChange={(ev) => upload(ev.target.files[0])} />
              </label>
            )}
          </div>
        )}
      </Modal>
      <ConfirmModal open={rej} askReason title="Reject this expense?" confirmLabel="Reject" danger onClose={() => setRej(false)}
        onConfirm={async (reason) => { await api.post(`/v1/expenses/${e.id}/reject`, { reason }); toast.ok('Expense rejected'); reload(); }} />
      <ConfirmModal open={voiding} askReason title="Void an approved expense?" message="It is removed from profit reports. Use this for mistakes only." confirmLabel="Void" danger onClose={() => setVoiding(false)}
        onConfirm={(reason) => withStepUp(() => api.post(`/v1/expenses/${e.id}/void`, { reason })).then(() => { toast.ok('Expense voided'); reload(); })} />
    </>
  );
}

function Categories({ categories, reload }) {
  const canEdit = usePermission('expense.approve|settings.manage');
  const [edit, setEdit] = useState(null);
  const [name, setName] = useState('');
  const [del, setDel] = useState(null);
  const save = async () => {
    if (edit && edit.id) await api.patch(`/v1/expense-categories/${edit.id}`, { name, row_version: edit.row_version });
    else await api.post('/v1/expense-categories', { name });
    toast.ok('Category saved'); setEdit(null); reload();
  };
  return (
    <>
      {canEdit && <div className="mb-3 flex justify-end"><Button onClick={() => { setName(''); setEdit({}); }}><Icon name="plus" className="h-4 w-4" /> New category</Button></div>}
      <Table rows={categories} empty="No categories."
        columns={[
          { key: 'name', label: 'Category', render: (r) => <span className="font-medium">{r.name}</span> },
          { key: 'expense_count', label: 'Expenses', align: 'right' },
          { key: 'actions', label: '', align: 'right', render: (r) => canEdit && (
            <span className="flex justify-end gap-1">
              <Button size="sm" variant="ghost" onClick={() => { setName(r.name); setEdit(r); }}>Rename</Button>
              <Button size="sm" variant="ghost" onClick={() => setDel(r)}>Remove</Button>
            </span>
          ) },
        ]} />
      <FormModal open={edit !== null} title={edit && edit.id ? 'Rename category' : 'New category'} onClose={() => setEdit(null)} onSubmit={save}>
        {(err) => <Input label="Name" value={name} onChange={(e) => setName(e.target.value)} error={err.name} required autoFocus />}
      </FormModal>
      <ConfirmModal open={Boolean(del)} danger title={`Remove ${del ? del.name : ''}?`} message="Existing expenses keep their category." confirmLabel="Remove" onClose={() => setDel(null)}
        onConfirm={async () => { await api.del(`/v1/expense-categories/${del.id}`); toast.ok('Category removed'); reload(); }} />
    </>
  );
}

export default function Expenses() {
  const me = useAuth((s) => s.me);
  const canCreate = usePermission('expense.create');
  const [tab, setTab] = useState('list');
  const [status, setStatus] = useState('');
  const [loc, setLoc] = useState('');
  const [cat, setCat] = useState('');
  const [from, setFrom] = useState(monthStart());
  const [to, setTo] = useState(today());
  const [q, setQ] = useState('');
  const dq = useDebounced(q);
  const [page, setPage] = useState(1);
  const [creating, setCreating] = useState(false);
  const [openId, setOpenId] = useState(null);
  const cats = useApi(() => api.get('/v1/expense-categories'), []);
  const list = useApi(() => api.get('/v1/expenses', {
    status: status || undefined, location_id: loc || undefined, category_id: cat || undefined, from: from || undefined, to: to || undefined, q: dq || undefined, page, per_page: 25,
  }), [status, loc, cat, from, to, dq, page]);
  const t = (list.meta && list.meta.totals) || {};
  const reset = (fn) => (e) => { fn(e.target ? e.target.value : e); setPage(1); };
  return (
    <>
      <PageHeader title="Expenses" subtitle="Branch spending with receipts and approval"
        actions={canCreate && <Button onClick={() => setCreating(true)}><Icon name="plus" className="h-4 w-4" /> Record expense</Button>} />
      <Tabs tabs={[{ value: 'list', label: 'Expenses' }, { value: 'categories', label: 'Categories' }]} value={tab} onChange={setTab} />
      {tab === 'list' ? (
        <>
          <div className="mb-4 grid gap-3 sm:grid-cols-3">
            <Stat label="Approved" value={cedis(t.approved || 0)} sub={`${from} to ${to}`} />
            <Stat label="Waiting for approval" value={cedis(t.pending || 0)} tone="gold" sub={`${t.pending_count || 0} expenses`} />
            <Stat label="Records" value={list.meta ? list.meta.total : '—'} />
          </div>
          <div className="mb-3 grid gap-2 md:grid-cols-3 xl:grid-cols-6">
            <SearchBox value={q} onChange={reset(setQ)} placeholder="Payee, reference, note" />
            <Select value={status} onChange={reset(setStatus)} aria-label="Status">
              <option value="">Any status</option>{Object.keys(TONE).map((s) => <option key={s} value={s}>{s}</option>)}
            </Select>
            <Select value={loc} onChange={reset(setLoc)} aria-label="Location">
              <option value="">All locations</option>{((me && me.locations) || []).map((l) => <option key={l.id} value={l.id}>{l.name}</option>)}
            </Select>
            <Select value={cat} onChange={reset(setCat)} aria-label="Category">
              <option value="">All categories</option>{(cats.data || []).map((c) => <option key={c.id} value={c.id}>{c.name}</option>)}
            </Select>
            <Input type="date" value={from} max={to} onChange={reset(setFrom)} aria-label="From" />
            <Input type="date" value={to} min={from} onChange={reset(setTo)} aria-label="To" />
          </div>
          <Table loading={list.loading} error={list.error} rows={list.data} onRowClick={(r) => setOpenId(r.id)} empty="No expenses for these filters."
            columns={[
              { key: 'expense_date', label: 'Date' },
              { key: 'location', label: 'Location' },
              { key: 'category', label: 'Category' },
              { key: 'payee', label: 'Paid to' },
              { key: 'created_by', label: 'Recorded by' },
              { key: 'has_receipt', label: 'Receipt', render: (r) => (r.has_receipt ? <Badge tone="green">Yes</Badge> : <Badge>No</Badge>) },
              { key: 'status', label: 'Status', render: (r) => <Badge tone={TONE[r.status]}>{r.status}</Badge> },
              { key: 'amount', label: 'Amount', align: 'right', render: (r) => cedis(r.amount) },
            ]} />
          <Pager meta={list.meta} onPage={setPage} />
        </>
      ) : (
        <Categories categories={cats.data || []} reload={cats.reload} />
      )}
      <ExpenseForm open={creating} categories={cats.data || []} onClose={() => setCreating(false)} onSaved={list.reload} />
      <ExpenseDetail id={openId} onClose={() => setOpenId(null)} onChanged={list.reload} />
    </>
  );
}
