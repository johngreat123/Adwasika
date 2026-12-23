import { Link } from 'react-router-dom';
import { api } from '../../lib/api';
import { cedis, cedisShort, dateTime, number } from '../../lib/money';
import { Alert, Badge, Card, PageHeader } from '../../components/ui';
import { Stat, useApi, useLive } from '../../components/kit';

function Bars({ rows, valueKey, labelKey, format = (v) => v }) {
  const max = Math.max(1, ...rows.map((r) => Number(r[valueKey]) || 0));
  return (
    <div className="flex h-40 items-end gap-1">
      {rows.map((r) => (
        <div key={r[labelKey]} className="group relative flex flex-1 flex-col items-center justify-end">
          <div className="w-full rounded-t bg-brand/80 transition group-hover:bg-accent" style={{ height: `${Math.max(2, ((Number(r[valueKey]) || 0) / max) * 100)}%` }} />
          <span className="pointer-events-none absolute -top-6 hidden whitespace-nowrap rounded bg-gray-900 px-1.5 py-0.5 text-[10px] text-white group-hover:block">{r[labelKey]}: {format(r[valueKey])}</span>
        </div>
      ))}
    </div>
  );
}

export default function AdminDashboard() {
  const d = useApi(() => api.get('/v1/admin/dashboard'), []);
  const rev = useApi(() => api.get('/v1/admin/revenue'), []);
  useLive(d.reload, 30000);
  const x = d.data;
  return (
    <div>
      <PageHeader title="Platform overview" subtitle="Shops, subscriptions, revenue and system health" />
      {d.error && <Alert>{d.error}</Alert>}
      {x && (
        <>
          <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
            <Stat label="Shops" value={number(x.shops.total)} sub={Object.entries(x.shops.by_status).map(([k, v]) => `${v} ${k}`).join(' · ')} />
            <Stat label="Monthly recurring revenue" value={cedis(x.mrr)} tone="gold" sub={`${number(x.subscriptions.active || 0)} paying subscriptions`} />
            <Stat label="Revenue (30 days)" value={cedis(x.revenue_30d.amount)} sub={x.revenue_30d.change_pct === null ? 'No previous period' : `${x.revenue_30d.change_pct > 0 ? '+' : ''}${x.revenue_30d.change_pct}% vs previous 30 days`} />
            <Stat label="Shop sales GMV (30 days)" value={cedisShort(x.gmv_30d)} sub={`${number(x.users_total)} staff accounts on the platform`} />
          </div>
          {x.pending_approval > 0 && <Alert tone="gold" className="mt-4"><Link to="/super-admin/shops?status=pending" className="font-semibold underline">{x.pending_approval} new shop(s) waiting for approval</Link></Alert>}
          <div className="mt-6 grid gap-4 lg:grid-cols-3">
            <Card className="p-5 lg:col-span-2">
              <h2 className="mb-3 font-bold">Sign-ups, last 30 days</h2>
              <Bars rows={x.signups_30d} valueKey="count" labelKey="date" />
            </Card>
            <Card className="p-5">
              <h2 className="mb-3 font-bold">Shops by plan</h2>
              <ul className="space-y-2 text-sm">
                {x.by_plan.map((p) => <li key={p.code} className="flex justify-between"><span>{p.plan}</span><b>{p.shops}</b></li>)}
              </ul>
              <h2 className="mb-2 mt-5 font-bold">Health</h2>
              <ul className="space-y-1 text-sm">
                <li className="flex justify-between"><span>Cron last ran</span><span>{x.health.cron_last_success_at ? dateTime(x.health.cron_last_success_at) : <Badge tone="red">never</Badge>}</span></li>
                <li className="flex justify-between"><span>Outbox due</span><b>{x.health.outbox_due}</b></li>
                <li className="flex justify-between"><span>Dead letters</span><b className={x.health.outbox_dead_letter ? 'text-red-600' : ''}>{x.health.outbox_dead_letter}</b></li>
                <li className="flex justify-between"><span>Critical security (24h)</span><b className={x.health.critical_security_24h ? 'text-red-600' : ''}>{x.health.critical_security_24h}</b></li>
                <li className="flex justify-between"><span>Maintenance mode</span>{x.health.maintenance ? <Badge tone="gold">ON</Badge> : <Badge tone="green">off</Badge>}</li>
              </ul>
            </Card>
          </div>
          <div className="mt-6 grid gap-4 lg:grid-cols-2">
            <Card className="p-5">
              <h2 className="mb-3 font-bold">Subscription revenue by month</h2>
              {rev.data && <Bars rows={rev.data} valueKey="amount" labelKey="month" format={cedis} />}
            </Card>
            <Card className="p-5">
              <h2 className="mb-3 font-bold">Expiring in the next 7 days</h2>
              {x.expiring_soon.length === 0 && <p className="text-sm text-gray-500">No subscriptions are about to expire.</p>}
              <ul className="divide-y divide-gray-100 text-sm">
                {x.expiring_soon.map((s) => (
                  <li key={s.shop_id || s.id} className="flex justify-between py-2">
                    <Link to={`/super-admin/shops/${s.shop_id || s.id}`} className="font-semibold text-brand-700 hover:underline">{s.shop || s.name}</Link>
                    <span>{s.plan} · {dateTime(s.current_period_end || s.ends_at)}</span>
                  </li>
                ))}
              </ul>
            </Card>
          </div>
        </>
      )}
    </div>
  );
}
