// Audit log: every change in the shop (who, what, before → after, why), hash-chained so any
// tampering is detected by "Verify chain". Also the sign-in security events.
import { useState } from 'react';
import { api } from '../lib/api';
import { usePermission } from '../stores/auth';
import { dateTime } from '../lib/money';
import { Modal, Pager, SearchBox, Table, Tabs, toast, useApi, useDebounced } from '../components/kit';
import { Alert, Badge, Button, Input, PageHeader } from '../components/ui';

const SEV = { critical: 'red', warning: 'gold', info: 'blue' };
const pretty = (v) => (v === null || v === undefined ? '—' : typeof v === 'object' ? JSON.stringify(v) : String(v));

function Diff({ oldV, newV }) {
  const keys = Array.from(new Set([...Object.keys(oldV || {}), ...Object.keys(newV || {})]));
  if (!keys.length) return <p className="text-sm text-gray-500">No field changes recorded.</p>;
  return (
    <table className="min-w-full text-sm">
      <thead className="text-xs uppercase text-gray-500"><tr><th className="py-1 text-left">Field</th><th className="py-1 text-left">Before</th><th className="py-1 text-left">After</th></tr></thead>
      <tbody className="divide-y divide-gray-100">
        {keys.map((k) => {
          const a = pretty(oldV ? oldV[k] : undefined);
          const b = pretty(newV ? newV[k] : undefined);
          return (
            <tr key={k}>
              <td className="py-1.5 pr-3 font-medium text-gray-700">{k}</td>
              <td className="py-1.5 pr-3 text-red-700">{a}</td>
              <td className={`py-1.5 ${a !== b ? 'font-semibold text-brand-700' : ''}`}>{b}</td>
            </tr>
          );
        })}
      </tbody>
    </table>
  );
}

function Logs() {
  const canExport = usePermission('auditlog.view');
  const [q, setQ] = useState('');
  const dq = useDebounced(q);
  const [action, setAction] = useState('');
  const da = useDebounced(action);
  const [from, setFrom] = useState('');
  const [to, setTo] = useState('');
  const [page, setPage] = useState(1);
  const [open, setOpen] = useState(null);
  const [verify, setVerify] = useState(null);
  const [verifying, setVerifying] = useState(false);
  const [exporting, setExporting] = useState(false);
  const params = { q: dq || undefined, action: da || undefined, from: from || undefined, to: to || undefined };
  const list = useApi(() => api.get('/v1/audit-logs', { ...params, page, per_page: 50 }), [dq, da, from, to, page]);
  const runVerify = async () => {
    setVerifying(true);
    try { const r = await api.get('/v1/audit-logs/verify'); setVerify(r.data); } catch (e) { toast.error(e.message); } finally { setVerifying(false); }
  };
  const exportCsv = async () => {
    setExporting(true);
    try { await api.download('/v1/audit-logs/export', params, { fallbackName: 'audit-log.csv' }); } catch (e) { toast.error(e.message); } finally { setExporting(false); }
  };
  return (
    <>
      {verify && (
        <Alert tone={verify.ok ? 'green' : 'red'} className="mb-3">
          {verify.ok ? `Chain intact — ${verify.checked} entries verified ${dateTime(verify.verified_at)}.` : `Chain BROKEN at entry #${verify.broken_at} (${verify.reason}). The platform security team has been alerted.`}
        </Alert>
      )}
      <div className="mb-3 flex flex-wrap items-end gap-2">
        <SearchBox className="w-64" value={q} onChange={(v) => { setQ(v); setPage(1); }} placeholder="Search reason, record, request id" />
        <Input className="w-48" value={action} onChange={(e) => { setAction(e.target.value); setPage(1); }} placeholder="Action, e.g. sale." aria-label="Action" />
        <Input type="date" value={from} onChange={(e) => { setFrom(e.target.value); setPage(1); }} aria-label="From" />
        <Input type="date" value={to} onChange={(e) => { setTo(e.target.value); setPage(1); }} aria-label="To" />
        <div className="flex-1" />
        <Button variant="outline" loading={verifying} onClick={runVerify}>Verify chain</Button>
        {canExport && <Button variant="outline" loading={exporting} onClick={exportCsv}>Export CSV</Button>}
      </div>
      <Table loading={list.loading} error={list.error} rows={list.data} onRowClick={setOpen} empty="No entries."
        columns={[
          { key: 'seq', label: '#', align: 'right' },
          { key: 'created_at', label: 'When', render: (r) => dateTime(r.created_at) },
          { key: 'actor', label: 'Who', render: (r) => <>{r.actor}{r.impersonated && <Badge tone="red" className="ml-1">support</Badge>}</> },
          { key: 'action', label: 'Action', render: (r) => <span className="font-mono text-xs">{r.action}</span> },
          { key: 'entity', label: 'Record', render: (r) => (r.entity_type ? `${r.entity_type} #${r.entity_id ?? ''}` : '—') },
          { key: 'reason', label: 'Reason', render: (r) => <span className="block max-w-xs truncate">{r.reason || '—'}</span> },
        ]} />
      <Pager meta={list.meta} onPage={setPage} />
      <Modal open={Boolean(open)} wide title={open ? open.action : ''} subtitle={open ? `${open.actor} · ${dateTime(open.created_at)} · entry #${open.seq}` : ''} onClose={() => setOpen(null)}>
        {open && (
          <div className="space-y-4">
            <div className="flex flex-wrap gap-2 text-xs text-gray-600">
              {open.entity_type && <Badge>{open.entity_type} #{open.entity_id}</Badge>}
              {open.ip && <Badge>IP {open.ip}</Badge>}
              {open.request_id && <Badge>request {open.request_id}</Badge>}
              <Badge tone="green">hash {open.hash}</Badge>
            </div>
            {open.reason && <Alert tone="blue">Reason: {open.reason}</Alert>}
            <Diff oldV={open.old_values} newV={open.new_values} />
          </div>
        )}
      </Modal>
    </>
  );
}

function SecurityEvents() {
  const [page, setPage] = useState(1);
  const list = useApi(() => api.get('/v1/security-events', { page, per_page: 50 }), [page]);
  return (
    <>
      <Table loading={list.loading} error={list.error} rows={list.data} empty="No security events."
        columns={[
          { key: 'created_at', label: 'When', render: (r) => dateTime(r.created_at) },
          { key: 'severity', label: '', render: (r) => <Badge tone={SEV[r.severity]}>{r.severity}</Badge> },
          { key: 'event_type', label: 'Event', render: (r) => r.event_type.replace(/_/g, ' ') },
          { key: 'user', label: 'User' },
          { key: 'device', label: 'Device' },
          { key: 'ip', label: 'IP' },
          { key: 'details', label: 'Details', render: (r) => <span className="block max-w-sm truncate text-xs text-gray-600">{r.details ? JSON.stringify(r.details) : '—'}</span> },
        ]} />
      <Pager meta={list.meta} onPage={setPage} />
    </>
  );
}

export default function AuditLog() {
  const [tab, setTab] = useState('log');
  return (
    <>
      <PageHeader title="Audit log" subtitle="Tamper-evident record of every change, with before and after values" />
      <Tabs tabs={[{ value: 'log', label: 'Changes' }, { value: 'security', label: 'Security events' }]} value={tab} onChange={setTab} />
      {tab === 'log' ? <Logs /> : <SecurityEvents />}
    </>
  );
}
