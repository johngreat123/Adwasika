// Sales: every receipt from every till and warehouse the user can see, with filters,
// the receipt itself, and refunds / voids (manager approval when the server asks for it).
import { useMemo, useState } from 'react';
import { api } from '../lib/api';
import { uuid } from '../lib/b64';
import { useAuth } from '../stores/auth';
import { cedis, dateTime, qty as fmtQty } from '../lib/money';
import { KV, Modal, Pager, SearchBox, Select, Stat, Table, Textarea, toast, useApi, useDebounced } from '../components/kit';
import { Alert, Badge, Button, PageHeader } from '../components/ui';
import Receipt, { printReceipt } from '../components/Receipt';
import { printA4Invoice } from '../components/InvoiceA4';
import ManagerOverride, { overrideFromError } from '../components/ManagerOverride';

const METHOD = { cash: 'Cash', momo: 'MoMo', card: 'Card', bank: 'Bank', credit: 'Credit', loyalty: 'Points' };
const TYPE_TONE = { sale: 'green', refund: 'gold', void: 'red' };
const today = () => new Date().toISOString().slice(0, 10);
const daysAgo = (n) => new Date(Date.now() - n * 86400000).toISOString().slice(0, 10);

export default function Sales() {
  const me = useAuth((s) => s.me);
  const perms = (me && me.permissions) || [];
  const [q, setQ] = useState('');
  const dq = useDebounced(q, 300);
  const [locationId, setLocationId] = useState('');
  const [type, setType] = useState('');
  const [method, setMethod] = useState('');
  const [from, setFrom] = useState(daysAgo(6));
  const [to, setTo] = useState(today());
  const [page, setPage] = useState(1);
  const [detail, setDetail] = useState(null);

  const params = useMemo(() => ({
    q: dq || undefined, location_id: locationId || undefined, type: type || undefined, method: method || undefined,
    from: from || undefined, to: to || undefined, page, per_page: 25,
  }), [dq, locationId, type, method, from, to, page]);
  const list = useApi(() => api.get('/v1/sales', params), [params]);
  const totals = (list.meta && list.meta.totals) || {};
  const reset = (fn) => (v) => { fn(v); setPage(1); };

  return (
    <>
      <PageHeader title="Sales" subtitle="Receipts from every till and warehouse, with refunds and voids" />
      <div className="mb-4 grid gap-3 sm:grid-cols-3">
        <Stat label="Net takings" value={cedis(totals.takings || 0)} sub={`${from || '…'} to ${to || '…'}`} />
        <Stat label="Sales" value={totals.sales ?? '—'} sub="Receipts (excluding refunds and voids)" />
        {'profit' in totals && <Stat label="Profit" value={cedis(totals.profit)} tone="gold" sub="After cost of goods" />}
      </div>

      <div className="mb-3 grid gap-2 sm:grid-cols-2 lg:grid-cols-3 2xl:grid-cols-7">
        <SearchBox className="sm:col-span-2 lg:col-span-1 2xl:col-span-2" value={q} onChange={reset(setQ)} placeholder="Receipt no., customer name or phone" />
        <Select value={locationId} onChange={(e) => reset(setLocationId)(e.target.value)} aria-label="Location">
          <option value="">All locations</option>
          {((me && me.locations) || []).map((l) => <option key={l.id} value={l.id}>{l.name}</option>)}
        </Select>
        <Select value={type} onChange={(e) => reset(setType)(e.target.value)} aria-label="Type">
          <option value="">Sales, refunds, voids</option>
          <option value="sale">Sales only</option>
          <option value="refund">Refunds</option>
          <option value="void">Voids</option>
        </Select>
        <Select value={method} onChange={(e) => reset(setMethod)(e.target.value)} aria-label="Payment method">
          <option value="">Any payment</option>
          {Object.entries(METHOD).map(([k, v]) => <option key={k} value={k}>{v}</option>)}
        </Select>
        <div className="flex gap-1 sm:col-span-2 lg:col-span-2 2xl:col-span-2">
          <input type="date" value={from} onChange={(e) => reset(setFrom)(e.target.value)} className="h-10 w-full rounded-lg border-gray-300 text-sm" aria-label="From" />
          <input type="date" value={to} onChange={(e) => reset(setTo)(e.target.value)} className="h-10 w-full rounded-lg border-gray-300 text-sm" aria-label="To" />
        </div>
      </div>

      <Table loading={list.loading} error={list.error} rows={list.data} onRowClick={(r) => setDetail(r.id)} empty="No sales match these filters."
        columns={[
          { key: 'sale_no', label: 'Receipt', render: (r) => <span className="font-semibold">{r.sale_no}</span> },
          { key: 'created_at', label: 'Time', render: (r) => dateTime(r.created_at) },
          { key: 'location', label: 'Location' },
          { key: 'cashier', label: 'Cashier', render: (r) => r.cashier && r.cashier.name },
          { key: 'customer', label: 'Customer', render: (r) => (r.customer ? r.customer.name : '—') },
          { key: 'methods', label: 'Paid by', render: (r) => (r.methods || []).map((m) => METHOD[m] || m).join(', ') || '—' },
          { key: 'sale_type', label: 'Type', render: (r) => <Badge tone={TYPE_TONE[r.sale_type]}>{r.sale_type}{r.channel === 'offline_sync' ? ' · offline' : ''}</Badge> },
          { key: 'total', label: 'Total', align: 'right', render: (r) => <span className={r.total < 0 ? 'text-red-600' : ''}>{cedis(r.total)}</span> },
        ]} />
      <Pager meta={list.meta} onPage={setPage} />

      <SaleDetail id={detail} perms={perms} onClose={() => setDetail(null)} onChanged={() => list.reload()} />
    </>
  );
}

function SaleDetail({ id, perms, onClose, onChanged }) {
  const d = useApi(() => (id ? api.get(`/v1/sales/${id}`) : Promise.resolve({ data: null })), [id]);
  const [receipt, setReceipt] = useState(null);
  const [action, setAction] = useState(null); // 'refund' | 'void'
  const s = d.data;
  const can = (p) => perms.includes(p);

  async function showReceipt() {
    try { setReceipt((await api.get(`/v1/sales/${id}/receipt`)).data); } catch (e) { toast.error(e.message); }
  }

  return (
    <>
      <Modal open={Boolean(id)} wide title={s ? `Receipt ${s.sale_no}` : 'Sale'} subtitle={s ? `${s.location} · ${dateTime(s.created_at)}` : ''} onClose={onClose}
        footer={s && <>
          <Button variant="outline" onClick={showReceipt}>View / print receipt</Button>
          {s.sale_type === 'sale' && !s.fully_reversed && can('pos.refund') && <Button variant="accent" onClick={() => setAction('refund')}>Refund</Button>}
          {s.sale_type === 'sale' && !s.fully_reversed && !s.reversals.length && can('pos.void') && <Button variant="danger" onClick={() => setAction('void')}>Void</Button>}
        </>}>
        {d.loading && !s && <p className="text-sm text-gray-500">Loading…</p>}
        {d.error && <Alert>{d.error}</Alert>}
        {s && (
          <div className="space-y-4">
            <dl className="grid grid-cols-2 gap-3 sm:grid-cols-4">
              <KV label="Type"><Badge tone={TYPE_TONE[s.sale_type]}>{s.sale_type}</Badge>{s.original_sale_no && <span className="ml-1 text-xs">of {s.original_sale_no}</span>}</KV>
              <KV label="Cashier">{s.cashier && s.cashier.name}</KV>
              <KV label="Customer">{s.customer ? s.customer.name : 'Walk-in'}</KV>
              <KV label="Channel">{s.channel === 'offline_sync' ? 'Sold offline, synced' : 'Online'}</KV>
              {s.approved_by && <KV label="Approved by">{s.approved_by.name}</KV>}
              {s.reversal_reason && <KV label="Reason">{s.reversal_reason}</KV>}
            </dl>
            <Table rows={s.items} columns={[
              { key: 'name', label: 'Item', render: (i) => <><p className="font-medium">{i.name}</p><p className="text-xs text-gray-500">{i.sku}</p></> },
              { key: 'qty', label: 'Qty', align: 'right', render: (i) => fmtQty(i.qty) },
              { key: 'unit_price', label: 'Price', align: 'right', render: (i) => cedis(i.unit_price) },
              { key: 'line_discount', label: 'Discount', align: 'right', render: (i) => (i.line_discount ? `−${cedis(i.line_discount)}` : '—') },
              { key: 'line_total', label: 'Total', align: 'right', render: (i) => cedis(i.line_total) },
              ...(s.sale_type === 'sale' ? [{ key: 'remaining_qty', label: 'Refundable', align: 'right', render: (i) => fmtQty(i.remaining_qty) }] : []),
            ]} />
            <div className="grid gap-4 sm:grid-cols-2">
              <div className="rounded-lg bg-gray-50 p-3 text-sm">
                <p className="mb-1 font-semibold">Payments</p>
                {s.payments.map((p, k) => (
                  <div key={k} className="flex justify-between">
                    <span>{METHOD[p.method] || p.method}{p.momo_network ? ` (${p.momo_network.toUpperCase()})` : ''}{p.reference ? ` · ${p.reference}` : ''}</span>
                    <span>{cedis(p.amount)}</span>
                  </div>
                ))}
                {s.change_given > 0 && <div className="flex justify-between text-gray-500"><span>Change given</span><span>{cedis(s.change_given)}</span></div>}
              </div>
              <div className="rounded-lg bg-gray-50 p-3 text-sm">
                <div className="flex justify-between"><span>Subtotal</span><span>{cedis(s.subtotal)}</span></div>
                {s.discount_total !== 0 && <div className="flex justify-between"><span>Discount</span><span>−{cedis(Math.abs(s.discount_total))}</span></div>}
                {s.taxes.map((t) => <div key={t.code} className="flex justify-between text-xs text-gray-500"><span>{t.code} {Number(t.rate)}%</span><span>{cedis(t.tax_amount)}</span></div>)}
                <div className="mt-1 flex justify-between text-base font-bold"><span>Total</span><span>{cedis(s.total)}</span></div>
                {perms.includes('cost.view') && <div className="flex justify-between text-xs text-gray-500"><span>Profit</span><span>{cedis(s.profit_total)}</span></div>}
              </div>
            </div>
            {s.reversals.length > 0 && (
              <div className="text-sm">
                <p className="mb-1 font-semibold">Refunds and voids</p>
                {s.reversals.map((r) => <p key={r.id}>{r.sale_no} · {r.sale_type} · {cedis(r.total)} · {r.reason} · {dateTime(r.created_at)}</p>)}
              </div>
            )}
          </div>
        )}
      </Modal>

      <Modal open={Boolean(receipt)} title="Receipt" onClose={() => setReceipt(null)}
        footer={<><Button variant="outline" onClick={() => setReceipt(null)}>Close</Button><Button variant="outline" onClick={async () => { if (!(await printA4Invoice(receipt))) toast.error('Allow pop-ups to print the invoice.'); }}>A4 invoice</Button><Button onClick={async () => { if (!(await printReceipt(receipt))) toast.error('Allow pop-ups to print the receipt.'); }}>Print receipt</Button></>}>
        <div className="max-h-[60vh] overflow-y-auto rounded-lg border border-gray-200"><Receipt data={receipt} /></div>
      </Modal>

      <ReverseModal sale={action ? s : null} kind={action} onClose={() => setAction(null)}
        onDone={(r) => { setAction(null); d.reload(); onChanged(); setReceipt(r); }} />
    </>
  );
}

function ReverseModal({ sale, kind, onClose, onDone }) {
  const [reason, setReason] = useState('');
  const [method, setMethod] = useState('cash');
  const [restock, setRestock] = useState(true);
  const [qtys, setQtys] = useState({});
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState(null);
  const [override, setOverride] = useState(null);
  const [clientUuid] = useState(uuid);
  const open = Boolean(sale);

  const lines = sale ? sale.items.filter((i) => Number(i.remaining_qty) > 0) : [];
  const chosen = lines.map((i) => ({ i, q: qtys[i.id] === undefined ? Number(i.remaining_qty) : Number(qtys[i.id]) })).filter((x) => x.q > 0);
  const estimate = chosen.reduce((s, x) => s + Math.round((x.i.line_total * x.q) / Number(x.i.qty)), 0);
  const isFull = kind === 'void' || chosen.every((x) => x.q === Number(x.i.remaining_qty)) && chosen.length === lines.length;

  async function submit(token) {
    setBusy(true); setError(null);
    try {
      const body = { reason, client_uuid: clientUuid };
      if (kind === 'refund') {
        Object.assign(body, { restock, refund_method: method, lines: isFull ? null : chosen.map((x) => ({ sale_item_id: x.i.id, qty: x.q.toFixed(3) })) });
      }
      const r = await api.post(`/v1/sales/${sale.id}/${kind}`, body, { idem: clientUuid, override: token || undefined });
      toast.ok(kind === 'refund' ? 'Refund recorded' : 'Sale voided');
      setReason(''); setQtys({});
      onDone(r.data);
    } catch (e) {
      const ov = overrideFromError(e);
      if (ov) setOverride(ov); else setError(e.message);
    } finally { setBusy(false); }
  }

  const credit = sale && (sale.methods || []).includes('credit');
  return (
    <>
      <Modal open={open && !override} title={kind === 'refund' ? `Refund ${sale ? sale.sale_no : ''}` : `Void ${sale ? sale.sale_no : ''}`} onClose={onClose}
        subtitle={kind === 'void' ? 'Cancels the whole sale (same day only). Stock goes back.' : 'Choose what is coming back. The rest of the receipt stays.'}
        footer={<>
          <Button variant="outline" onClick={onClose}>Cancel</Button>
          <Button variant={kind === 'void' ? 'danger' : 'accent'} loading={busy} disabled={reason.trim().length < 3 || (kind === 'refund' && !chosen.length)} onClick={() => submit(null)}>
            {kind === 'refund' ? `Refund ${cedis(estimate)}` : 'Void sale'}
          </Button>
        </>}>
        <div className="space-y-4">
          {error && <Alert>{error}</Alert>}
          {kind === 'refund' && (
            <>
              <table className="w-full text-sm">
                <thead className="text-left text-xs uppercase text-gray-500"><tr><th className="py-1">Item</th><th className="py-1 text-right">Can refund</th><th className="py-1 text-right">Refund qty</th></tr></thead>
                <tbody>
                  {lines.map((i) => (
                    <tr key={i.id} className="border-t border-gray-100">
                      <td className="py-1.5">{i.name}</td>
                      <td className="py-1.5 text-right">{fmtQty(i.remaining_qty)}</td>
                      <td className="py-1.5 text-right">
                        <input className="h-8 w-20 rounded-lg border-gray-300 text-right text-sm" inputMode="decimal"
                          value={qtys[i.id] ?? Number(i.remaining_qty)}
                          onChange={(e) => { const v = e.target.value.replace(/[^\d.]/g, ''); setQtys({ ...qtys, [i.id]: Math.min(Number(v || 0), Number(i.remaining_qty)) }); }} />
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
              <div className="grid grid-cols-2 gap-3">
                <Select label="Pay back by" value={method} onChange={(e) => setMethod(e.target.value)} disabled={credit}>
                  <option value="cash">Cash from the drawer</option>
                  <option value="momo">MoMo</option>
                  <option value="bank">Bank transfer</option>
                </Select>
                <label className="mt-6 flex items-center gap-2 text-sm"><input type="checkbox" checked={restock} onChange={(e) => setRestock(e.target.checked)} className="rounded text-brand" /> Put items back in stock</label>
              </div>
              {credit && <Alert tone="blue">This was a credit sale: the refund reduces the customer’s balance first.</Alert>}
              <p className="text-xs text-gray-500">Estimated refund {cedis(estimate)} — the server works out the exact amount, including taxes and discounts.</p>
            </>
          )}
          <Textarea label="Reason" value={reason} onChange={(e) => setReason(e.target.value)} placeholder={kind === 'refund' ? 'e.g. Damaged item returned' : 'e.g. Rung up twice'} required />
        </div>
      </Modal>
      <ManagerOverride request={override} onClose={() => setOverride(null)} onApproved={(t) => { setOverride(null); submit(t); }} />
    </>
  );
}
