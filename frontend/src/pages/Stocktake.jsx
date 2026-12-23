// Stocktake (inventory audit): create → start (freezes a snapshot of system quantities) →
// count shelf by shelf (scan to jump to a product) → submit → a different person approves,
// which posts the variances as audit adjustments. Sales can continue while counting: the
// variance accounts for stock that moved after the snapshot.
import { useEffect, useMemo, useRef, useState } from 'react';
import { api } from '../lib/api';
import { useAuth, usePermission } from '../stores/auth';
import { useLookup } from '../lib/lookups';
import { cedis, dateTime, qty as fmtQty } from '../lib/money';
import { Checkbox, ConfirmModal, FormModal, Modal, Pager, SearchBox, Select, Stat, Table, Textarea, toast, useApi } from '../components/kit';
import { Alert, Badge, Button, PageHeader } from '../components/ui';
import Icon from '../components/Icon';

const TONE = { draft: 'gray', counting: 'blue', submitted: 'gold', posted: 'green', approved: 'green', rejected: 'red', cancelled: 'gray' };

function NewAudit({ open, onClose, onSaved }) {
  const me = useAuth((s) => s.me);
  const categories = useLookup('categories');
  const locs = (me && me.locations) || [];
  const [f, setF] = useState({ location_id: '', scope: 'full', category_ids: [], notes: '' });
  const submit = async () => {
    const r = await api.post('/v1/inventory-audits', {
      location_id: Number(f.location_id || (locs[0] && locs[0].id)), scope: f.scope,
      category_ids: f.scope === 'category' ? f.category_ids : undefined, notes: f.notes || null,
    });
    toast.ok(`${r.data.audit_no} created`); onClose(); onSaved(r.data.id);
  };
  const toggle = (id) => setF((o) => ({ ...o, category_ids: o.category_ids.includes(id) ? o.category_ids.filter((x) => x !== id) : [...o.category_ids, id] }));
  return (
    <FormModal open={open} title="New stocktake" subtitle="One stocktake at a time per location." onClose={onClose} onSubmit={submit} submitLabel="Create">
      {(err) => (
        <div className="space-y-3">
          <Select label="Location" value={f.location_id} onChange={(e) => setF({ ...f, location_id: e.target.value })} error={err.location_id}>
            {locs.map((l) => <option key={l.id} value={l.id}>{l.name}</option>)}
          </Select>
          <Select label="What to count" value={f.scope} onChange={(e) => setF({ ...f, scope: e.target.value })} error={err.scope}>
            <option value="full">Everything (full count)</option>
            <option value="category">Some categories (cycle count)</option>
          </Select>
          {f.scope === 'category' && (
            <div className="grid max-h-48 gap-1 overflow-y-auto rounded-lg border border-gray-200 p-3 sm:grid-cols-2">
              {categories.map((c) => <Checkbox key={c.id} label={c.name} checked={f.category_ids.includes(c.id)} onChange={() => toggle(c.id)} />)}
              {err.category_ids && <p className="text-xs text-red-600">{err.category_ids}</p>}
            </div>
          )}
          <Textarea label="Notes" rows={2} value={f.notes} onChange={(e) => setF({ ...f, notes: e.target.value })} />
        </div>
      )}
    </FormModal>
  );
}

function AuditDetail({ id, onClose, onChanged }) {
  const me = useAuth((s) => s.me);
  const canCreate = usePermission('audit.create');
  const canCount = usePermission('audit.count');
  const canApprove = usePermission('audit.approve');
  const d = useApi(() => (id ? api.get(`/v1/inventory-audits/${id}`) : Promise.resolve({ data: null })), [id]);
  const a = d.data;
  const [counts, setCounts] = useState({});
  const [q, setQ] = useState('');
  const [onlyUncounted, setOnlyUncounted] = useState(false);
  const [busy, setBusy] = useState('');
  const [reject, setReject] = useState(false);
  const [cancel, setCancel] = useState(false);
  const scanRef = useRef(null);
  useEffect(() => { setCounts({}); setQ(''); }, [id]);
  const dirty = Object.keys(counts).length > 0;
  const reload = () => { d.reload(); onChanged(); };
  const run = async (fn, msg) => {
    setBusy(msg);
    try { await fn(); toast.ok(msg); reload(); } catch (e) { toast.error(e.message); } finally { setBusy(''); }
  };
  const save = () => run(async () => {
    await api.put(`/v1/inventory-audits/${a.id}/counts`, { items: Object.entries(counts).map(([pid, v]) => ({ product_id: Number(pid), counted_qty: v === '' ? null : v })) });
    setCounts({});
  }, 'Counts saved');
  const items = useMemo(() => {
    if (!a) return [];
    const needle = q.trim().toLowerCase();
    return a.items.filter((i) => (!needle || i.name.toLowerCase().includes(needle) || (i.sku || '').toLowerCase() === needle || (i.barcode || '').toLowerCase() === needle || (i.sku || '').toLowerCase().includes(needle))
      && (!onlyUncounted || (i.counted_qty === null && counts[i.product_id] === undefined)));
  }, [a, q, onlyUncounted, counts]);
  const onScan = (e) => {
    if (e.key !== 'Enter' || !a) return;
    const code = q.trim().toLowerCase();
    const hit = a.items.find((i) => (i.barcode || '').toLowerCase() === code || (i.sku || '').toLowerCase() === code);
    if (hit) {
      const cur = counts[hit.product_id] ?? hit.counted_qty ?? '0';
      setCounts({ ...counts, [hit.product_id]: String(Number(cur) + 1) });
      setQ('');
      toast.ok(`${hit.name}: ${Number(cur) + 1}`);
    }
  };
  const mine = a && me && (a.submitted_by_id === me.user.id || a.created_by_id === me.user.id);
  const showExpected = canApprove || (a && a.status !== 'counting');
  return (
    <>
      <Modal open={Boolean(id)} wide title={a ? `${a.audit_no} · ${a.location}` : 'Stocktake'} subtitle={a ? `${a.scope === 'full' ? 'Full count' : 'Cycle count'} · ${a.counted_count}/${a.line_count} counted${a.snapshot_at ? ` · snapshot ${dateTime(a.snapshot_at)}` : ''}` : ''} onClose={onClose}
        footer={a && (
          <>
            {canCreate && ['draft', 'counting', 'submitted'].includes(a.status) && <Button variant="outline" onClick={() => setCancel(true)}>Cancel stocktake</Button>}
            {canCreate && a.status === 'draft' && <Button loading={busy === 'Counting started'} onClick={() => run(() => api.post(`/v1/inventory-audits/${a.id}/start`), 'Counting started')}>Start counting</Button>}
            {canCount && a.status === 'counting' && <Button variant="outline" disabled={!dirty} loading={busy === 'Counts saved'} onClick={save}>Save counts</Button>}
            {canCount && a.status === 'counting' && <Button disabled={dirty} title={dirty ? 'Save your counts first' : ''} loading={busy === 'Submitted for approval'} onClick={() => run(() => api.post(`/v1/inventory-audits/${a.id}/submit`), 'Submitted for approval')}>Submit</Button>}
            {canApprove && a.status === 'submitted' && <Button variant="outline" disabled={mine} onClick={() => setReject(true)}>Send back</Button>}
            {canApprove && a.status === 'submitted' && <Button disabled={mine} title={mine ? 'Someone who did not count must approve' : ''} loading={busy === 'Stock adjusted to the count'} onClick={() => run(() => api.post(`/v1/inventory-audits/${a.id}/approve`), 'Stock adjusted to the count')}>Approve & adjust stock</Button>}
          </>
        )}>
        {d.error && <Alert>{d.error}</Alert>}
        {a && (
          <div className="space-y-4">
            <div className="grid gap-3 sm:grid-cols-4">
              <Stat label="Status" value={<Badge tone={TONE[a.status]}>{a.status}</Badge>} />
              <Stat label="Counted" value={`${a.counted_count} / ${a.line_count}`} />
              <Stat label="Variance (qty)" value={a.variance_qty != null ? fmtQty(a.variance_qty) : '—'} />
              <Stat label="Variance (value)" value={a.variance_value != null ? cedis(a.variance_value) : '—'} tone={a.variance_value < 0 ? 'red' : undefined} />
            </div>
            {a.status === 'draft' && <Alert tone="blue">Start counting to freeze the system quantities. Sales can continue during the count.</Alert>}
            {a.status === 'counting' && (
              <div className="flex flex-wrap items-center gap-3">
                <div ref={scanRef} className="w-80" onKeyDown={onScan}><SearchBox value={q} onChange={setQ} placeholder="Scan a barcode (+1) or search" /></div>
                <label className="flex items-center gap-2 text-sm"><input type="checkbox" checked={onlyUncounted} onChange={(e) => setOnlyUncounted(e.target.checked)} /> Not yet counted</label>
                {dirty && <Badge tone="gold">{Object.keys(counts).length} unsaved</Badge>}
              </div>
            )}
            <div className="max-h-[50vh] overflow-auto rounded-lg border border-gray-200">
              <table className="min-w-full text-sm">
                <thead className="sticky top-0 bg-gray-50 text-xs uppercase text-gray-500">
                  <tr>
                    <th className="px-3 py-2 text-left">Product</th>
                    {showExpected && <th className="px-3 py-2 text-right">System</th>}
                    <th className="px-3 py-2 text-right">Counted</th>
                    {a.status !== 'counting' && a.status !== 'draft' && <th className="px-3 py-2 text-right">Moved since</th>}
                    {a.status !== 'counting' && a.status !== 'draft' && <th className="px-3 py-2 text-right">Variance</th>}
                    {a.status !== 'counting' && a.status !== 'draft' && <th className="px-3 py-2 text-right">Value</th>}
                  </tr>
                </thead>
                <tbody className="divide-y divide-gray-100">
                  {items.map((i) => (
                    <tr key={i.product_id} className={i.variance_qty && Number(i.variance_qty) !== 0 ? 'bg-red-50/40' : ''}>
                      <td className="px-3 py-2"><p className="font-medium">{i.name}</p><p className="text-xs text-gray-500">{i.sku} · {i.category || '—'}</p></td>
                      {showExpected && <td className="px-3 py-2 text-right tabular-nums text-gray-600">{fmtQty(i.system_qty_snapshot)}</td>}
                      <td className="px-3 py-2 text-right">
                        {a.status === 'counting' && canCount ? (
                          <input value={counts[i.product_id] ?? (i.counted_qty !== null ? String(Number(i.counted_qty)) : '')}
                            onChange={(e) => setCounts({ ...counts, [i.product_id]: e.target.value.replace(/[^\d.]/g, '') })}
                            inputMode="decimal" placeholder="—" aria-label={`Count for ${i.name}`}
                            className="h-9 w-24 rounded-md border border-gray-300 px-2 text-right tabular-nums" />
                        ) : (i.counted_qty !== null ? fmtQty(i.counted_qty) : '—')}
                      </td>
                      {a.status !== 'counting' && a.status !== 'draft' && <td className="px-3 py-2 text-right tabular-nums text-gray-600">{i.movements_since != null ? fmtQty(i.movements_since) : '—'}</td>}
                      {a.status !== 'counting' && a.status !== 'draft' && <td className={`px-3 py-2 text-right tabular-nums ${Number(i.variance_qty) < 0 ? 'text-red-600' : ''}`}>{i.variance_qty != null ? fmtQty(i.variance_qty) : '—'}</td>}
                      {a.status !== 'counting' && a.status !== 'draft' && <td className="px-3 py-2 text-right tabular-nums">{i.variance_value != null ? cedis(i.variance_value) : '—'}</td>}
                    </tr>
                  ))}
                  {items.length === 0 && <tr><td colSpan={6} className="px-3 py-8 text-center text-gray-500">Nothing to show.</td></tr>}
                </tbody>
              </table>
            </div>
            {a.notes && <p className="text-sm text-gray-600"><b>Notes:</b> {a.notes}</p>}
            <p className="text-xs text-gray-500">Created by {a.created_by}{a.submitted_by ? ` · submitted by ${a.submitted_by}` : ''}{a.approved_by ? ` · approved by ${a.approved_by}` : ''}</p>
          </div>
        )}
      </Modal>
      <ConfirmModal open={reject} askReason title="Send back for a recount?" message="The counters can fix their counts and submit again." confirmLabel="Send back" onClose={() => setReject(false)}
        onConfirm={async (reason) => { await api.post(`/v1/inventory-audits/${a.id}/reject`, { reason, recount: true }); toast.ok('Sent back for recount'); reload(); }} />
      <ConfirmModal open={cancel} danger askReason title="Cancel this stocktake?" message="No stock is changed." confirmLabel="Cancel stocktake" onClose={() => setCancel(false)}
        onConfirm={async (reason) => { await api.post(`/v1/inventory-audits/${a.id}/cancel`, { reason }); toast.ok('Stocktake cancelled'); reload(); }} />
    </>
  );
}

export default function Stocktake() {
  const me = useAuth((s) => s.me);
  const canCreate = usePermission('audit.create');
  const [status, setStatus] = useState('');
  const [loc, setLoc] = useState('');
  const [page, setPage] = useState(1);
  const [creating, setCreating] = useState(false);
  const [openId, setOpenId] = useState(null);
  const list = useApi(() => api.get('/v1/inventory-audits', { status: status || undefined, location_id: loc || undefined, page, per_page: 25 }), [status, loc, page]);
  return (
    <>
      <PageHeader title="Stocktake" subtitle="Count what is on the shelves and correct the system with approval"
        actions={canCreate && <Button onClick={() => setCreating(true)}><Icon name="plus" className="h-4 w-4" /> New stocktake</Button>} />
      <div className="mb-3 flex flex-wrap gap-2">
        <Select value={status} onChange={(e) => { setStatus(e.target.value); setPage(1); }} aria-label="Status" className="w-44">
          <option value="">Any status</option>{Object.keys(TONE).map((s) => <option key={s} value={s}>{s}</option>)}
        </Select>
        <Select value={loc} onChange={(e) => { setLoc(e.target.value); setPage(1); }} aria-label="Location" className="w-56">
          <option value="">All locations</option>{((me && me.locations) || []).map((l) => <option key={l.id} value={l.id}>{l.name}</option>)}
        </Select>
      </div>
      <Table loading={list.loading} error={list.error} rows={list.data} onRowClick={(r) => setOpenId(r.id)} empty="No stocktakes yet."
        columns={[
          { key: 'audit_no', label: 'Stocktake', render: (r) => <span className="font-semibold">{r.audit_no}</span> },
          { key: 'location', label: 'Location' },
          { key: 'scope', label: 'Scope', render: (r) => (r.scope === 'full' ? 'Full' : 'Cycle') },
          { key: 'status', label: 'Status', render: (r) => <Badge tone={TONE[r.status]}>{r.status}</Badge> },
          { key: 'counted', label: 'Counted', align: 'right', render: (r) => `${r.counted_count}/${r.line_count}` },
          { key: 'variance_value', label: 'Variance', align: 'right', render: (r) => (r.variance_value != null ? <span className={r.variance_value < 0 ? 'text-red-600' : ''}>{cedis(r.variance_value)}</span> : '—') },
          { key: 'created_by', label: 'By' },
          { key: 'created_at', label: 'Created', render: (r) => dateTime(r.created_at) },
        ]} />
      <Pager meta={list.meta} onPage={setPage} />
      <NewAudit open={creating} onClose={() => setCreating(false)} onSaved={(id) => { list.reload(); setOpenId(id); }} />
      <AuditDetail id={openId} onClose={() => setOpenId(null)} onChanged={list.reload} />
    </>
  );
}
