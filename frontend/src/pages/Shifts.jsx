// Shifts: every till session with its X / Z report (opening float, cash sales, refunds,
// payouts, expected vs counted cash) and the manager sign-off for over/short drawers.
import { useMemo, useState } from 'react';
import { Link } from 'react-router-dom';
import { api } from '../lib/api';
import { useAuth } from '../stores/auth';
import { cedis, dateTime } from '../lib/money';
import { FormModal, KV, Modal, Pager, Select, Table, Textarea, toast, useApi } from '../components/kit';
import { Alert, Badge, Button, PageHeader } from '../components/ui';

const MOVE = { payout: 'Payout', drop: 'Cash drop', cash_in: 'Cash in', no_sale: 'No sale (drawer opened)' };
const METHOD = { cash: 'Cash', momo: 'MoMo', card: 'Card', bank: 'Bank', credit: 'Credit' };
const hm = (iso) => (iso ? new Date(iso).toLocaleTimeString('en-GH', { hour: '2-digit', minute: '2-digit', hour12: false }) : '');

function OverShort({ v }) {
  if (v === null || v === undefined) return <span className="text-gray-400">—</span>;
  if (v === 0) return <Badge tone="green">balanced</Badge>;
  return <Badge tone={v > 0 ? 'gold' : 'red'}>{v > 0 ? 'over' : 'short'} {cedis(Math.abs(v))}</Badge>;
}

export default function Shifts() {
  const me = useAuth((s) => s.me);
  const perms = (me && me.permissions) || [];
  const [locationId, setLocationId] = useState('');
  const [status, setStatus] = useState('');
  const [needs, setNeeds] = useState(false);
  const [page, setPage] = useState(1);
  const [detail, setDetail] = useState(null);
  const params = useMemo(() => ({ location_id: locationId || undefined, status: status || undefined, needs_signoff: needs ? 1 : undefined, page, per_page: 25 }),
    [locationId, status, needs, page]);
  const list = useApi(() => api.get('/v1/shifts', params), [params]);
  const branches = ((me && me.locations) || []).filter((l) => l.type === 'branch');

  return (
    <>
      <PageHeader title="Shifts" subtitle="Till sessions, cash counts and Z reports"
        actions={perms.includes('shift.open') && <Link to="/pos"><Button>Open the till</Button></Link>} />
      <div className="mb-3 flex flex-wrap items-center gap-3">
        <div className="w-56">
          <Select value={locationId} onChange={(e) => { setLocationId(e.target.value); setPage(1); }} aria-label="Branch">
            <option value="">All branches</option>
            {branches.map((l) => <option key={l.id} value={l.id}>{l.name}</option>)}
          </Select>
        </div>
        <div className="w-40">
          <Select value={status} onChange={(e) => { setStatus(e.target.value); setPage(1); }} aria-label="Status">
            <option value="">Open and closed</option>
            <option value="open">Open now</option>
            <option value="closed">Closed</option>
          </Select>
        </div>
        <label className="flex items-center gap-2 text-sm"><input type="checkbox" checked={needs} onChange={(e) => { setNeeds(e.target.checked); setPage(1); }} className="rounded text-brand" /> Waiting for manager sign-off</label>
      </div>
      <Table loading={list.loading} error={list.error} rows={list.data} onRowClick={(r) => setDetail(r.id)} empty="No shifts yet. Cashiers open a shift on the till."
        columns={[
          { key: 'id', label: 'Shift', render: (r) => <span className="font-semibold">#{r.id}</span> },
          { key: 'location', label: 'Branch' },
          { key: 'user', label: 'Cashier', render: (r) => r.user && r.user.name },
          { key: 'opened_at', label: 'Opened', render: (r) => dateTime(r.opened_at) },
          { key: 'schedule', label: 'Shift time', render: (r) => (r.schedule ? <span>{r.schedule.name || 'Shift'} {hm(r.schedule.start)}–{hm(r.schedule.end)}{r.schedule.time_over ? <Badge tone="red" className="ml-1">time over</Badge> : null}</span> : '—') },
          { key: 'closed_at', label: 'Closed', render: (r) => (r.closed_at ? dateTime(r.closed_at) : <Badge tone="green">open</Badge>) },
          { key: 'opening_float', label: 'Float', align: 'right', render: (r) => cedis(r.opening_float) },
          { key: 'counted_cash', label: 'Counted', align: 'right', render: (r) => (r.counted_cash !== null ? cedis(r.counted_cash) : '—') },
          { key: 'over_short', label: 'Over / short', render: (r) => <>
            <OverShort v={r.over_short} />
            {r.signoff_required && !r.signed_off_at && <Badge tone="red" className="ml-1">needs sign-off</Badge>}
          </> },
        ]} />
      <Pager meta={list.meta} onPage={setPage} />
      <ShiftDetail id={detail} perms={perms} onClose={() => setDetail(null)} onChanged={() => list.reload()} />
    </>
  );
}

function ShiftDetail({ id, perms, onClose, onChanged }) {
  const d = useApi(() => (id ? api.get(`/v1/shifts/${id}`) : Promise.resolve({ data: null })), [id]);
  const [signoff, setSignoff] = useState(false);
  const [note, setNote] = useState('');
  const s = d.data;
  const f = (s && s.figures) || {};
  const line = (label, v, strong) => (
    <div className={`flex justify-between py-0.5 ${strong ? 'border-t border-gray-200 pt-1 font-bold' : ''}`}><span>{label}</span><span>{v === undefined || v === null ? '—' : cedis(v)}</span></div>
  );
  return (
    <>
      <Modal open={Boolean(id)} wide title={s ? `Shift #${s.id} · ${s.status === 'open' ? 'X report (still open)' : 'Z report'}` : 'Shift'}
        subtitle={s ? `${s.location} · ${s.user.name} · ${dateTime(s.opened_at)}${s.closed_at ? ` → ${dateTime(s.closed_at)}` : ''}` : ''} onClose={onClose}
        footer={s && <>
          <Button variant="outline" onClick={() => window.print()}>Print</Button>
          {s.signoff_required && !s.signed_off_at && perms.includes('shift.signoff') && <Button onClick={() => setSignoff(true)}>Sign off</Button>}
        </>}>
        {d.error && <Alert>{d.error}</Alert>}
        {s && (
          <div className="space-y-4">
            <dl className="grid grid-cols-2 gap-3 sm:grid-cols-4">
              <KV label="Sales">{f.sales_count ?? 0}</KV>
              <KV label="Refunds / voids">{`${f.refund_count ?? 0} / ${f.void_count ?? 0}`}</KV>
              <KV label="Takings">{cedis(f.takings || 0)}</KV>
              <KV label="Discounts given">{cedis(f.discounts || 0)}</KV>
            </dl>
            <div className="grid gap-4 sm:grid-cols-2">
              <div className="rounded-lg bg-gray-50 p-3 text-sm">
                <p className="mb-1 font-semibold">Cash drawer</p>
                {line('Opening float', f.opening_float ?? s.opening_float)}
                {line('+ Cash sales', f.cash_sales)}
                {line('+ Cash in', f.cash_in)}
                {line('+ Debt collected in cash', f.debt_collected_cash)}
                {line('− Cash refunds', f.cash_refunds)}
                {line('− Payouts', f.cash_payouts)}
                {line('− Cash drops', f.cash_drops)}
                {s.expected_cash !== null && line('Expected in drawer', s.expected_cash, true)}
                {s.counted_cash !== null && line('Counted', s.counted_cash)}
                {s.over_short !== null && <div className="mt-1 flex justify-between"><span>Over / short</span><OverShort v={s.over_short} /></div>}
                {s.status === 'open' && s.expected_cash === null && <p className="mt-1 text-xs text-gray-500">Expected cash stays hidden until the cashier counts (blind close).</p>}
              </div>
              <div className="rounded-lg bg-gray-50 p-3 text-sm">
                <p className="mb-1 font-semibold">Takings by payment</p>
                {Object.entries(f.by_method || {}).map(([m, v]) => <div key={m} className="flex justify-between py-0.5"><span>{METHOD[m] || m}</span><span>{cedis(v)}</span></div>)}
                {!Object.keys(f.by_method || {}).length && <p className="text-gray-500">No payments yet.</p>}
                {f.no_sale_count > 0 && <p className="mt-2 text-xs text-accent-700">Drawer opened without a sale {f.no_sale_count} time(s).</p>}
              </div>
            </div>
            {s.movements && s.movements.length > 0 && (
              <Table rows={s.movements} columns={[
                { key: 'type', label: 'Movement', render: (m) => MOVE[m.type] || m.type },
                { key: 'reason', label: 'Reason' },
                { key: 'user', label: 'By' },
                { key: 'approved_by', label: 'Approved by' },
                { key: 'created_at', label: 'Time', render: (m) => dateTime(m.created_at) },
                { key: 'amount', label: 'Amount', align: 'right', render: (m) => cedis(m.amount) },
              ]} />
            )}
            {s.signed_off_by && <Alert tone="green">Signed off by {s.signed_off_by.name} on {dateTime(s.signed_off_at)}.</Alert>}
            {s.notes && <p className="text-sm text-gray-600">Notes: {s.notes}</p>}
          </div>
        )}
      </Modal>
      <FormModal open={signoff} title={`Sign off shift #${id}`} subtitle="Confirm you have checked the over/short with the cashier." onClose={() => setSignoff(false)}
        onSubmit={async () => { await api.post(`/v1/shifts/${id}/signoff`, { note }); toast.ok('Shift signed off'); setSignoff(false); setNote(''); d.reload(); onChanged(); }}
        submitLabel="Sign off">
        {(err) => <Textarea label="What happened?" value={note} onChange={(e) => setNote(e.target.value)} error={err.note} required minLength={3} placeholder="e.g. Customer was given ₵10 extra change; cashier warned" />}
      </FormModal>
    </>
  );
}
