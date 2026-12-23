// Controls: the owner's/accountant's assurance screen.
//  - Reconciliation: 13 automatic checks (stock ledger, sale integrity, cash, MoMo settlement …),
//    their open exceptions and a workflow to investigate / resolve / ignore them.
//  - Settlement: import a MoMo/card provider statement (CSV) and match it to POS payments.
//  - Fraud alerts: rule hits (excess voids, discounts, after-hours sales …) to review.
//  - Day close: per branch per day checklist, then close; Period lock: freeze finished months.
import { useMemo, useState } from 'react';
import { Link, useSearchParams } from 'react-router-dom';
import { api, ApiError } from '../lib/api';
import { useAuth, usePermission } from '../stores/auth';
import { cedis, dateTime, timeAgo } from '../lib/money';
import { ConfirmModal, FormModal, Modal, Pager, Select, Stat, Table, Tabs, Textarea, toast, useApi } from '../components/kit';
import { Alert, Badge, Button, Card, Input, PageHeader, Spinner, cx } from '../components/ui';
import { withStepUp } from '../components/StepUp';
import Icon from '../components/Icon';

const SEV = { critical: 'red', warning: 'gold', info: 'blue' };
const EX_STATUS = { open: 'red', investigating: 'gold', resolved: 'green', ignored: 'gray' };
const today = () => new Date().toISOString().slice(0, 10);
const label = (s) => (s || '').replace(/_/g, ' ');
const showVal = (v) => (v === null || v === undefined ? '—' : String(v));

/* ------------------------------------------------------------------ reconciliation */

function ReconSummary({ onPickType }) {
  const canRun = usePermission('recon.run');
  const s = useApi(() => api.get('/v1/reconciliation/summary'), []);
  const [running, setRunning] = useState('');
  const run = async (type) => {
    setRunning(type || 'all');
    try {
      const r = await api.post('/v1/reconciliation/run', type ? { type } : {});
      const found = r.data.reduce((n, x) => n + (x.exceptions || 0), 0);
      toast.ok(found ? `Checks finished — ${found} exception(s) found` : 'Checks finished — all clear');
      s.reload();
    } catch (e) { toast.error(e.message); } finally { setRunning(''); }
  };
  if (s.loading && !s.data) return <div className="grid h-40 place-items-center text-brand"><Spinner className="h-7 w-7" /></div>;
  if (s.error) return <Alert>{s.error}</Alert>;
  const d = s.data;
  return (
    <>
      <div className="mb-4 grid gap-3 sm:grid-cols-2 xl:grid-cols-5">
        <Stat label="Open exceptions" value={d.open_total} tone={d.open_total ? 'red' : undefined} />
        <Stat label="Critical" value={d.critical_total} tone={d.critical_total ? 'red' : undefined} />
        <Stat label="Older than 7 days" value={d.ageing.over_7_days} tone={d.ageing.over_7_days ? 'gold' : undefined} sub={`${d.ageing.days_1_7} between 1–7 days`} />
        <Stat label="Fraud alerts open" value={d.fraud_open} tone={d.fraud_open ? 'gold' : undefined} />
        <div className="flex items-center justify-center rounded-xl bg-white p-4 shadow-card">
          {canRun && <Button loading={running === 'all'} onClick={() => run(null)}><Icon name="refresh" className="h-4 w-4" /> Run all checks now</Button>}
        </div>
      </div>
      <div className="grid gap-3 md:grid-cols-2 xl:grid-cols-3">
        {d.types.map((t) => {
          const lr = t.last_run;
          const bad = t.open > 0;
          return (
            <Card key={t.type} className={cx('p-4', bad && 'ring-1 ring-red-200')}>
              <div className="flex items-start justify-between gap-2">
                <div>
                  <p className="text-xs font-semibold uppercase text-gray-400">Check {t.number} · {t.schedule}</p>
                  <p className="font-semibold text-gray-900">{t.label}</p>
                </div>
                {bad ? <Badge tone={t.critical ? 'red' : 'gold'}>{t.open} open</Badge> : <Badge tone="green">Clear</Badge>}
              </div>
              <p className="mt-2 text-xs text-gray-500">
                {lr ? `Last run ${timeAgo(lr.finished_at)} · ${lr.checked} checked · ${lr.exceptions} found` : 'Not run yet'}
              </p>
              <div className="mt-3 flex gap-2">
                {bad && <Button size="sm" variant="outline" onClick={() => onPickType(t.type)}>See exceptions</Button>}
                {canRun && t.type !== 'subscription_payments' && <Button size="sm" variant="ghost" loading={running === t.type} onClick={() => run(t.type)}>Run now</Button>}
              </div>
            </Card>
          );
        })}
      </div>
      {d.by_location && d.by_location.length > 0 && (
        <div className="mt-5">
          <h3 className="mb-2 text-sm font-bold text-gray-700">Open exceptions by location</h3>
          <Table rows={d.by_location} rowKey="location_id" columns={[{ key: 'location', label: 'Location', render: (r) => r.location || 'Shop-wide' }, { key: 'open', label: 'Open', align: 'right' }]} />
        </div>
      )}
    </>
  );
}

function ExceptionDetail({ ex, onClose, onChanged }) {
  const canResolve = usePermission('recon.resolve');
  const [status, setStatus] = useState('');
  const [note, setNote] = useState('');
  if (!ex) return null;
  const submit = async () => {
    await api.post(`/v1/reconciliation/exceptions/${ex.id}/status`, { status, note: note || null });
    toast.ok(`Marked ${status}`); setStatus(''); setNote(''); onChanged(); onClose();
  };
  return (
    <Modal open wide title={ex.type_label} subtitle={`${ex.location || 'Shop-wide'} · first seen ${dateTime(ex.first_seen_at)} (${ex.age_days} days)`} onClose={onClose}>
      <div className="space-y-4">
        <div className="grid gap-3 sm:grid-cols-3">
          <Stat label="Expected" value={<span className="text-lg">{showVal(ex.expected)}</span>} />
          <Stat label="Actual" value={<span className="text-lg">{showVal(ex.actual)}</span>} />
          <Stat label="Difference" value={<span className="text-lg">{showVal(ex.difference)}</span>} tone="red" />
        </div>
        <div className="flex flex-wrap gap-2">
          <Badge tone={SEV[ex.severity]}>{ex.severity}</Badge><Badge tone={EX_STATUS[ex.status]}>{ex.status}</Badge>
          {ex.entity_type && <Badge>{label(ex.entity_type)} #{ex.entity_id}</Badge>}
          {ex.link && <Link to={ex.link} className="text-sm font-semibold text-brand underline">Open the record</Link>}
        </div>
        {ex.details && (
          <dl className="grid gap-2 rounded-lg bg-gray-50 p-3 text-sm sm:grid-cols-2">
            {Object.entries(ex.details).map(([k, v]) => (
              <div key={k}><dt className="text-xs uppercase text-gray-500">{label(k)}</dt><dd className="break-words">{typeof v === 'object' ? JSON.stringify(v) : String(v)}</dd></div>
            ))}
          </dl>
        )}
        {ex.resolution_note && <Alert tone="green">{ex.resolved_by}: {ex.resolution_note}</Alert>}
        {canResolve && (
          <div className="space-y-3 border-t border-gray-100 pt-4">
            <div className="flex flex-wrap gap-2">
              {['investigating', 'resolved', 'ignored', 'open'].filter((s) => s !== ex.status).map((s) => (
                <Button key={s} size="sm" variant={status === s ? 'primary' : 'outline'} onClick={() => setStatus(s)}>{s === 'open' ? 'Reopen' : `Mark ${s}`}</Button>
              ))}
            </div>
            {status && (
              <>
                <Textarea label={['resolved', 'ignored'].includes(status) ? 'What was done / why (required)' : 'Note'} rows={3} value={note} onChange={(e) => setNote(e.target.value)} />
                <div className="flex justify-end"><Button disabled={['resolved', 'ignored'].includes(status) && note.trim().length < 3} onClick={() => submit().catch((e) => toast.error(e.message))}>Save</Button></div>
              </>
            )}
          </div>
        )}
      </div>
    </Modal>
  );
}

function ExceptionsTab({ type, setType }) {
  const me = useAuth((s) => s.me);
  const [status, setStatus] = useState('active');
  const [sev, setSev] = useState('');
  const [loc, setLoc] = useState('');
  const [page, setPage] = useState(1);
  const [open, setOpen] = useState(null);
  const sum = useApi(() => api.get('/v1/reconciliation/summary'), []);
  const list = useApi(() => api.get('/v1/reconciliation/exceptions', { status, type: type || undefined, severity: sev || undefined, location_id: loc || undefined, page, per_page: 25 }), [status, type, sev, loc, page]);
  return (
    <>
      <div className="mb-3 grid gap-2 md:grid-cols-4">
        <Select value={type} onChange={(e) => { setType(e.target.value); setPage(1); }} aria-label="Check">
          <option value="">All checks</option>
          {((sum.data && sum.data.types) || []).map((t) => <option key={t.type} value={t.type}>{t.number}. {t.label}</option>)}
        </Select>
        <Select value={status} onChange={(e) => { setStatus(e.target.value); setPage(1); }} aria-label="Status">
          <option value="active">Open & investigating</option><option value="">All</option>
          {Object.keys(EX_STATUS).map((s) => <option key={s} value={s}>{s}</option>)}
        </Select>
        <Select value={sev} onChange={(e) => { setSev(e.target.value); setPage(1); }} aria-label="Severity">
          <option value="">Any severity</option>{Object.keys(SEV).map((s) => <option key={s} value={s}>{s}</option>)}
        </Select>
        <Select value={loc} onChange={(e) => { setLoc(e.target.value); setPage(1); }} aria-label="Location">
          <option value="">All locations</option>{((me && me.locations) || []).map((l) => <option key={l.id} value={l.id}>{l.name}</option>)}
        </Select>
      </div>
      <Table loading={list.loading} error={list.error} rows={list.data} onRowClick={setOpen} empty="No exceptions. Everything reconciles."
        columns={[
          { key: 'severity', label: '', render: (r) => <Badge tone={SEV[r.severity]}>{r.severity}</Badge> },
          { key: 'type_label', label: 'Check' },
          { key: 'location', label: 'Location', render: (r) => r.location || 'Shop-wide' },
          { key: 'entity', label: 'Record', render: (r) => (r.entity_type ? `${label(r.entity_type)} #${r.entity_id}` : '—') },
          { key: 'expected', label: 'Expected', align: 'right', render: (r) => showVal(r.expected) },
          { key: 'actual', label: 'Actual', align: 'right', render: (r) => showVal(r.actual) },
          { key: 'difference', label: 'Diff', align: 'right', render: (r) => <span className="text-red-600">{showVal(r.difference)}</span> },
          { key: 'age_days', label: 'Age', align: 'right', render: (r) => `${r.age_days} d` },
          { key: 'status', label: 'Status', render: (r) => <Badge tone={EX_STATUS[r.status]}>{r.status}</Badge> },
        ]} />
      <Pager meta={list.meta} onPage={setPage} />
      <ExceptionDetail ex={open} onClose={() => setOpen(null)} onChanged={list.reload} />
    </>
  );
}

/* ------------------------------------------------------------------ settlement */

function parseHeader(text) {
  const first = (text.split(/\r?\n/).find((l) => l.trim()) || '').replace(/^\uFEFF/, '');
  const delim = [',', ';', '\t', '|'].map((d) => [d, first.split(d).length]).sort((a, b) => b[1] - a[1])[0][0];
  return first.split(delim).map((h) => h.trim().replace(/^"|"$/g, ''));
}
const guess = (cols, words) => cols.find((c) => words.some((w) => c.toLowerCase().includes(w))) || '';

function ImportStatement({ open, onClose, onDone }) {
  const [f, setF] = useState({ provider: 'mtn', period_from: today(), period_to: today() });
  const [csv, setCsv] = useState('');
  const [cols, setCols] = useState([]);
  const [map, setMap] = useState({ reference: '', amount: '', date: '', phone: '' });
  const readFile = async (file) => {
    if (!file) return;
    if (file.size > 5 * 1024 * 1024) { toast.error('The statement must be under 5 MB.'); return; }
    const text = await file.text();
    setCsv(text);
    const c = parseHeader(text);
    setCols(c);
    setMap({
      reference: guess(c, ['transaction id', 'txn', 'reference', 'ref', 'id']), amount: guess(c, ['amount', 'value']),
      date: guess(c, ['date', 'time']), phone: guess(c, ['phone', 'msisdn', 'from', 'payer']),
    });
  };
  const submit = async () => {
    const r = await api.post('/v1/settlements/statements', { ...f, csv, mapping: Object.fromEntries(Object.entries(map).filter(([, v]) => v)) });
    toast.ok(`Imported ${r.data.line_count} lines — ${r.data.matched_count} matched`);
    setCsv(''); setCols([]); onClose(); onDone(r.data.id);
  };
  return (
    <FormModal open={open} wide title="Import a provider statement" subtitle="Download the CSV from your MoMo merchant portal or card acquirer, then match it to POS payments." onClose={onClose} onSubmit={submit} submitLabel="Import & match">
      {(err) => (
        <div className="space-y-4">
          <div className="grid gap-3 sm:grid-cols-3">
            <Select label="Provider" value={f.provider} onChange={(e) => setF({ ...f, provider: e.target.value })} error={err.provider}>
              <option value="mtn">MTN MoMo</option><option value="telecel">Telecel Cash</option><option value="at">AT Money</option>
              <option value="card">Card acquirer</option><option value="paystack">Paystack</option><option value="hubtel">Hubtel</option><option value="other">Other</option>
            </Select>
            <Input label="Statement from" type="date" value={f.period_from} onChange={(e) => setF({ ...f, period_from: e.target.value })} error={err.period_from} />
            <Input label="Statement to" type="date" value={f.period_to} onChange={(e) => setF({ ...f, period_to: e.target.value })} error={err.period_to} />
          </div>
          <label className="block rounded-lg border-2 border-dashed border-gray-300 p-5 text-center text-sm text-gray-600 hover:bg-gray-50">
            {csv ? `${csv.split(/\r?\n/).filter(Boolean).length - 1} lines loaded — choose another file to replace` : 'Choose the CSV statement file'}
            <input type="file" accept=".csv,text/csv,text/plain" className="hidden" onChange={(e) => readFile(e.target.files[0])} />
          </label>
          {err.csv && <Alert>{err.csv}</Alert>}
          {cols.length > 0 && (
            <div className="grid gap-3 sm:grid-cols-4">
              {[['reference', 'Transaction ID column'], ['amount', 'Amount column'], ['date', 'Date column'], ['phone', 'Payer phone (optional)']].map(([k, l]) => (
                <Select key={k} label={l} value={map[k]} onChange={(e) => setMap({ ...map, [k]: e.target.value })}>
                  <option value="">—</option>{cols.map((c) => <option key={c} value={c}>{c}</option>)}
                </Select>
              ))}
            </div>
          )}
        </div>
      )}
    </FormModal>
  );
}

const LINE_TONE = { matched: 'green', amount_mismatch: 'red', missing_in_pos: 'red', duplicate: 'gold', ignored: 'gray' };

function StatementDetail({ id, onClose }) {
  const canResolve = usePermission('recon.resolve');
  const d = useApi(() => (id ? api.get(`/v1/settlements/statements/${id}`) : Promise.resolve({ data: null })), [id]);
  const [line, setLine] = useState(null);
  const [mode, setMode] = useState('');
  const [saleNo, setSaleNo] = useState('');
  const [note, setNote] = useState('');
  const s = d.data;
  const save = async () => {
    if (mode === 'match') await api.post(`/v1/settlements/lines/${line.id}/match`, { sale_no: saleNo, note: note || null });
    else await api.post(`/v1/settlements/lines/${line.id}/ignore`, { note });
    toast.ok(mode === 'match' ? 'Matched' : 'Line ignored'); setLine(null); setSaleNo(''); setNote(''); d.reload();
  };
  return (
    <>
      <Modal open={Boolean(id)} wide title={s ? `${label(s.provider).toUpperCase()} statement ${s.period_from} → ${s.period_to}` : 'Statement'} subtitle={s ? `${s.line_count} lines · ${s.matched_count} matched · total ${cedis(s.statement_total)}` : ''} onClose={onClose}>
        {s && (
          <>
            <div className="mb-3 flex flex-wrap gap-2">{Object.entries(s.counts || {}).map(([k, n]) => <Badge key={k} tone={LINE_TONE[k] || 'gray'}>{label(k)}: {n}</Badge>)}</div>
            <Table rows={s.lines}
              columns={[
                { key: 'txn_reference', label: 'Provider ref', render: (r) => <span className="font-mono text-xs">{r.txn_reference}</span> },
                { key: 'txn_at', label: 'When', render: (r) => dateTime(r.txn_at) },
                { key: 'amount', label: 'Statement', align: 'right', render: (r) => cedis(r.amount) },
                { key: 'pos_amount', label: 'POS', align: 'right', render: (r) => (r.pos_amount != null ? cedis(r.pos_amount) : '—') },
                { key: 'sale_no', label: 'Receipt' },
                { key: 'match_status', label: 'Result', render: (r) => <Badge tone={LINE_TONE[r.match_status] || 'gray'}>{label(r.match_status)}{r.matched_manually ? ' (manual)' : ''}</Badge> },
                { key: 'a', label: '', render: (r) => canResolve && r.match_status !== 'matched' && r.match_status !== 'ignored' && (
                  <span className="flex gap-1">
                    <Button size="sm" variant="outline" onClick={() => { setLine(r); setMode('match'); }}>Match</Button>
                    <Button size="sm" variant="ghost" onClick={() => { setLine(r); setMode('ignore'); }}>Ignore</Button>
                  </span>
                ) },
              ]} />
          </>
        )}
      </Modal>
      <FormModal open={Boolean(line)} title={mode === 'match' ? 'Match to a POS receipt' : 'Ignore this line'} subtitle={line ? `${line.txn_reference} · ${cedis(line.amount)}` : ''} onClose={() => setLine(null)} onSubmit={save} submitLabel={mode === 'match' ? 'Match' : 'Ignore'}>
        {(err) => (
          <div className="space-y-3">
            {mode === 'match' && <Input label="Receipt number" value={saleNo} onChange={(e) => setSaleNo(e.target.value.toUpperCase())} placeholder={`${(useAuth.getState().me?.shop?.sku_prefix) || 'SKU'}-000123`} error={err.sale_no} required />}
            <Textarea label={mode === 'match' ? 'Note' : 'Why ignore it? (required)'} rows={2} value={note} onChange={(e) => setNote(e.target.value)} error={err.note} required={mode !== 'match'} />
          </div>
        )}
      </FormModal>
    </>
  );
}

function SettlementTab() {
  const canImport = usePermission('recon.resolve');
  const [page, setPage] = useState(1);
  const [imp, setImp] = useState(false);
  const [openId, setOpenId] = useState(null);
  const list = useApi(() => api.get('/v1/settlements/statements', { page }), [page]);
  return (
    <>
      <div className="mb-3 flex justify-end">{canImport && <Button onClick={() => setImp(true)}><Icon name="plus" className="h-4 w-4" /> Import statement</Button>}</div>
      <Table loading={list.loading} error={list.error} rows={list.data} onRowClick={(r) => setOpenId(r.id)} empty="No statements imported yet."
        columns={[
          { key: 'provider', label: 'Provider', render: (r) => label(r.provider).toUpperCase() },
          { key: 'period', label: 'Period', render: (r) => `${r.period_from} → ${r.period_to}` },
          { key: 'file_name', label: 'File' },
          { key: 'line_count', label: 'Lines', align: 'right' },
          { key: 'matched_count', label: 'Matched', align: 'right' },
          { key: 'problem_count', label: 'Problems', align: 'right', render: (r) => (r.problem_count ? <span className="font-semibold text-red-600">{r.problem_count}</span> : 0) },
          { key: 'imported_by', label: 'Imported by' },
          { key: 'created_at', label: 'When', render: (r) => dateTime(r.created_at) },
        ]} />
      <Pager meta={list.meta} onPage={setPage} />
      <ImportStatement open={imp} onClose={() => setImp(false)} onDone={(id) => { list.reload(); setOpenId(id); }} />
      <StatementDetail id={openId} onClose={() => setOpenId(null)} />
    </>
  );
}

/* ------------------------------------------------------------------ fraud */

function FraudTab() {
  const me = useAuth((s) => s.me);
  const [status, setStatus] = useState('active');
  const [sev, setSev] = useState('');
  const [page, setPage] = useState(1);
  const [review, setReview] = useState(null);
  const [decision, setDecision] = useState('reviewed');
  const [note, setNote] = useState('');
  const list = useApi(() => api.get('/v1/fraud-alerts', { status, severity: sev || undefined, page, per_page: 25 }), [status, sev, page]);
  const byRule = (list.meta && list.meta.by_rule) || [];
  const save = async () => {
    await api.post(`/v1/fraud-alerts/${review.id}/review`, { status: decision, note });
    toast.ok('Alert updated'); setReview(null); setNote(''); list.reload();
  };
  return (
    <>
      {byRule.length > 0 && <div className="mb-3 flex flex-wrap gap-2">{byRule.map((r) => <Badge key={r.rule_key} tone="gold">{r.rule}: {r.open}</Badge>)}</div>}
      <div className="mb-3 flex flex-wrap gap-2">
        <Select value={status} onChange={(e) => { setStatus(e.target.value); setPage(1); }} aria-label="Status" className="w-48">
          <option value="active">Open & escalated</option><option value="">All</option>
          <option value="open">open</option><option value="reviewed">reviewed</option><option value="dismissed">dismissed</option><option value="escalated">escalated</option>
        </Select>
        <Select value={sev} onChange={(e) => { setSev(e.target.value); setPage(1); }} aria-label="Severity" className="w-40">
          <option value="">Any severity</option>{Object.keys(SEV).map((s) => <option key={s} value={s}>{s}</option>)}
        </Select>
      </div>
      <Table loading={list.loading} error={list.error} rows={list.data} empty="No fraud alerts. The rules scan every 15 minutes."
        onRowClick={(r) => { if (r.user_id !== (me && me.user.id)) { setReview(r); setDecision('reviewed'); setNote(''); } else toast.error('An alert about you must be reviewed by someone else.'); }}
        columns={[
          { key: 'severity', label: '', render: (r) => <Badge tone={SEV[r.severity]}>{r.severity}</Badge> },
          { key: 'rule', label: 'Rule' },
          { key: 'user', label: 'Staff' },
          { key: 'location', label: 'Location' },
          { key: 'details', label: 'Details', render: (r) => <span className="block max-w-xs truncate text-xs text-gray-600">{r.details ? Object.entries(r.details).map(([k, v]) => `${label(k)}: ${typeof v === 'object' ? JSON.stringify(v) : v}`).join(' · ') : '—'}</span> },
          { key: 'created_at', label: 'When', render: (r) => dateTime(r.created_at) },
          { key: 'status', label: 'Status', render: (r) => <Badge tone={r.status === 'open' ? 'red' : r.status === 'escalated' ? 'gold' : 'gray'}>{r.status}</Badge> },
        ]} />
      <Pager meta={list.meta} onPage={setPage} />
      <FormModal open={Boolean(review)} title={review ? review.rule : ''} subtitle={review ? `${review.user || 'Unknown'} · ${review.location || ''} · ${dateTime(review.created_at)}` : ''} onClose={() => setReview(null)} onSubmit={save} submitLabel="Save review">
        {(err) => review && (
          <div className="space-y-3">
            {review.link && <Link to={review.link} className="text-sm font-semibold text-brand underline">Open the related record</Link>}
            <Select label="Decision" value={decision} onChange={(e) => setDecision(e.target.value)} error={err.status}>
              <option value="reviewed">Reviewed — explained, no action</option>
              <option value="dismissed">Dismissed — false alarm</option>
              <option value="escalated">Escalate to the owner</option>
            </Select>
            <Textarea label="What did you find?" rows={3} value={note} onChange={(e) => setNote(e.target.value)} error={err.note} required />
          </div>
        )}
      </FormModal>
    </>
  );
}

/* ------------------------------------------------------------------ day close */

const CHECK_TONE = { pass: 'green', warn: 'gold', fail: 'red' };

function DayCloseTab() {
  const me = useAuth((s) => s.me);
  const canClose = usePermission('day.close');
  const canLock = usePermission('period.lock');
  const branches = ((me && me.locations) || []);
  const [loc, setLoc] = useState('');
  const [date, setDate] = useState(today());
  const [check, setCheck] = useState(null);
  const [checking, setChecking] = useState(false);
  const [notes, setNotes] = useState('');
  const [ack, setAck] = useState(false);
  const [reopen, setReopen] = useState(null);
  const [page, setPage] = useState(1);
  const list = useApi(() => api.get('/v1/day-closures', { location_id: loc || undefined, page }), [loc, page]);
  const locId = loc || (branches[0] && branches[0].id);
  const runCheck = async (l = locId, dt = date) => {
    setChecking(true); setCheck(null); setAck(false);
    try { const r = await api.post('/v1/day-closures/check', { location_id: Number(l), business_date: dt }); setCheck(r.data); } catch (e) { toast.error(e.message); } finally { setChecking(false); }
  };
  const close = async () => {
    try {
      await api.post('/v1/day-closures/close', { location_id: Number(locId), business_date: date, notes: notes || null, acknowledge: ack });
      toast.ok('Day closed'); setCheck(null); setNotes(''); list.reload();
    } catch (e) {
      if (e instanceof ApiError && e.data && e.data.checks) setCheck(e.data);
      toast.error(e.message);
    }
  };
  const unclosed = (list.meta && list.meta.unclosed) || [];
  return (
    <div className="grid gap-5 xl:grid-cols-5">
      <div className="space-y-4 xl:col-span-2">
        {canClose && (
          <Card className="space-y-3 p-4">
            <h3 className="font-semibold text-gray-900">Close a day</h3>
            <div className="grid gap-2 sm:grid-cols-2">
              <Select label="Location" value={loc} onChange={(e) => { setLoc(e.target.value); setCheck(null); }}>
                {branches.map((l) => <option key={l.id} value={l.id}>{l.name}</option>)}
              </Select>
              <Input label="Business day" type="date" max={today()} value={date} onChange={(e) => { setDate(e.target.value); setCheck(null); }} />
            </div>
            <Button variant="outline" className="w-full" loading={checking} onClick={() => runCheck()}>Run the day-end checklist</Button>
            {check && (
              <div className="space-y-2">
                {check.checks.map((c) => (
                  <div key={c.key} className="flex items-start justify-between gap-2 rounded-lg bg-gray-50 px-3 py-2 text-sm">
                    <div><p className="font-medium">{c.label}</p>{c.detail && <p className="text-xs text-gray-500">{c.detail}</p>}</div>
                    <Badge tone={CHECK_TONE[c.status]}>{c.status}</Badge>
                  </div>
                ))}
                <div className="grid grid-cols-3 gap-2 text-center text-xs">
                  <div className="rounded bg-brand-50 p-2"><p className="text-gray-500">Receipts</p><p className="font-bold">{check.figures.receipts}</p></div>
                  <div className="rounded bg-brand-50 p-2"><p className="text-gray-500">Takings</p><p className="font-bold">{cedis(check.figures.takings)}</p></div>
                  <div className="rounded bg-brand-50 p-2"><p className="text-gray-500">Over / short</p><p className={cx('font-bold', check.figures.over_short < 0 && 'text-red-600')}>{cedis(check.figures.over_short)}</p></div>
                </div>
                {check.blocking > 0 && <Alert>Fix the failed checks before closing (close open shifts, let tills upload).</Alert>}
                {check.blocking === 0 && check.warnings > 0 && (
                  <label className="flex items-start gap-2 rounded-lg bg-accent-50 p-3 text-sm text-accent-700">
                    <input type="checkbox" checked={ack} onChange={(e) => setAck(e.target.checked)} className="mt-0.5" />
                    I have looked at the warnings and want to close anyway.
                  </label>
                )}
                {check.blocking === 0 && (
                  <>
                    <Textarea label="Closing notes" rows={2} value={notes} onChange={(e) => setNotes(e.target.value)} />
                    <Button className="w-full" disabled={check.warnings > 0 && !ack} onClick={close}>Close {date}</Button>
                  </>
                )}
              </div>
            )}
          </Card>
        )}
        <Card className="p-4">
          <h3 className="mb-2 font-semibold text-gray-900">Days not closed yet <span className="text-sm font-normal text-gray-500">(last 14 days)</span></h3>
          {unclosed.length === 0 ? <p className="text-sm text-gray-500">All trading days are closed.</p> : (
            <ul className="max-h-72 divide-y divide-gray-100 overflow-y-auto text-sm">
              {unclosed.map((u) => (
                <li key={`${u.location_id}-${u.business_date}`} className="flex items-center justify-between py-1.5">
                  <span>{u.business_date} · {u.location}</span>
                  {canClose && <Button size="sm" variant="ghost" onClick={() => { setLoc(String(u.location_id)); setDate(u.business_date); runCheck(u.location_id, u.business_date); }}>Check</Button>}
                </li>
              ))}
            </ul>
          )}
        </Card>
      </div>
      <div className="xl:col-span-3">
        <Table loading={list.loading} error={list.error} rows={list.data} empty="No days closed yet."
          columns={[
            { key: 'business_date', label: 'Day' },
            { key: 'location', label: 'Location' },
            { key: 'status', label: 'Status', render: (r) => <Badge tone={r.status === 'closed' ? 'green' : 'gold'}>{r.status}</Badge> },
            { key: 'takings', label: 'Takings', align: 'right', render: (r) => (r.checks && r.checks.figures ? cedis(r.checks.figures.takings) : '—') },
            { key: 'ack', label: 'Warnings', render: (r) => (r.checks && r.checks.acknowledged ? <Badge tone="gold">acknowledged</Badge> : '—') },
            { key: 'closed_by', label: 'Closed by', render: (r) => (r.closed_by ? `${r.closed_by} · ${dateTime(r.closed_at)}` : '—') },
            { key: 'a', label: '', render: (r) => canLock && r.status === 'closed' && <Button size="sm" variant="ghost" onClick={() => setReopen(r)}>Reopen</Button> },
          ]} />
        <Pager meta={list.meta} onPage={setPage} />
      </div>
      <ConfirmModal open={Boolean(reopen)} askReason title="Reopen this day?" message="Corrections can then be made; close it again afterwards." confirmLabel="Reopen" onClose={() => setReopen(null)}
        onConfirm={(reason) => withStepUp(() => api.post(`/v1/day-closures/${reopen.id}/reopen`, { reason })).then(() => { toast.ok('Day reopened'); list.reload(); })} />
    </div>
  );
}

/* ------------------------------------------------------------------ period locks */

function PeriodTab() {
  const canLock = usePermission('period.lock');
  const list = useApi(() => api.get('/v1/period-locks'), []);
  const [lock, setLock] = useState(null);
  const [unlock, setUnlock] = useState(null);
  return (
    <>
      <Alert tone="blue" className="mb-3">A locked month cannot receive new sales, refunds, expenses or stock changes dated inside it. Lock a month after its accounts are done.</Alert>
      <Table loading={list.loading} error={list.error} rows={list.data} rowKey="period"
        columns={[
          { key: 'period', label: 'Month', render: (r) => <span className="font-semibold">{new Date(`${r.period}-01T00:00:00`).toLocaleDateString('en-GB', { month: 'long', year: 'numeric' })}</span> },
          { key: 'status', label: 'Status', render: (r) => (r.status === 'locked' ? <Badge tone="solidGreen">Locked</Badge> : r.is_current ? <Badge tone="blue">Current</Badge> : <Badge>Open</Badge>) },
          { key: 'sales_count', label: 'Receipts', align: 'right' },
          { key: 'takings', label: 'Takings', align: 'right', render: (r) => cedis(r.takings) },
          { key: 'unclosed_days', label: 'Days not closed', align: 'right', render: (r) => (r.unclosed_days ? <span className="text-accent-700">{r.unclosed_days}</span> : 0) },
          { key: 'who', label: 'Locked by', render: (r) => (r.locked_by ? `${r.locked_by} · ${dateTime(r.locked_at)}` : r.unlocked_by ? `Unlocked by ${r.unlocked_by}` : '—') },
          { key: 'a', label: '', render: (r) => canLock && (r.status === 'locked'
            ? <Button size="sm" variant="ghost" onClick={() => setUnlock(r)}>Unlock</Button>
            : !r.is_current && r.sales_count > 0 && <Button size="sm" variant="outline" onClick={() => setLock(r)}>Lock month</Button>) },
        ]} />
      <ConfirmModal open={Boolean(lock)} title={lock ? `Lock ${lock.period}?` : ''} confirmLabel="Lock"
        message={lock && lock.unclosed_days ? `${lock.unclosed_days} branch-days in this month were never closed. Lock anyway?` : 'Nothing dated in this month can be changed afterwards.'}
        onClose={() => setLock(null)} onConfirm={async () => { await api.post('/v1/period-locks', { period: lock.period }); toast.ok(`${lock.period} locked`); list.reload(); }} />
      <ConfirmModal open={Boolean(unlock)} danger askReason title={unlock ? `Unlock ${unlock.period}?` : ''} message="The owner is notified. Lock it again when the correction is done." confirmLabel="Unlock"
        onClose={() => setUnlock(null)} onConfirm={(reason) => withStepUp(() => api.post(`/v1/period-locks/${unlock.period}/unlock`, { reason })).then(() => { toast.ok('Month unlocked'); list.reload(); })} />
    </>
  );
}

export default function Controls() {
  const can = useAuth((s) => s.can);
  const [sp, setSp] = useSearchParams();
  const tabs = useMemo(() => [
    can('recon.view') && { value: 'recon', label: 'Reconciliation' },
    can('recon.view') && { value: 'exceptions', label: 'Exceptions' },
    can('recon.view|report.financial') && { value: 'settlement', label: 'MoMo / card settlement' },
    can('fraud.view') && { value: 'fraud', label: 'Fraud alerts' },
    can('day.close|recon.view') && { value: 'dayclose', label: 'Day close' },
    can('period.lock|report.financial') && { value: 'periods', label: 'Period locks' },
  ].filter(Boolean), [can]);
  const tab = sp.get('tab') || (tabs[0] && tabs[0].value);
  const [type, setType] = useState('');
  const setTab = (t) => setSp({ tab: t });
  if (!tabs.length) return <Alert>You do not have access to controls.</Alert>;
  return (
    <>
      <PageHeader title="Controls" subtitle="Reconciliation, settlement, fraud alerts, day close and period locks" />
      <Tabs tabs={tabs} value={tab} onChange={setTab} />
      {tab === 'recon' && <ReconSummary onPickType={(t) => { setType(t); setTab('exceptions'); }} />}
      {tab === 'exceptions' && <ExceptionsTab type={type} setType={setType} />}
      {tab === 'settlement' && <SettlementTab />}
      {tab === 'fraud' && <FraudTab />}
      {tab === 'dayclose' && <DayCloseTab />}
      {tab === 'periods' && <PeriodTab />}
    </>
  );
}
