// Purchasing: suppliers → purchase orders (draft → sent) → goods received at a warehouse
// (stock in + cost update) → supplier invoice with 3-way match (PO vs received vs billed)
// → approval by someone else → payment. Money from the API is integer pesewas.
import { useMemo, useState } from 'react';
import { api } from '../lib/api';
import { uuid } from '../lib/b64';
import { useAuth, usePermission } from '../stores/auth';
import { cedis, dateTime, qty as fmtQty } from '../lib/money';
import { ConfirmModal, FormModal, KV, Modal, Pager, SearchBox, Select, Stat, Table, Tabs, Textarea, toast, useApi, useDebounced } from '../components/kit';
import { Alert, Badge, Button, Input, PageHeader } from '../components/ui';
import { ProductSearch } from '../components/ProductPicker';
import { withStepUp } from '../components/StepUp';
import Icon from '../components/Icon';

const PO_TONE = { draft: 'gray', sent: 'blue', partially_received: 'gold', received: 'green', closed: 'gray', cancelled: 'red' };
const INV_TONE = { open: 'gray', approved: 'blue', partially_paid: 'gold', paid: 'green', void: 'red' };
const MATCH_TONE = { matched: 'green', pending: 'gray', mismatch: 'red', overridden: 'gold' };
const label = (s) => (s || '').replace(/_/g, ' ');
const toMoney = (p) => ((Number(p) || 0) / 100).toFixed(2);
const today = () => new Date().toISOString().slice(0, 10);
const PROBLEM = {
  not_on_po: 'Not on the purchase order',
  billed_more_than_received: 'Billed more than was received',
  price_differs_from_po: 'Price differs from the PO',
};

/* ------------------------------------------------------------------ cost lines */

function CostLines({ lines, onChange, qtyKey = 'qty', qtyLabel = 'Qty', showOutstanding }) {
  const set = (i, k, v) => onChange(lines.map((l, j) => (j === i ? { ...l, [k]: v } : l)));
  const total = lines.reduce((s, l) => s + Math.round((Number(l[qtyKey]) || 0) * (Number(l.unit_cost) || 0) * 100), 0);
  if (!lines.length) return <p className="rounded-lg border border-dashed border-gray-300 p-4 text-center text-sm text-gray-500">No products added yet.</p>;
  return (
    <div className="overflow-x-auto rounded-lg border border-gray-200">
      <table className="min-w-full text-sm">
        <thead className="bg-gray-50 text-xs uppercase text-gray-500">
          <tr>
            <th className="px-3 py-2 text-left">Product</th>
            {showOutstanding && <th className="px-3 py-2 text-right">Outstanding</th>}
            <th className="px-3 py-2 text-right">{qtyLabel}</th>
            <th className="px-3 py-2 text-right">Unit cost (₵)</th>
            <th className="px-3 py-2 text-right">Line</th>
            <th />
          </tr>
        </thead>
        <tbody className="divide-y divide-gray-100">
          {lines.map((l, i) => (
            <tr key={l.product_id}>
              <td className="px-3 py-2"><p className="font-medium">{l.name}</p><p className="text-xs text-gray-500">{l.sku}</p></td>
              {showOutstanding && <td className="px-3 py-2 text-right tabular-nums text-gray-600">{fmtQty(l.outstanding)}</td>}
              <td className="px-3 py-2 text-right">
                <input value={l[qtyKey]} onChange={(e) => set(i, qtyKey, e.target.value.replace(/[^\d.]/g, ''))} inputMode="decimal" required
                  className="h-9 w-24 rounded-md border border-gray-300 px-2 text-right tabular-nums" aria-label={`${qtyLabel} for ${l.name}`} />
              </td>
              <td className="px-3 py-2 text-right">
                <input value={l.unit_cost} onChange={(e) => set(i, 'unit_cost', e.target.value.replace(/[^\d.]/g, ''))} inputMode="decimal" required
                  className="h-9 w-24 rounded-md border border-gray-300 px-2 text-right tabular-nums" aria-label={`Unit cost for ${l.name}`} />
              </td>
              <td className="px-3 py-2 text-right tabular-nums">{cedis(Math.round((Number(l[qtyKey]) || 0) * (Number(l.unit_cost) || 0) * 100))}</td>
              <td className="px-2"><button type="button" onClick={() => onChange(lines.filter((_, j) => j !== i))} className="rounded p-1 text-gray-400 hover:bg-gray-100 hover:text-red-600" aria-label="Remove"><Icon name="x" className="h-4 w-4" /></button></td>
            </tr>
          ))}
        </tbody>
        <tfoot className="bg-gray-50 font-semibold">
          <tr><td className="px-3 py-2" colSpan={showOutstanding ? 4 : 3}>Total</td><td className="px-3 py-2 text-right tabular-nums">{cedis(total)}</td><td /></tr>
        </tfoot>
      </table>
    </div>
  );
}

const addCostLine = (lines, p) => (lines.some((l) => l.product_id === p.id) ? lines
  : [...lines, { product_id: p.id, name: p.name, sku: p.sku, qty: '1', unit_cost: p.buy_price != null ? toMoney(p.buy_price) : '' }]);

/* ------------------------------------------------------------------ suppliers */

function SupplierForm({ open, supplier, onClose, onSaved }) {
  const [f, setF] = useState({});
  const v = { name: '', contact_person: '', phone: '', email: '', address: '', tin: '', payment_terms_days: '30', ...(supplier || {}), ...f };
  const set = (k) => (e) => setF({ ...f, [k]: e.target.value });
  const submit = async () => {
    const body = {
      name: v.name, contact_person: v.contact_person || null, phone: v.phone || null, email: v.email || null,
      address: v.address || null, tin: v.tin || null, payment_terms_days: v.payment_terms_days === '' ? null : Number(v.payment_terms_days),
    };
    if (supplier) await api.patch(`/v1/suppliers/${supplier.id}`, { ...body, row_version: supplier.row_version });
    else await api.post('/v1/suppliers', body);
    toast.ok(supplier ? 'Supplier updated' : 'Supplier added');
    setF({}); onSaved();
  };
  return (
    <FormModal open={open} title={supplier ? `Edit ${supplier.name}` : 'New supplier'} onClose={() => { setF({}); onClose(); }} onSubmit={submit}>
      {(err) => (
        <div className="grid gap-3 sm:grid-cols-2">
          <div className="sm:col-span-2"><Input label="Business name" value={v.name} onChange={set('name')} error={err.name} required /></div>
          <Input label="Contact person" value={v.contact_person || ''} onChange={set('contact_person')} error={err.contact_person} />
          <Input label="Phone" value={v.phone || ''} onChange={set('phone')} error={err.phone} inputMode="tel" />
          <Input label="E-mail" type="email" value={v.email || ''} onChange={set('email')} error={err.email} />
          <Input label="TIN" value={v.tin || ''} onChange={set('tin')} error={err.tin} />
          <div className="sm:col-span-2"><Input label="Address" value={v.address || ''} onChange={set('address')} error={err.address} /></div>
          <Input label="Payment terms (days)" value={v.payment_terms_days ?? ''} onChange={set('payment_terms_days')} error={err.payment_terms_days} inputMode="numeric" />
        </div>
      )}
    </FormModal>
  );
}

function SuppliersTab({ onOpenPo, onOpenInvoice }) {
  const canManage = usePermission('supplier.manage');
  const [q, setQ] = useState('');
  const dq = useDebounced(q);
  const [owing, setOwing] = useState(false);
  const [edit, setEdit] = useState(null);
  const [view, setView] = useState(null);
  const [del, setDel] = useState(null);
  const list = useApi(() => api.get('/v1/suppliers', { q: dq || undefined, owing: owing ? 1 : undefined, per_page: 100 }), [dq, owing]);
  const detail = useApi(() => (view ? api.get(`/v1/suppliers/${view}`) : Promise.resolve({ data: null })), [view]);
  const s = detail.data;
  return (
    <>
      <div className="mb-3 flex flex-wrap items-center gap-2">
        <SearchBox className="w-72" value={q} onChange={setQ} placeholder="Supplier name, phone or TIN" />
        <label className="flex items-center gap-2 text-sm"><input type="checkbox" checked={owing} onChange={(e) => setOwing(e.target.checked)} /> Only suppliers we owe</label>
        <div className="flex-1" />
        {list.meta && <span className="text-sm text-gray-600">Total payable: <b>{cedis(list.meta.total_payable)}</b></span>}
        {canManage && <Button onClick={() => setEdit({})}><Icon name="plus" className="h-4 w-4" /> New supplier</Button>}
      </div>
      <Table loading={list.loading} error={list.error} rows={list.data} onRowClick={(r) => setView(r.id)} empty="No suppliers yet."
        columns={[
          { key: 'name', label: 'Supplier', render: (r) => <span className="font-medium">{r.name}</span> },
          { key: 'contact_person', label: 'Contact' },
          { key: 'phone', label: 'Phone' },
          { key: 'payment_terms_days', label: 'Terms', render: (r) => (r.payment_terms_days != null ? `${r.payment_terms_days} days` : '—') },
          { key: 'open_po_count', label: 'Open POs', align: 'right' },
          { key: 'overdue_total', label: 'Overdue', align: 'right', render: (r) => (r.overdue_total ? <span className="text-red-600">{cedis(r.overdue_total)}</span> : '—') },
          { key: 'balance', label: 'We owe', align: 'right', render: (r) => cedis(r.balance) },
        ]} />
      <SupplierForm open={edit !== null} supplier={edit && edit.id ? edit : null} onClose={() => setEdit(null)} onSaved={() => { setEdit(null); list.reload(); detail.reload(); }} />
      <Modal open={Boolean(view)} wide title={s ? s.name : 'Supplier'} subtitle={s ? `Owe ${cedis(s.balance)} · terms ${s.payment_terms_days ?? '—'} days` : ''} onClose={() => setView(null)}
        footer={s && canManage && (
          <>
            <Button variant="outline" onClick={() => setDel(s)}>Delete</Button>
            <Button onClick={() => setEdit(s)}>Edit</Button>
          </>
        )}>
        {s && (
          <div className="space-y-5">
            <dl className="grid gap-3 sm:grid-cols-3">
              <KV label="Contact">{s.contact_person}</KV><KV label="Phone">{s.phone}</KV><KV label="E-mail">{s.email}</KV>
              <KV label="TIN">{s.tin}</KV><KV label="Address">{s.address}</KV><KV label="Overdue">{cedis(s.overdue_total)}</KV>
            </dl>
            <div>
              <h3 className="mb-2 text-sm font-bold text-gray-700">Purchase orders</h3>
              <Table rows={s.purchase_orders} onRowClick={(r) => { setView(null); onOpenPo(r.id); }} empty="No purchase orders."
                columns={[{ key: 'po_no', label: 'PO' }, { key: 'order_date', label: 'Date' }, { key: 'status', label: 'Status', render: (r) => <Badge tone={PO_TONE[r.status]}>{label(r.status)}</Badge> }, { key: 'total', label: 'Total', align: 'right', render: (r) => cedis(r.total) }]} />
            </div>
            <div>
              <h3 className="mb-2 text-sm font-bold text-gray-700">Invoices</h3>
              <Table rows={s.invoices} onRowClick={(r) => { setView(null); onOpenInvoice(r.id); }} empty="No invoices."
                columns={[{ key: 'invoice_no', label: 'Invoice' }, { key: 'due_date', label: 'Due' }, { key: 'status', label: 'Status', render: (r) => <Badge tone={INV_TONE[r.status]}>{label(r.status)}</Badge> },
                  { key: 'total', label: 'Total', align: 'right', render: (r) => cedis(r.total) }, { key: 'paid', label: 'Paid', align: 'right', render: (r) => cedis(r.paid) }]} />
            </div>
          </div>
        )}
      </Modal>
      <ConfirmModal open={Boolean(del)} danger title="Delete supplier?" message="Only possible when nothing is owed and no purchase order is open." confirmLabel="Delete"
        onClose={() => setDel(null)} onConfirm={async () => { await api.del(`/v1/suppliers/${del.id}`); toast.ok('Supplier deleted'); setView(null); list.reload(); }} />
    </>
  );
}

/* ------------------------------------------------------------------ purchase orders */

function PoForm({ open, onClose, onSaved }) {
  const me = useAuth((s) => s.me);
  const warehouses = ((me && me.locations) || []).filter((l) => l.type !== 'branch');
  const suppliers = useApi(() => (open ? api.get('/v1/suppliers', { per_page: 200 }) : Promise.resolve({ data: [] })), [open]);
  const [f, setF] = useState({ supplier_id: '', location_id: '', expected_date: '', notes: '', tax_total: '' });
  const [lines, setLines] = useState([]);
  const close = () => { setLines([]); setF({ supplier_id: '', location_id: '', expected_date: '', notes: '', tax_total: '' }); onClose(); };
  const submit = async () => {
    const r = await api.post('/v1/purchase-orders', {
      supplier_id: Number(f.supplier_id), location_id: Number(f.location_id || (warehouses[0] && warehouses[0].id)),
      expected_date: f.expected_date || null, notes: f.notes || null, tax_total: f.tax_total || null,
      items: lines.map((l) => ({ product_id: l.product_id, qty: l.qty, unit_cost: l.unit_cost })),
    });
    toast.ok(`${r.data.po_no} saved as draft`);
    close(); onSaved(r.data.id);
  };
  return (
    <FormModal open={open} wide title="New purchase order" subtitle="Saved as a draft. Send it to the supplier when it is ready." onClose={close} onSubmit={submit} submitLabel="Save draft">
      {(err) => (
        <div className="space-y-4">
          <div className="grid gap-3 sm:grid-cols-2">
            <Select label="Supplier" value={f.supplier_id} onChange={(e) => setF({ ...f, supplier_id: e.target.value })} error={err.supplier_id} required>
              <option value="">Choose…</option>
              {(suppliers.data || []).map((s) => <option key={s.id} value={s.id}>{s.name}</option>)}
            </Select>
            <Select label="Deliver to warehouse" value={f.location_id} onChange={(e) => setF({ ...f, location_id: e.target.value })} error={err.location_id}>
              {warehouses.map((l) => <option key={l.id} value={l.id}>{l.name}</option>)}
            </Select>
            <Input label="Expected delivery" type="date" min={today()} value={f.expected_date} onChange={(e) => setF({ ...f, expected_date: e.target.value })} error={err.expected_date} />
            <Input label="Tax on the order (₵, optional)" inputMode="decimal" value={f.tax_total} onChange={(e) => setF({ ...f, tax_total: e.target.value })} error={err.tax_total} />
          </div>
          <ProductSearch locationId={f.location_id || (warehouses[0] && warehouses[0].id)} onPick={(p) => setLines((ls) => addCostLine(ls, p))} placeholder="Search or scan a product to order…" />
          {err.items && <Alert>{err.items}</Alert>}
          <CostLines lines={lines} onChange={setLines} qtyLabel="Order qty" />
          <Textarea label="Notes for the supplier" rows={2} value={f.notes} onChange={(e) => setF({ ...f, notes: e.target.value })} />
        </div>
      )}
    </FormModal>
  );
}

function ReceiveForm({ po, onClose, onDone }) {
  const [lines, setLines] = useState(() => (po ? po.items.filter((i) => Number(i.qty_outstanding) > 0).map((i) => ({
    product_id: i.product_id, name: i.name, sku: i.sku, outstanding: i.qty_outstanding, qty: String(Number(i.qty_outstanding)), unit_cost: toMoney(i.unit_cost),
  })) : []));
  const [note, setNote] = useState('');
  const [dn, setDn] = useState('');
  const [clientUuid] = useState(uuid);
  const submit = async () => {
    const r = await api.post('/v1/goods-receipts', {
      location_id: po.location_id, po_id: po.id, client_uuid: clientUuid, supplier_delivery_note: dn || null, notes: note || null,
      items: lines.filter((l) => Number(l.qty) > 0).map((l) => ({ product_id: l.product_id, qty: l.qty, unit_cost: l.unit_cost })),
    });
    toast.ok(`${r.data.grn_no} received — stock updated`);
    onDone();
  };
  return (
    <FormModal open={Boolean(po)} wide title={po ? `Receive goods — ${po.po_no}` : ''} subtitle={po ? `Into ${po.location}. Count what actually arrived.` : ''} onClose={onClose} onSubmit={submit} submitLabel="Receive into stock">
      {(err) => (
        <div className="space-y-4">
          <Input label="Supplier delivery note / waybill no." value={dn} onChange={(e) => setDn(e.target.value)} error={err.supplier_delivery_note} />
          {err.items && <Alert>{err.items}</Alert>}
          <CostLines lines={lines} onChange={setLines} qtyLabel="Received" showOutstanding />
          <Textarea label="Notes (damages, short delivery…)" rows={2} value={note} onChange={(e) => setNote(e.target.value)} />
        </div>
      )}
    </FormModal>
  );
}

function PoDetail({ id, onClose, onChanged, onCreateInvoice }) {
  const canApprove = usePermission('po.approve');
  const canReceive = usePermission('po.receive');
  const canInvoice = usePermission('supplier_invoice.manage');
  const d = useApi(() => (id ? api.get(`/v1/purchase-orders/${id}`) : Promise.resolve({ data: null })), [id]);
  const [receive, setReceive] = useState(false);
  const [cancel, setCancel] = useState(false);
  const [busy, setBusy] = useState('');
  const po = d.data;
  const act = async (path, msg) => {
    setBusy(path);
    try { await api.post(`/v1/purchase-orders/${po.id}/${path}`); toast.ok(msg); d.reload(); onChanged(); } catch (e) { toast.error(e.message); } finally { setBusy(''); }
  };
  const open = po && ['sent', 'partially_received'].includes(po.status);
  return (
    <>
      <Modal open={Boolean(id)} wide title={po ? `${po.po_no} · ${po.supplier.name}` : 'Purchase order'} subtitle={po ? `${po.location} · ordered ${po.order_date}` : ''} onClose={onClose}
        footer={po && (
          <>
            {canApprove && ['draft', 'sent'].includes(po.status) && po.receipts.length === 0 && <Button variant="outline" onClick={() => setCancel(true)}>Cancel PO</Button>}
            {canApprove && po.status === 'partially_received' && <Button variant="outline" loading={busy === 'close'} onClick={() => act('close', 'PO closed — nothing more expected')}>Close (short delivery)</Button>}
            {canInvoice && po.receipts.length > 0 && <Button variant="outline" onClick={() => onCreateInvoice(po)}>Record supplier invoice</Button>}
            {canReceive && open && <Button onClick={() => setReceive(true)}>Receive goods</Button>}
            {canApprove && po.status === 'draft' && <Button loading={busy === 'send'} onClick={() => act('send', 'PO approved and sent')}>Approve & send</Button>}
          </>
        )}>
        {d.error && <Alert>{d.error}</Alert>}
        {po && (
          <div className="space-y-5">
            <div className="grid gap-3 sm:grid-cols-4">
              <Stat label="Status" value={<Badge tone={PO_TONE[po.status]}>{label(po.status)}</Badge>} />
              <Stat label="Total" value={cedis(po.total)} />
              <Stat label="Received" value={`${po.received_pct}%`} />
              <Stat label="Approved by" value={<span className="text-base">{po.approved_by || '—'}</span>} />
            </div>
            <Table rows={po.items} rowKey="product_id"
              columns={[
                { key: 'name', label: 'Product', render: (r) => <><p className="font-medium">{r.name}</p><p className="text-xs text-gray-500">{r.sku}</p></> },
                { key: 'qty_ordered', label: 'Ordered', align: 'right', render: (r) => fmtQty(r.qty_ordered) },
                { key: 'qty_received', label: 'Received', align: 'right', render: (r) => fmtQty(r.qty_received) },
                { key: 'qty_outstanding', label: 'Outstanding', align: 'right', render: (r) => fmtQty(r.qty_outstanding) },
                { key: 'unit_cost', label: 'Unit cost', align: 'right', render: (r) => cedis(r.unit_cost) },
                { key: 'line_total', label: 'Line', align: 'right', render: (r) => cedis(r.line_total) },
              ]} />
            {po.notes && <p className="text-sm text-gray-600"><b>Notes:</b> {po.notes}</p>}
            <div className="grid gap-4 md:grid-cols-2">
              <div>
                <h3 className="mb-2 text-sm font-bold text-gray-700">Goods received</h3>
                <Table rows={po.receipts} empty="Nothing received yet."
                  columns={[{ key: 'grn_no', label: 'GRN' }, { key: 'received_at', label: 'When', render: (r) => dateTime(r.received_at) }, { key: 'total_cost', label: 'Value', align: 'right', render: (r) => cedis(r.total_cost) }]} />
              </div>
              <div>
                <h3 className="mb-2 text-sm font-bold text-gray-700">Supplier invoices</h3>
                <Table rows={po.invoices} empty="No invoice yet."
                  columns={[{ key: 'invoice_no', label: 'Invoice' }, { key: 'match_status', label: 'Match', render: (r) => <Badge tone={MATCH_TONE[r.match_status]}>{label(r.match_status)}</Badge> },
                    { key: 'status', label: 'Status', render: (r) => <Badge tone={INV_TONE[r.status]}>{label(r.status)}</Badge> }, { key: 'total', label: 'Total', align: 'right', render: (r) => cedis(r.total) }]} />
              </div>
            </div>
          </div>
        )}
      </Modal>
      {receive && <ReceiveForm po={po} onClose={() => setReceive(false)} onDone={() => { setReceive(false); d.reload(); onChanged(); }} />}
      <ConfirmModal open={cancel} danger askReason title="Cancel this purchase order?" confirmLabel="Cancel PO" onClose={() => setCancel(false)}
        onConfirm={async (reason) => { await api.post(`/v1/purchase-orders/${po.id}/cancel`, { reason }); toast.ok('PO cancelled'); d.reload(); onChanged(); }} />
    </>
  );
}

function OrdersTab({ openId, setOpenId, onCreateInvoice }) {
  const me = useAuth((s) => s.me);
  const canCreate = usePermission('po.create');
  const [status, setStatus] = useState('open');
  const [loc, setLoc] = useState('');
  const [page, setPage] = useState(1);
  const [creating, setCreating] = useState(false);
  const list = useApi(() => api.get('/v1/purchase-orders', { status: status || undefined, location_id: loc || undefined, page, per_page: 25 }), [status, loc, page]);
  return (
    <>
      <div className="mb-3 flex flex-wrap items-center gap-2">
        <Select value={status} onChange={(e) => { setStatus(e.target.value); setPage(1); }} aria-label="Status" className="w-48">
          <option value="open">Open (sent / part received)</option>
          <option value="">All</option>
          {Object.keys(PO_TONE).map((s) => <option key={s} value={s}>{label(s)}</option>)}
        </Select>
        <Select value={loc} onChange={(e) => { setLoc(e.target.value); setPage(1); }} aria-label="Warehouse" className="w-56">
          <option value="">All warehouses</option>
          {((me && me.locations) || []).filter((l) => l.type !== 'branch').map((l) => <option key={l.id} value={l.id}>{l.name}</option>)}
        </Select>
        <div className="flex-1" />
        {canCreate && <Button onClick={() => setCreating(true)}><Icon name="plus" className="h-4 w-4" /> New purchase order</Button>}
      </div>
      <Table loading={list.loading} error={list.error} rows={list.data} onRowClick={(r) => setOpenId(r.id)} empty="No purchase orders match."
        columns={[
          { key: 'po_no', label: 'PO', render: (r) => <span className="font-semibold">{r.po_no}</span> },
          { key: 'supplier', label: 'Supplier', render: (r) => r.supplier.name },
          { key: 'location', label: 'Warehouse' },
          { key: 'order_date', label: 'Ordered' },
          { key: 'expected_date', label: 'Expected' },
          { key: 'status', label: 'Status', render: (r) => <Badge tone={PO_TONE[r.status]}>{label(r.status)}</Badge> },
          { key: 'received_pct', label: 'Received', align: 'right', render: (r) => `${r.received_pct}%` },
          { key: 'total', label: 'Total', align: 'right', render: (r) => cedis(r.total) },
        ]} />
      <Pager meta={list.meta} onPage={setPage} />
      <PoForm open={creating} onClose={() => setCreating(false)} onSaved={(id) => { list.reload(); setOpenId(id); }} />
      <PoDetail id={openId} onClose={() => setOpenId(null)} onChanged={list.reload} onCreateInvoice={onCreateInvoice} />
    </>
  );
}

/* ------------------------------------------------------------------ invoices */

function InvoiceForm({ fromPo, open, onClose, onSaved }) {
  const suppliers = useApi(() => (open && !fromPo ? api.get('/v1/suppliers', { per_page: 200 }) : Promise.resolve({ data: [] })), [open, fromPo]);
  const [f, setF] = useState({ supplier_id: '', invoice_no: '', invoice_date: today(), due_date: '', tax_total: '' });
  const [lines, setLines] = useState(null);
  const initial = useMemo(() => (fromPo ? fromPo.items.filter((i) => Number(i.qty_received) > 0).map((i) => ({
    product_id: i.product_id, name: i.name, sku: i.sku, qty: String(Number(i.qty_received)), unit_cost: toMoney(i.unit_cost),
  })) : []), [fromPo]);
  const ls = lines ?? initial;
  const close = () => { setLines(null); setF({ supplier_id: '', invoice_no: '', invoice_date: today(), due_date: '', tax_total: '' }); onClose(); };
  const submit = async () => {
    const r = await api.post('/v1/supplier-invoices', {
      po_id: fromPo ? fromPo.id : null, supplier_id: fromPo ? null : Number(f.supplier_id), invoice_no: f.invoice_no, invoice_date: f.invoice_date,
      due_date: f.due_date || null, tax_total: f.tax_total || null, items: ls.map((l) => ({ product_id: l.product_id, qty: l.qty, unit_cost: l.unit_cost })),
    });
    toast.ok(r.data.match_status === 'matched' ? 'Invoice recorded — matches the PO and delivery' : `Invoice recorded — match: ${label(r.data.match_status)}`);
    close(); onSaved(r.data.id);
  };
  return (
    <FormModal open={open} wide title={fromPo ? `Supplier invoice for ${fromPo.po_no}` : 'Record supplier invoice'} subtitle="Enter exactly what is printed on the supplier's invoice. It is checked against the PO and the goods received."
      onClose={close} onSubmit={submit} submitLabel="Record invoice">
      {(err) => (
        <div className="space-y-4">
          <div className="grid gap-3 sm:grid-cols-2">
            {!fromPo && (
              <Select label="Supplier" value={f.supplier_id} onChange={(e) => setF({ ...f, supplier_id: e.target.value })} error={err.supplier_id} required>
                <option value="">Choose…</option>
                {(suppliers.data || []).map((s) => <option key={s.id} value={s.id}>{s.name}</option>)}
              </Select>
            )}
            <Input label="Supplier's invoice number" value={f.invoice_no} onChange={(e) => setF({ ...f, invoice_no: e.target.value })} error={err.invoice_no} required />
            <Input label="Invoice date" type="date" max={today()} value={f.invoice_date} onChange={(e) => setF({ ...f, invoice_date: e.target.value })} error={err.invoice_date} required />
            <Input label="Due date" type="date" value={f.due_date} onChange={(e) => setF({ ...f, due_date: e.target.value })} error={err.due_date} hint="Blank = invoice date + supplier terms" />
            <Input label="Tax on the invoice (₵)" inputMode="decimal" value={f.tax_total} onChange={(e) => setF({ ...f, tax_total: e.target.value })} error={err.tax_total} />
          </div>
          {!fromPo && <ProductSearch onPick={(p) => setLines(addCostLine(ls, p))} placeholder="Search or scan an invoiced product…" />}
          {err.items && <Alert>{err.items}</Alert>}
          <CostLines lines={ls} onChange={setLines} qtyLabel="Billed qty" />
        </div>
      )}
    </FormModal>
  );
}

function PayForm({ invoice, onClose, onDone }) {
  const [f, setF] = useState({ amount: invoice ? toMoney(invoice.outstanding) : '', method: 'bank', reference: '', paid_at: today(), note: '' });
  const [clientUuid] = useState(uuid);
  const submit = async () => {
    await api.post('/v1/supplier-payments', { invoice_id: invoice.id, amount: f.amount, method: f.method, reference: f.reference || null, paid_at: f.paid_at, note: f.note || null, client_uuid: clientUuid });
    toast.ok('Payment recorded'); onDone();
  };
  return (
    <FormModal open={Boolean(invoice)} title={invoice ? `Pay ${invoice.supplier.name}` : ''} subtitle={invoice ? `${invoice.invoice_no} · outstanding ${cedis(invoice.outstanding)}` : ''} onClose={onClose} onSubmit={submit} submitLabel="Record payment">
      {(err) => (
        <div className="grid gap-3 sm:grid-cols-2">
          <Input label="Amount (₵)" inputMode="decimal" value={f.amount} onChange={(e) => setF({ ...f, amount: e.target.value })} error={err.amount} required />
          <Select label="Paid by" value={f.method} onChange={(e) => setF({ ...f, method: e.target.value })} error={err.method}>
            <option value="bank">Bank transfer</option><option value="momo">MoMo</option><option value="cash">Cash</option><option value="cheque">Cheque</option><option value="card">Card</option>
          </Select>
          <Input label="Reference" value={f.reference} onChange={(e) => setF({ ...f, reference: e.target.value })} error={err.reference} />
          <Input label="Paid on" type="date" max={today()} value={f.paid_at} onChange={(e) => setF({ ...f, paid_at: e.target.value })} error={err.paid_at} />
          <div className="sm:col-span-2"><Input label="Note" value={f.note} onChange={(e) => setF({ ...f, note: e.target.value })} /></div>
        </div>
      )}
    </FormModal>
  );
}

function InvoiceDetail({ id, onClose, onChanged }) {
  const me = useAuth((s) => s.me);
  const canManage = usePermission('supplier_invoice.manage');
  const canPay = usePermission('supplier_payment.manage');
  const d = useApi(() => (id ? api.get(`/v1/supplier-invoices/${id}`) : Promise.resolve({ data: null })), [id]);
  const [pay, setPay] = useState(false);
  const [override, setOverride] = useState(false);
  const [voiding, setVoiding] = useState(false);
  const [busy, setBusy] = useState('');
  const inv = d.data;
  const reload = () => { d.reload(); onChanged(); };
  const act = async (path, msg) => {
    setBusy(path);
    try { await api.post(`/v1/supplier-invoices/${inv.id}/${path}`); toast.ok(msg); reload(); } catch (e) { toast.error(e.message); } finally { setBusy(''); }
  };
  const attach = async (file) => {
    if (!file) return;
    try { await api.upload(`/v1/supplier-invoices/${inv.id}/attachment`, file); toast.ok('Invoice scan attached'); reload(); } catch (e) { toast.error(e.message); }
  };
  const mine = inv && me && inv.created_by_id === me.user.id;
  const approvable = inv && inv.status === 'open' && ['matched', 'overridden'].includes(inv.match_status);
  return (
    <>
      <Modal open={Boolean(id)} wide title={inv ? `Invoice ${inv.invoice_no}` : 'Invoice'} subtitle={inv ? `${inv.supplier.name}${inv.po_no ? ` · ${inv.po_no}` : ''} · due ${inv.due_date || '—'}` : ''} onClose={onClose}
        footer={inv && (
          <>
            {canManage && inv.status === 'open' && <Button variant="outline" onClick={() => setVoiding(true)}>Void</Button>}
            {canManage && inv.status === 'open' && inv.po_id && <Button variant="outline" loading={busy === 'rematch'} onClick={() => act('rematch', 'Match re-checked')}>Re-check match</Button>}
            {canManage && inv.status === 'open' && inv.match_status === 'mismatch' && <Button variant="outline" onClick={() => setOverride(true)}>Accept difference…</Button>}
            {canPay && approvable && <Button loading={busy === 'approve'} disabled={mine} title={mine ? 'Someone else must approve an invoice you recorded' : ''} onClick={() => act('approve', 'Invoice approved for payment')}>Approve for payment</Button>}
            {canPay && ['approved', 'partially_paid'].includes(inv.status) && <Button onClick={() => setPay(true)}>Record payment</Button>}
          </>
        )}>
        {d.error && <Alert>{d.error}</Alert>}
        {inv && (
          <div className="space-y-5">
            <div className="grid gap-3 sm:grid-cols-4">
              <Stat label="Total" value={cedis(inv.total)} />
              <Stat label="Paid" value={cedis(inv.paid)} />
              <Stat label="Outstanding" value={cedis(inv.outstanding)} tone={inv.overdue ? 'red' : undefined} sub={inv.overdue ? 'Overdue' : null} />
              <Stat label="Status" value={<span className="flex flex-wrap gap-1"><Badge tone={INV_TONE[inv.status]}>{label(inv.status)}</Badge><Badge tone={MATCH_TONE[inv.match_status]}>{label(inv.match_status)}</Badge></span>} />
            </div>
            {inv.match_status === 'mismatch' && <Alert>This invoice does not match the purchase order and goods received. Fix it with the supplier, or accept the difference with a reason.</Alert>}
            {inv.override_reason && <Alert tone="gold">Difference accepted by {inv.overridden_by}: {inv.override_reason}</Alert>}
            {inv.match_details && inv.match_details.lines && (
              <Table rows={inv.match_details.lines} rowKey="product_id"
                columns={[
                  { key: 'name', label: 'Product' },
                  { key: 'invoice_qty', label: 'Billed', align: 'right', render: (r) => fmtQty(r.invoice_qty) },
                  { key: 'received_qty', label: 'Received', align: 'right', render: (r) => (r.received_qty != null ? fmtQty(r.received_qty) : '—') },
                  { key: 'po_qty', label: 'Ordered', align: 'right', render: (r) => (r.po_qty != null ? fmtQty(r.po_qty) : '—') },
                  { key: 'invoice_unit_cost', label: 'Billed price', align: 'right', render: (r) => cedis(r.invoice_unit_cost) },
                  { key: 'po_unit_cost', label: 'PO price', align: 'right', render: (r) => (r.po_unit_cost != null ? cedis(r.po_unit_cost) : '—') },
                  { key: 'problems', label: 'Check', render: (r) => (r.problems.length ? r.problems.map((p) => <Badge key={p} tone="red" className="mr-1">{PROBLEM[p] || label(p)}</Badge>) : <Badge tone="green">OK</Badge>) },
                ]} />
            )}
            {!inv.match_details && (
              <Table rows={inv.items} rowKey="product_id"
                columns={[{ key: 'name', label: 'Product' }, { key: 'qty', label: 'Qty', align: 'right', render: (r) => fmtQty(r.qty) }, { key: 'unit_cost', label: 'Unit cost', align: 'right', render: (r) => cedis(r.unit_cost) }, { key: 'line_total', label: 'Line', align: 'right', render: (r) => cedis(r.line_total) }]} />
            )}
            <div className="flex flex-wrap items-center gap-3 text-sm">
              {inv.has_attachment ? (
                <Button size="sm" variant="outline" onClick={() => api.download(`/v1/supplier-invoices/${inv.id}/attachment`, null, { open: true }).catch((e) => toast.error(e.message))}>View invoice scan</Button>
              ) : canManage && (
                <label className="cursor-pointer rounded-lg border border-dashed border-gray-300 px-3 py-1.5 text-gray-600 hover:bg-gray-50">
                  Attach invoice scan (PDF or photo)
                  <input type="file" accept="application/pdf,image/*" className="hidden" onChange={(e) => attach(e.target.files[0])} />
                </label>
              )}
              <span className="text-gray-500">Recorded by {inv.created_by} · {dateTime(inv.created_at)}{inv.approved_by ? ` · approved by ${inv.approved_by}` : ''}</span>
            </div>
            {inv.payments.length > 0 && (
              <div>
                <h3 className="mb-2 text-sm font-bold text-gray-700">Payments</h3>
                <Table rows={inv.payments} columns={[{ key: 'paid_at', label: 'Paid', render: (r) => dateTime(r.paid_at) }, { key: 'method', label: 'Method' }, { key: 'reference', label: 'Reference' }, { key: 'amount', label: 'Amount', align: 'right', render: (r) => cedis(r.amount) }]} />
              </div>
            )}
          </div>
        )}
      </Modal>
      {pay && <PayForm invoice={inv} onClose={() => setPay(false)} onDone={() => { setPay(false); reload(); }} />}
      <ConfirmModal open={override} askReason reasonLabel="Why is the difference acceptable?" title="Accept the difference" confirmLabel="Accept"
        message="The invoice can then be approved. This is recorded in the audit log with your name." onClose={() => setOverride(false)}
        onConfirm={(reason) => withStepUp(() => api.post(`/v1/supplier-invoices/${inv.id}/override-match`, { reason })).then(() => { toast.ok('Difference accepted'); reload(); })} />
      <ConfirmModal open={voiding} danger askReason title="Void this invoice?" confirmLabel="Void" onClose={() => setVoiding(false)}
        onConfirm={(reason) => withStepUp(() => api.post(`/v1/supplier-invoices/${inv.id}/void`, { reason })).then(() => { toast.ok('Invoice voided'); reload(); })} />
    </>
  );
}

function InvoicesTab({ openId, setOpenId }) {
  const canManage = usePermission('supplier_invoice.manage');
  const [status, setStatus] = useState('unpaid');
  const [match, setMatch] = useState('');
  const [overdue, setOverdue] = useState(false);
  const [page, setPage] = useState(1);
  const [creating, setCreating] = useState(false);
  const list = useApi(() => api.get('/v1/supplier-invoices', { status: status || undefined, match_status: match || undefined, overdue: overdue ? 1 : undefined, page, per_page: 25 }), [status, match, overdue, page]);
  return (
    <>
      <div className="mb-3 flex flex-wrap items-center gap-2">
        <Select value={status} onChange={(e) => { setStatus(e.target.value); setPage(1); }} aria-label="Status" className="w-44">
          <option value="unpaid">Unpaid</option><option value="">All</option>
          {Object.keys(INV_TONE).map((s) => <option key={s} value={s}>{label(s)}</option>)}
        </Select>
        <Select value={match} onChange={(e) => { setMatch(e.target.value); setPage(1); }} aria-label="Match" className="w-44">
          <option value="">Any match result</option>
          {Object.keys(MATCH_TONE).map((s) => <option key={s} value={s}>{label(s)}</option>)}
        </Select>
        <label className="flex items-center gap-2 text-sm"><input type="checkbox" checked={overdue} onChange={(e) => setOverdue(e.target.checked)} /> Overdue only</label>
        <div className="flex-1" />
        {canManage && <Button onClick={() => setCreating(true)}><Icon name="plus" className="h-4 w-4" /> Invoice without PO</Button>}
      </div>
      <Table loading={list.loading} error={list.error} rows={list.data} onRowClick={(r) => setOpenId(r.id)} empty="No invoices match."
        columns={[
          { key: 'invoice_no', label: 'Invoice', render: (r) => <span className="font-semibold">{r.invoice_no}</span> },
          { key: 'supplier', label: 'Supplier', render: (r) => r.supplier.name },
          { key: 'po_no', label: 'PO' },
          { key: 'due_date', label: 'Due', render: (r) => <span className={r.overdue ? 'font-semibold text-red-600' : ''}>{r.due_date}</span> },
          { key: 'match_status', label: 'Match', render: (r) => <Badge tone={MATCH_TONE[r.match_status]}>{label(r.match_status)}</Badge> },
          { key: 'status', label: 'Status', render: (r) => <Badge tone={INV_TONE[r.status]}>{label(r.status)}</Badge> },
          { key: 'total', label: 'Total', align: 'right', render: (r) => cedis(r.total) },
          { key: 'outstanding', label: 'Outstanding', align: 'right', render: (r) => cedis(r.outstanding) },
        ]} />
      <Pager meta={list.meta} onPage={setPage} />
      <InvoiceForm open={creating} onClose={() => setCreating(false)} onSaved={(id) => { list.reload(); setOpenId(id); }} />
      <InvoiceDetail id={openId} onClose={() => setOpenId(null)} onChanged={list.reload} />
    </>
  );
}

function PaymentsTab() {
  const [page, setPage] = useState(1);
  const list = useApi(() => api.get('/v1/supplier-payments', { page, per_page: 25 }), [page]);
  return (
    <>
      <Table loading={list.loading} error={list.error} rows={list.data} empty="No supplier payments yet."
        columns={[
          { key: 'paid_at', label: 'Paid', render: (r) => dateTime(r.paid_at) },
          { key: 'supplier', label: 'Supplier', render: (r) => r.supplier.name },
          { key: 'invoice_no', label: 'Invoice' },
          { key: 'method', label: 'Method', render: (r) => label(r.method) },
          { key: 'reference', label: 'Reference' },
          { key: 'paid_by', label: 'Recorded by' },
          { key: 'amount', label: 'Amount', align: 'right', render: (r) => cedis(r.amount) },
        ]} />
      <Pager meta={list.meta} onPage={setPage} />
    </>
  );
}

function ReceiptsTab() {
  const [page, setPage] = useState(1);
  const list = useApi(() => api.get('/v1/goods-receipts', { page, per_page: 25 }), [page]);
  return (
    <>
      <Table loading={list.loading} error={list.error} rows={list.data} empty="Nothing received yet."
        columns={[
          { key: 'grn_no', label: 'GRN', render: (r) => <span className="font-semibold">{r.grn_no}</span> },
          { key: 'received_at', label: 'Received', render: (r) => dateTime(r.received_at) },
          { key: 'po_no', label: 'PO' },
          { key: 'supplier', label: 'Supplier', render: (r) => (r.supplier ? r.supplier.name : '—') },
          { key: 'location', label: 'Warehouse' },
          { key: 'supplier_delivery_note', label: 'Delivery note' },
          { key: 'received_by', label: 'Received by' },
          { key: 'total_cost', label: 'Value', align: 'right', render: (r) => cedis(r.total_cost) },
        ]} />
      <Pager meta={list.meta} onPage={setPage} />
    </>
  );
}

export default function Purchasing() {
  const can = useAuth((s) => s.can);
  const tabs = [
    can('po.view') && { value: 'orders', label: 'Purchase orders' },
    can('supplier.view') && { value: 'suppliers', label: 'Suppliers' },
    can('po.view|po.receive') && { value: 'receipts', label: 'Goods received' },
    can('supplier_invoice.manage|supplier_payment.manage') && { value: 'invoices', label: 'Supplier invoices' },
    can('supplier_payment.manage') && { value: 'payments', label: 'Payments' },
  ].filter(Boolean);
  const [tab, setTab] = useState(tabs[0] ? tabs[0].value : 'orders');
  const [poId, setPoId] = useState(null);
  const [invId, setInvId] = useState(null);
  const [invoiceFromPo, setInvoiceFromPo] = useState(null);
  if (!tabs.length) return <Alert>You do not have access to purchasing.</Alert>;
  return (
    <>
      <PageHeader title="Purchasing" subtitle="Suppliers, purchase orders, goods received, supplier invoices and payments" />
      <Tabs tabs={tabs} value={tab} onChange={setTab} />
      {tab === 'orders' && <OrdersTab openId={poId} setOpenId={setPoId} onCreateInvoice={(po) => { setPoId(null); setInvoiceFromPo(po); }} />}
      {tab === 'suppliers' && <SuppliersTab onOpenPo={(id) => { setTab('orders'); setPoId(id); }} onOpenInvoice={(id) => { setTab('invoices'); setInvId(id); }} />}
      {tab === 'receipts' && <ReceiptsTab />}
      {tab === 'invoices' && <InvoicesTab openId={invId} setOpenId={setInvId} />}
      {tab === 'payments' && <PaymentsTab />}
      <InvoiceForm fromPo={invoiceFromPo} open={Boolean(invoiceFromPo)} onClose={() => setInvoiceFromPo(null)} onSaved={(id) => { setInvoiceFromPo(null); setTab('invoices'); setInvId(id); }} />
    </>
  );
}
