// System health: database, disk, cron, outbox (with retry), jobs, maintenance mode and
// the platform-wide "sign out everyone" emergency switch.
import { useState } from 'react';
import { api } from '../../lib/api';
import { dateTime } from '../../lib/money';
import { withStepUp } from '../../components/StepUp';
import { Alert, Badge, Button, Card, Input, PageHeader } from '../../components/ui';
import { FormModal, Stat, Table, Tabs, Textarea, toast, useApi } from '../../components/kit';

const gb = (b) => `${(b / 1024 ** 3).toFixed(1)} GB`;

export default function AdminSystem() {
  const st = useApi(() => api.get('/v1/admin/status'), []);
  const [tab, setTab] = useState('outbox');
  const outbox = useApi(() => api.get('/v1/admin/outbox', { per_page: 50 }), []);
  const jobs = useApi(() => api.get('/v1/admin/jobs', { per_page: 50 }), []);
  const recon = useApi(() => api.get('/v1/admin/reconciliation'), []);
  const [modal, setModal] = useState(null);
  const [maint, setMaint] = useState({ message: '' });
  const [panic, setPanic] = useState({ reason: '', confirm: '' });
  const s = st.data;
  return (
    <div>
      <PageHeader title="System health" subtitle={s ? `v${s.version} · ${s.env} · PHP ${s.php} · ${s.database.server}` : ''}
        actions={<Button variant="outline" onClick={() => { st.reload(); outbox.reload(); jobs.reload(); }}>Refresh</Button>} />
      {st.error && <Alert>{st.error}</Alert>}
      {s && (
        <>
          {!s.cron.ok && <Alert tone="gold" className="mb-4">The cron runner has {s.cron.last_success_at ? `not succeeded since ${dateTime(s.cron.last_success_at)}` : 'never run'}. Add <code>* * * * * php pos_app/cron/run.php</code> in cPanel → Cron Jobs.</Alert>}
          <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
            <Stat label="Database" value={s.database.ok ? 'OK' : 'DOWN'} tone={s.database.ok ? undefined : 'red'} sub={`${s.database.latency_ms} ms`} />
            <Stat label="Disk used" value={`${s.disk.used_percent}%`} tone={s.disk.used_percent > 85 ? 'red' : undefined} sub={`${gb(s.disk.free_bytes)} free${s.disk.storage_writable ? '' : ' · storage NOT writable'}`} />
            <Stat label="Outbox" value={`${s.outbox.due} due`} tone={s.outbox.dead_letter ? 'red' : undefined} sub={`${s.outbox.dead_letter} dead letters · ${s.outbox.sent_24h} sent in 24h`} />
            <Stat label="Reconciliation exceptions" value={s.open_reconciliation_exceptions} tone={s.open_reconciliation_exceptions ? 'gold' : undefined} />
          </div>
          <Card className="mt-4 flex flex-wrap items-center gap-4 p-5">
            <div className="flex-1">
              <p className="font-bold">Maintenance mode {s.maintenance.enabled ? <Badge tone="gold">ON</Badge> : <Badge tone="green">off</Badge>}</p>
              <p className="text-sm text-gray-500">{s.maintenance.message}</p>
            </div>
            <div className="flex gap-2">
              <Button variant={s.maintenance.enabled ? 'primary' : 'outline'} onClick={() => { setMaint({ message: s.maintenance.message || '' }); setModal('maint'); }}>
                {s.maintenance.enabled ? 'Turn off maintenance' : 'Turn on maintenance'}
              </Button>
              <Button variant="danger" onClick={() => setModal('panic')}>Sign out everyone</Button>
            </div>
          </Card>
          <div className="mt-4 flex flex-wrap gap-2 text-xs">
            {Object.entries(s.extensions).map(([k, v]) => <Badge key={k} tone={v ? 'green' : 'gray'}>{k} {v ? '✓' : '—'}</Badge>)}
          </div>
        </>
      )}
      <div className="mt-6">
        <Tabs value={tab} onChange={setTab} tabs={[{ value: 'outbox', label: 'Outbox (SMS / email / webhooks)' }, { value: 'jobs', label: 'Cron jobs' }, { value: 'recon', label: 'Reconciliation' }]} />
        {tab === 'outbox' && (
          <Table loading={outbox.loading} error={outbox.error} rows={outbox.data} empty="Outbox is empty."
            columns={[
              { key: 'created_at', label: 'Created', render: (o) => dateTime(o.created_at) },
              { key: 'topic', label: 'Topic' },
              { key: 'shop_id', label: 'Shop', render: (o) => o.shop_id || 'platform' },
              { key: 'status', label: 'Status', render: (o) => <Badge tone={{ sent: 'green', pending: 'gold', processing: 'blue', failed: 'red', dead_letter: 'red' }[o.status]}>{o.status}</Badge> },
              { key: 'attempts', label: 'Attempts', render: (o) => `${o.attempts}/${o.max_attempts}` },
              { key: 'last_error', label: 'Last error', render: (o) => <span className="block max-w-xs truncate">{o.last_error || '—'}</span> },
              { key: 'act', label: '', align: 'right', render: (o) => ['failed', 'dead_letter'].includes(o.status) && (
                <Button size="sm" variant="outline" onClick={async () => { try { await api.post(`/v1/admin/outbox/${o.id}/retry`, {}); toast.ok('Queued for retry'); outbox.reload(); } catch (e) { toast.error(e.message); } }}>Retry</Button>
              ) },
            ]} />
        )}
        {tab === 'jobs' && (
          <Table loading={jobs.loading} error={jobs.error} rows={jobs.data} empty="No job runs recorded yet. Is cron configured?"
            columns={[
              { key: 'job', label: 'Job', render: (j) => j.job || j.name },
              { key: 'status', label: 'Status', render: (j) => <Badge tone={{ succeeded: 'green', failed: 'red', running: 'blue' }[j.status] || 'gray'}>{j.status}</Badge> },
              { key: 'started_at', label: 'Started', render: (j) => dateTime(j.started_at) },
              { key: 'duration_ms', label: 'Duration', align: 'right', render: (j) => (j.duration_ms !== null && j.duration_ms !== undefined ? `${j.duration_ms} ms` : '—') },
              { key: 'error', label: 'Error', render: (j) => j.error || '—' },
            ]} />
        )}
        {tab === 'recon' && recon.data && (
          <div className="grid gap-4 lg:grid-cols-2">
            <Table rows={recon.data.open_by_shop.map((r, i) => ({ ...r, id: r.shop_id || i }))} empty="No open exceptions."
              columns={[{ key: 'shop', label: 'Shop' }, { key: 'open', label: 'Open exceptions', align: 'right', render: (r) => r.open ?? r.count }]} />
            <Table rows={recon.data.recent_runs} empty="No reconciliation runs yet."
              columns={[
                { key: 'type', label: 'Type' }, { key: 'shop', label: 'Shop' },
                { key: 'status', label: 'Status', render: (r) => <Badge tone={r.status === 'passed' || r.status === 'ok' ? 'green' : 'gold'}>{r.status}</Badge> },
                { key: 'created_at', label: 'When', render: (r) => dateTime(r.created_at || r.started_at) },
              ]} />
          </div>
        )}
      </div>

      <FormModal open={modal === 'maint'} onClose={() => setModal(null)} title={s && s.maintenance.enabled ? 'Turn off maintenance mode' : 'Turn on maintenance mode'}
        subtitle="Back offices show the message; POS tills keep selling offline and sync later."
        onSubmit={async () => {
          await withStepUp(() => api.post('/v1/admin/maintenance', { enabled: !s.maintenance.enabled, message: maint.message || null }));
          toast.ok('Maintenance mode updated'); setModal(null); st.reload();
        }}>
        {s && !s.maintenance.enabled && <Textarea label="Message" rows={2} value={maint.message} onChange={(e) => setMaint({ message: e.target.value })} />}
      </FormModal>
      <FormModal open={modal === 'panic'} onClose={() => setModal(null)} danger title="Sign out EVERY user on the platform" submitLabel="Sign everyone out"
        subtitle="Emergency only (e.g. a leaked secret). Every shop user, till and API key session is revoked. You stay signed in."
        onSubmit={async () => {
          await withStepUp(() => api.post('/v1/admin/grants/revoke-all', panic));
          toast.ok('All sessions revoked'); setModal(null); setPanic({ reason: '', confirm: '' });
        }}>
        {(e) => (
          <>
            <Textarea label="Reason" rows={2} value={panic.reason} onChange={(ev) => setPanic({ ...panic, reason: ev.target.value })} error={e.reason} required minLength={5} />
            <Input label='Type "SIGN OUT EVERYONE" to confirm' value={panic.confirm} onChange={(ev) => setPanic({ ...panic, confirm: ev.target.value })} error={e.confirm} required />
          </>
        )}
      </FormModal>
    </div>
  );
}
