import { useMemo, useState } from 'react';
import { api } from '../../lib/api';
import { dateTime } from '../../lib/money';
import { Badge, PageHeader } from '../../components/ui';
import { Modal, Pager, Table, Tabs, useApi } from '../../components/kit';

function AuditTab() {
  const [chain, setChain] = useState('platform');
  const [action, setAction] = useState('');
  const [page, setPage] = useState(1);
  const [row, setRow] = useState(null);
  const params = useMemo(() => ({ chain, action: action || undefined, page, per_page: 50 }), [chain, action, page]);
  const list = useApi(() => api.get('/v1/admin/audit-logs', params), [params]);
  return (
    <>
      <div className="mb-3 flex flex-wrap gap-2">
        <select className="h-10 rounded-lg border border-gray-300 bg-white px-3 text-sm" value={chain} onChange={(e) => { setChain(e.target.value); setPage(1); }}>
          <option value="platform">Platform actions</option>
          <option value="shop">Shop actions</option>
          <option value="all">Everything</option>
        </select>
        <input className="h-10 rounded-lg border border-gray-300 bg-white px-3 text-sm" placeholder="Action, e.g. shop.suspend" value={action} onChange={(e) => { setAction(e.target.value); setPage(1); }} />
      </div>
      <Table loading={list.loading} error={list.error} rows={list.data} onRowClick={setRow} empty="No audit entries."
        columns={[
          { key: 'created_at', label: 'When', render: (a) => dateTime(a.created_at) },
          { key: 'actor', label: 'Who', render: (a) => <span>{a.actor || a.actor_type}{a.impersonated_by ? <Badge tone="red" className="ml-1">support</Badge> : null}</span> },
          { key: 'shop', label: 'Shop', render: (a) => a.shop || '—' },
          { key: 'action', label: 'Action', render: (a) => <span className="font-mono text-xs">{a.action}</span> },
          { key: 'entity', label: 'Entity', render: (a) => `${a.entity_type || ''} ${a.entity_id || ''}` },
          { key: 'reason', label: 'Reason' },
          { key: 'ip', label: 'IP' },
        ]} />
      <Pager meta={list.meta} onPage={setPage} />
      {row && (
        <Modal open onClose={() => setRow(null)} wide title={row.action} subtitle={`${dateTime(row.created_at)} · ${row.actor || row.actor_type}`}>
          <div className="grid gap-4 sm:grid-cols-2">
            <div><p className="mb-1 text-xs font-bold uppercase text-gray-500">Before</p><pre className="max-h-80 overflow-auto rounded bg-gray-50 p-3 text-xs">{JSON.stringify(row.old, null, 2)}</pre></div>
            <div><p className="mb-1 text-xs font-bold uppercase text-gray-500">After</p><pre className="max-h-80 overflow-auto rounded bg-gray-50 p-3 text-xs">{JSON.stringify(row.new, null, 2)}</pre></div>
          </div>
        </Modal>
      )}
    </>
  );
}

function SecurityTab() {
  const [severity, setSeverity] = useState('');
  const [page, setPage] = useState(1);
  const list = useApi(() => api.get('/v1/admin/security-events', { severity: severity || undefined, page, per_page: 50 }), [severity, page]);
  return (
    <>
      <div className="mb-3">
        <select className="h-10 rounded-lg border border-gray-300 bg-white px-3 text-sm" value={severity} onChange={(e) => { setSeverity(e.target.value); setPage(1); }}>
          <option value="">Any severity</option><option value="info">Info</option><option value="warning">Warning</option><option value="critical">Critical</option>
        </select>
      </div>
      <Table loading={list.loading} error={list.error} rows={list.data} empty="No security events."
        columns={[
          { key: 'created_at', label: 'When', render: (e) => dateTime(e.created_at) },
          { key: 'severity', label: 'Severity', render: (e) => <Badge tone={{ info: 'gray', warning: 'gold', critical: 'red' }[e.severity]}>{e.severity}</Badge> },
          { key: 'type', label: 'Event', render: (e) => e.type.replace(/_/g, ' ') },
          { key: 'shop', label: 'Shop', render: (e) => e.shop || '—' },
          { key: 'user', label: 'User', render: (e) => e.user || e.admin || '—' },
          { key: 'ip', label: 'IP' },
          { key: 'details', label: 'Details', render: (e) => <span className="block max-w-xs truncate font-mono text-xs">{e.details ? JSON.stringify(e.details) : ''}</span> },
        ]} />
      <Pager meta={list.meta} onPage={setPage} />
    </>
  );
}

export default function AdminAudit() {
  const [tab, setTab] = useState('audit');
  return (
    <div>
      <PageHeader title="Audit & security" subtitle="Tamper-evident audit chain and security events across the platform" />
      <Tabs value={tab} onChange={setTab} tabs={[{ value: 'audit', label: 'Audit log' }, { value: 'security', label: 'Security events' }]} />
      {tab === 'audit' ? <AuditTab /> : <SecurityTab />}
    </div>
  );
}
