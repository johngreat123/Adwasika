// Stock transfers (spec 10): request (pull) or send (push), approve with partial quantities,
// dispatch, receive with variance capture, cancel/reject, and variance resolution.
import { useMemo, useState } from 'react';
import { api } from '../lib/api';
import { cedis, dateTime, qty } from '../lib/money';
import { LOCATION_TYPES, useLookup } from '../lib/lookups';
import { useAuth, usePermission } from '../stores/auth';
import { Alert, Badge, Button, PageHeader } from '../components/ui';
import { ConfirmModal, FormModal, Modal, Pager, Select, Table, Tabs, Textarea, toast, useApi } from '../components/kit';
import { addLine, LineEditor, ProductSearch } from '../components/ProductPicker';
import Icon from '../components/Icon';

const STATUS_TONE = { draft: 'gray', pending: 'gold', approved: 'blue', partially_approved: 'blue', in_transit: 'blue', received: 'green', completed: 'green', rejected: 'red', cancelled: 'gray' };
const label = (s) => (s || '').replace(/_/g, ' ');

function NewTransfer({ open, onClose, onSaved }) {
  const me = useAuth((s) => s.me);
  const canPush = usePermission('transfer.create_push');
  const canRequest = usePermission('transfer.request');
  const locations = useLookup('locations').filter((l) => l.is_active);
  const mine = me && me.all_locations ? locations : locations.filter((l) => me && me.locations.some((m) => m.id === l.id));
  const [direction, setDirection] = useState(canRequest ? 'pull' : 'push');
  const [from, setFrom] = useState('');
  const [to, setTo] = useState('');
  const [reason, setReason] = useState('replenishment');
  const [notes, setNotes] = useState('');
  const [lines, setLines] = useState([]);
  // pull: I ask a source to send to one of MY locations; push: I send from one of MY locations.
  const fromOptions = direction === 'push' ? mine : locations;
  const toOptions = direction === 'pull' ? mine : locations;
  return (
    <FormModal open={open} onClose={onClose} wide title="New stock transfer" submitLabel="Submit transfer"
      subtitle={direction === 'pull' ? 'Ask a warehouse to send stock to your location. The source approves it.' : 'Send stock from your location. It is approved immediately.'}
      onSubmit={async () => {
        if (lines.length === 0) throw new Error('Add at least one product.');
        const r = await api.post('/v1/transfers', {
          from_location_id: Number(from), to_location_id: Number(to), direction, reason, notes: notes || null,
          items: lines.map((l) => ({ product_id: l.product_id, qty: l.qty })),
        });
        toast.ok(`${r.data.transfer_no} ${label(r.data.status)}`);
        setLines([]); setNotes('');
        onSaved(r.data);
      }}>
      {(e) => (
        <>
          <div className="flex gap-2">
            {canRequest && <Button type="button" size="sm" variant={direction === 'pull' ? 'primary' : 'outline'} onClick={() => { setDirection('pull'); setLines([]); }}>Request stock (pull)</Button>}
            {canPush && <Button type="button" size="sm" variant={direction === 'push' ? 'primary' : 'outline'} onClick={() => { setDirection('push'); setLines([]); }}>Send stock (push)</Button>}
          </div>
          <div className="grid gap-4 sm:grid-cols-2">
            <Select label="From" value={from} onChange={(ev) => { setFrom(ev.target.value); setLines([]); }} error={e.from_location_id} required>
              <option value="">Choose source…</option>
              {fromOptions.map((l) => <option key={l.id} value={l.id}>{l.name} — {LOCATION_TYPES[l.type]}</option>)}
            </Select>
            <Select label="To" value={to} onChange={(ev) => setTo(ev.target.value)} error={e.to_location_id} required>
              <option value="">Choose destination…</option>
              {toOptions.filter((l) => String(l.id) !== from).map((l) => <option key={l.id} value={l.id}>{l.name} — {LOCATION_TYPES[l.type]}</option>)}
            </Select>
            <Select label="Reason" value={reason} onChange={(ev) => setReason(ev.target.value)} error={e.reason}>
              <option value="replenishment">Replenishment</option>
              <option value="rebalance">Rebalance between locations</option>
              <option value="return_excess">Return excess stock</option>
              <option value="return_damaged">Return damaged stock</option>
            </Select>
            <Textarea label="Notes" rows={1} value={notes} onChange={(ev) => setNotes(ev.target.value)} error={e.notes} />
          </div>
          {from ? <ProductSearch locationId={from} onPick={(p) => setLines(addLine(lines, p, ''))} placeholder="Search or scan products at the source…" /> : <p className="text-sm text-gray-500">Choose the source first; stock shown is at the source.</p>}
          <LineEditor lines={lines} onChange={setLines} qtyLabel="Quantity" errors={e} />
          {e.items && <p className="text-xs text-red-600">{e.items}</p>}
        </>
      )}
    </FormModal>
  );
}

function QtyStep({ open, onClose, transfer, step, onDone }) {
  // step: approve | dispatch | receive
  const field = { approve: 'qty_approved', dispatch: 'qty_dispatched', receive: 'qty_received' }[step];
  const base = { approve: 'qty_requested', dispatch: 'qty_approved', receive: 'qty_dispatched' }[step];
  const [vals, setVals] = useState({});
  const [note, setNote] = useState('');
  const [loadedFor, setLoadedFor] = useState(null);
  if (open && transfer && loadedFor !== `${transfer.id}-${step}`) {
    setLoadedFor(`${transfer.id}-${step}`);
    setVals(Object.fromEntries(transfer.items.map((i) => [i.product_id, String(Number(i[base] ?? i.qty_requested))])));
    setNote('');
  }
  if (!transfer) return null;
  const title = { approve: 'Approve transfer', dispatch: 'Dispatch transfer', receive: 'Receive transfer' }[step];
  const help = {
    approve: 'Lower a quantity to approve part of the request. Stock at the source is checked.',
    dispatch: 'Confirm what is actually loaded. Stock leaves the source now.',
    receive: 'Count what arrived. Any shortfall is recorded as a variance to resolve.',
  }[step];
  return (
    <FormModal open={open} onClose={() => { setLoadedFor(null); onClose(); }} wide title={`${title} ${transfer.transfer_no}`} subtitle={help} submitLabel={title.split(' ')[0]}
      onSubmit={async () => {
        const r = await api.post(`/v1/transfers/${transfer.id}/${step}`, { items: transfer.items.map((i) => ({ product_id: i.product_id, [field]: vals[i.product_id] || '0' })), note: note || null });
        toast.ok(`${r.data.transfer_no} ${label(r.data.status)}`);
        setLoadedFor(null);
        onDone(r.data);
      }}>
      {(e) => (
        <>
          <div className="overflow-hidden rounded-lg border border-gray-200">
            <table className="min-w-full text-sm">
              <thead className="bg-gray-50 text-xs uppercase text-gray-500">
                <tr><th className="px-3 py-2 text-left">Product</th><th className="px-3 py-2 text-right">Requested</th><th className="px-3 py-2 text-right">{step === 'approve' ? 'At source' : label(base.replace('qty_', ''))}</th><th className="px-3 py-2 text-right">{label(field.replace('qty_', ''))}</th></tr>
              </thead>
              <tbody className="divide-y divide-gray-100">
                {transfer.items.map((i, idx) => (
                  <tr key={i.product_id}>
                    <td className="px-3 py-2"><p className="font-medium">{i.name}</p><p className="text-xs text-gray-500">{i.sku}</p></td>
                    <td className="px-3 py-2 text-right tabular-nums">{qty(i.qty_requested)}</td>
                    <td className="px-3 py-2 text-right tabular-nums">{qty(step === 'approve' ? i.available_at_source : i[base])}</td>
                    <td className="px-3 py-2 text-right">
                      <input className="h-9 w-24 rounded-md border border-gray-300 px-2 text-right" inputMode="decimal" value={vals[i.product_id] ?? ''} onChange={(ev) => setVals({ ...vals, [i.product_id]: ev.target.value })} />
                      {e[`items.${idx}.${field}`] && <p className="text-xs text-red-600">{e[`items.${idx}.${field}`]}</p>}
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
          <Textarea label={step === 'dispatch' ? 'Note (vehicle, driver…)' : 'Note'} rows={2} value={note} onChange={(ev) => setNote(ev.target.value)} />
        </>
      )}
    </FormModal>
  );
}

function TransferDetail({ id, onClose, onChanged }) {
  const canCost = usePermission('cost.view');
  const d = useApi(() => api.get(`/v1/transfers/${id}`), [id]);
  const [step, setStep] = useState(null);
  const [confirm, setConfirm] = useState(null);
  const t = d.data;
  const refresh = () => { d.reload(); onChanged(); };
  const simple = async (path, msg) => { try { await api.post(`/v1/transfers/${t.id}/${path}`, {}); toast.ok(msg); refresh(); } catch (e) { toast.error(e.message); } };
  return (
    <Modal open onClose={onClose} wide title={t ? t.transfer_no : 'Loading…'} subtitle={t ? `${t.from.name} → ${t.to.name}` : ''}>
      {d.error && <Alert>{d.error}</Alert>}
      {t && (
        <>
          <div className="mb-4 flex flex-wrap items-center gap-2 text-sm">
            <Badge tone={STATUS_TONE[t.status]}>{label(t.status)}</Badge>
            <span className="text-gray-600">{t.direction === 'pull' ? 'Requested' : 'Sent'} by {t.created_by && t.created_by.name} · {dateTime(t.created_at)} · {label(t.reason)}</span>
          </div>
          {t.notes && <p className="mb-3 text-sm text-gray-700">“{t.notes}”</p>}
          {t.rejection_reason && <Alert className="mb-3">Rejected: {t.rejection_reason}</Alert>}
          <Table rows={t.items} columns={[
            { key: 'name', label: 'Product', render: (i) => <div><p className="font-medium">{i.name}</p><p className="text-xs text-gray-500">{i.sku}</p></div> },
            { key: 'qty_requested', label: 'Requested', align: 'right', render: (i) => qty(i.qty_requested) },
            { key: 'qty_approved', label: 'Approved', align: 'right', render: (i) => (i.qty_approved === null ? '—' : qty(i.qty_approved)) },
            { key: 'qty_dispatched', label: 'Sent', align: 'right', render: (i) => (i.qty_dispatched === null ? '—' : qty(i.qty_dispatched)) },
            { key: 'qty_received', label: 'Received', align: 'right', render: (i) => (i.qty_received === null ? '—' : qty(i.qty_received)) },
            { key: 'available_at_source', label: 'At source now', align: 'right', render: (i) => qty(i.available_at_source) },
            ...(canCost ? [{ key: 'unit_cost', label: 'Unit cost', align: 'right', render: (i) => cedis(i.unit_cost) }] : []),
          ]} />
          {t.variances && t.variances.length > 0 && (
            <Alert tone="gold" className="mt-3">
              Variances: {t.variances.map((v) => `${v.name || v.product_name || 'item'} ${qty(v.qty_variance ?? v.qty)} (${v.status || v.resolution || 'open'})`).join(', ')}
            </Alert>
          )}
          <h3 className="mt-5 text-sm font-bold">Timeline</h3>
          <ol className="mt-2 space-y-1 border-l-2 border-brand-100 pl-4 text-sm">
            {t.events.map((ev, i) => (
              <li key={i}><span className="text-gray-500">{dateTime(ev.at)}</span> — <b>{label(ev.to_status)}</b> by {ev.user}{ev.reason ? ` · ${ev.reason}` : ''}</li>
            ))}
          </ol>
          <div className="mt-5 flex flex-wrap gap-2 border-t border-gray-100 pt-4">
            {t.can.submit && <Button onClick={() => simple('submit', 'Submitted')}>Submit</Button>}
            {t.can.approve && <Button onClick={() => setStep('approve')}>Approve…</Button>}
            {t.can.reject && <Button variant="danger" onClick={() => setConfirm('reject')}>Reject</Button>}
            {t.can.dispatch && <Button onClick={() => setStep('dispatch')}><Icon name="transfers" className="h-4 w-4" /> Dispatch…</Button>}
            {t.can.receive && <Button onClick={() => setStep('receive')}>Receive…</Button>}
            {t.can.cancel && <Button variant="ghost" onClick={() => setConfirm('cancel')}>Cancel transfer</Button>}
            {!Object.values(t.can).some(Boolean) && <p className="text-sm text-gray-500">Nothing for you to do on this transfer.</p>}
          </div>
          <QtyStep open={Boolean(step)} step={step} transfer={t} onClose={() => setStep(null)} onDone={() => { setStep(null); refresh(); }} />
          <ConfirmModal open={confirm === 'reject'} onClose={() => setConfirm(null)} danger title="Reject transfer" confirmLabel="Reject" askReason
            onConfirm={async (reason) => { await api.post(`/v1/transfers/${t.id}/reject`, { reason }); toast.ok('Rejected'); refresh(); }} />
          <ConfirmModal open={confirm === 'cancel'} onClose={() => setConfirm(null)} danger title="Cancel transfer" confirmLabel="Cancel transfer" askReason reasonLabel="Reason (optional)"
            onConfirm={async (reason) => { await api.post(`/v1/transfers/${t.id}/cancel`, { reason: reason || null }); toast.ok('Cancelled'); refresh(); }} />
        </>
      )}
    </Modal>
  );
}

function Variances() {
  const canResolve = usePermission('transfer.variance_resolve');
  const [status, setStatus] = useState('open');
  const list = useApi(() => api.get('/v1/transfer-variances', { status }), [status]);
  const [resolve, setResolve] = useState(null);
  const [form, setForm] = useState({ resolution: 'loss', note: '' });
  return (
    <>
      <div className="mb-3">
        <select className="h-10 rounded-lg border border-gray-300 bg-white px-3 text-sm" value={status} onChange={(e) => setStatus(e.target.value)}>
          <option value="open">Open</option><option value="resolved">Resolved</option><option value="all">All</option>
        </select>
      </div>
      <Table loading={list.loading} error={list.error} rows={list.data} empty="No variances. Every transfer arrived complete."
        columns={[
          { key: 'transfer_no', label: 'Transfer' },
          { key: 'product', label: 'Product', render: (v) => v.product || v.name },
          { key: 'route', label: 'Route', render: (v) => `${v.from || ''} → ${v.to || ''}` },
          { key: 'qty_sent', label: 'Sent', align: 'right', render: (v) => qty(v.qty_sent ?? v.qty_dispatched) },
          { key: 'qty_received', label: 'Received', align: 'right', render: (v) => qty(v.qty_received) },
          { key: 'qty_variance', label: 'Variance', align: 'right', render: (v) => <span className="font-semibold text-red-600">{qty(v.qty_variance ?? v.variance)}</span> },
          { key: 'status', label: 'Status', render: (v) => <Badge tone={v.resolution ? 'green' : 'gold'}>{v.resolution ? label(v.resolution) : 'open'}</Badge> },
          { key: 'act', label: '', align: 'right', render: (v) => canResolve && !v.resolution && <Button size="sm" variant="outline" onClick={() => setResolve(v)}>Resolve</Button> },
        ]} />
      <FormModal open={Boolean(resolve)} onClose={() => setResolve(null)} title="Resolve variance"
        subtitle="Loss/damage is written off. Found/recount creates a stock adjustment for approval."
        onSubmit={async () => { await api.post(`/v1/transfer-variances/${resolve.id}/resolve`, { resolution: form.resolution, note: form.note || null }); toast.ok('Variance resolved'); setResolve(null); list.reload(); }}>
        {(e) => (
          <>
            <Select label="What happened?" value={form.resolution} onChange={(ev) => setForm({ ...form, resolution: ev.target.value })} error={e.resolution}>
              <option value="loss">Lost in transit</option>
              <option value="damage">Damaged in transit</option>
              <option value="found">Found later (add back)</option>
              <option value="recount">Miscounted (recount)</option>
            </Select>
            <Textarea label="Note" rows={2} value={form.note} onChange={(ev) => setForm({ ...form, note: ev.target.value })} />
          </>
        )}
      </FormModal>
    </>
  );
}

export default function Transfers() {
  const canCreate = usePermission('transfer.request|transfer.create_push');
  const canVar = usePermission('transfer.view|transfer.variance_resolve');
  const locations = useLookup('locations');
  const [tab, setTab] = useState('action');
  const [status, setStatus] = useState('');
  const [locationId, setLocationId] = useState('');
  const [page, setPage] = useState(1);
  const [form, setForm] = useState(false);
  const [detail, setDetail] = useState(null);
  const params = useMemo(() => ({
    needs_action: tab === 'action' ? '1' : undefined, status: tab === 'open' ? 'open' : (tab === 'all' && status) || undefined,
    location_id: locationId || undefined, page, per_page: 25,
  }), [tab, status, locationId, page]);
  const list = useApi(() => api.get('/v1/transfers', params), [params]);
  return (
    <div>
      <PageHeader title="Transfers" subtitle="Move stock between the main warehouse, branch store rooms and branches"
        actions={canCreate && <Button onClick={() => setForm(true)}><Icon name="plus" className="h-4 w-4" /> New transfer</Button>} />
      <Tabs value={tab} onChange={(v) => { setTab(v); setPage(1); }} tabs={[
        { value: 'action', label: 'Needs my action' },
        { value: 'open', label: 'Open' },
        { value: 'all', label: 'All' },
        ...(canVar ? [{ value: 'variances', label: 'Variances' }] : []),
      ]} />
      {tab === 'variances' ? <Variances /> : (
        <>
          <div className="mb-3 flex flex-wrap gap-2">
            <select className="h-10 rounded-lg border border-gray-300 bg-white px-3 text-sm" value={locationId} onChange={(e) => { setLocationId(e.target.value); setPage(1); }}>
              <option value="">All locations</option>
              {locations.map((l) => <option key={l.id} value={l.id}>{l.name}</option>)}
            </select>
            {tab === 'all' && (
              <select className="h-10 rounded-lg border border-gray-300 bg-white px-3 text-sm" value={status} onChange={(e) => { setStatus(e.target.value); setPage(1); }}>
                <option value="">Any status</option>
                {Object.keys(STATUS_TONE).map((s) => <option key={s} value={s}>{label(s)}</option>)}
              </select>
            )}
          </div>
          <Table loading={list.loading} error={list.error} rows={list.data} onRowClick={(r) => setDetail(r.id)}
            empty={tab === 'action' ? 'Nothing is waiting for you.' : 'No transfers.'}
            columns={[
              { key: 'transfer_no', label: 'No.', render: (r) => <span className="font-semibold">{r.transfer_no}</span> },
              { key: 'created_at', label: 'Date', render: (r) => dateTime(r.created_at) },
              { key: 'route', label: 'From → To', render: (r) => <span>{r.from.name} <span className="text-gray-400">→</span> {r.to.name}</span> },
              { key: 'direction', label: 'Type', render: (r) => (r.mode === 'pos_fetch' ? 'POS fetch' : r.direction === 'pull' ? 'Request' : 'Send') },
              { key: 'lines', label: 'Lines', align: 'right', render: (r) => r.line_count },
              { key: 'qty', label: 'Qty', align: 'right', render: (r) => qty(r.totals.received !== null && Number(r.totals.received) > 0 ? r.totals.received : r.totals.requested) },
              { key: 'by', label: 'By', render: (r) => r.created_by && r.created_by.name },
              { key: 'status', label: 'Status', render: (r) => <Badge tone={STATUS_TONE[r.status]}>{label(r.status)}</Badge> },
            ]} />
          <Pager meta={list.meta} onPage={setPage} />
        </>
      )}
      <NewTransfer open={form} onClose={() => setForm(false)} onSaved={(t) => { setForm(false); list.reload(); setDetail(t.id); }} />
      {detail && <TransferDetail id={detail} onClose={() => setDetail(null)} onChanged={list.reload} />}
    </div>
  );
}
