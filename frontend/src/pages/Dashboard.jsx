import { useCallback, useEffect, useState } from 'react';
import { Link } from 'react-router-dom';
import { useLive } from '../components/kit';
import { api } from '../lib/api';
import { cedis, cedisShort, number, qty, timeAgo } from '../lib/money';
import { useAuth } from '../stores/auth';
import { Alert, Badge, Button, Card, Spinner } from '../components/ui';
import { MiniBars, Sparkline, TrendChart } from '../components/Charts';
import Icon from '../components/Icon';
import { SyncPill } from '../layouts/AppLayout';

function Kpi({ tone = 'white', title, value, children }) {
  const styles = {
    green: 'bg-brand text-white',
    gold: 'bg-accent text-white',
    white: 'bg-white text-gray-900',
  }[tone];
  return (
    <div className={`relative overflow-hidden rounded-xl p-4 shadow-card ${styles}`}>
      <p className={`text-sm font-semibold ${tone === 'white' ? 'text-gray-700' : 'text-white/90'}`}>{title}</p>
      <p className="mt-1 text-2xl font-extrabold tracking-tight">{value}</p>
      <div className="mt-1">{children}</div>
    </div>
  );
}

const STATUS = {
  in_stock: ['solidGreen', 'In Stock'],
  low_stock: ['gold', 'Low Stock'],
  out_of_stock: ['red', 'Out of Stock'],
};

export default function Dashboard() {
  const me = useAuth((s) => s.me);
  const [locationId, setLocationId] = useState('');
  const [data, setData] = useState(null);
  const [branches, setBranches] = useState([]);
  const [warehouses, setWarehouses] = useState([]);
  const [error, setError] = useState(null);
  const [loading, setLoading] = useState(true);

  const [updatedAt, setUpdatedAt] = useState(null);
  const load = useCallback(async (quiet = false) => {
    if (quiet !== true) setLoading(true);
    setError(null);
    const params = locationId ? { location_id: locationId } : undefined;
    try {
      const [d, b, w] = await Promise.all([
        api.get('/v1/dashboard', params),
        api.get('/v1/dashboard/branches'),
        api.get('/v1/dashboard/warehouses').catch(() => ({ data: [] })),
      ]);
      setData(d.data);
      setBranches(b.data);
      setWarehouses(w.data);
      setUpdatedAt(new Date());
    } catch (e) {
      setError(e.message);
    } finally {
      setLoading(false);
    }
  }, [locationId]);

  useEffect(() => { load(); }, [load]);
  // Live: refresh after any change (sale, transfer, stock edit…), on focus, and every 30 s.
  useLive(() => load(true), 30000);

  const trend = data ? data.sales_trend : [];
  const change = data && data.total_sales.change_percent;

  return (
    <div>
      <div className="mb-5 flex flex-wrap items-start justify-between gap-3">
        <div>
          <h1 className="text-2xl font-bold tracking-tight text-gray-900">POS Dashboard</h1>
          <p className="text-gray-500">Overview{me ? ` · ${me.shop.name}` : ''}{updatedAt ? ` · live, updated ${updatedAt.toLocaleTimeString('en-GB')}` : ''}</p>
        </div>
        <div className="flex items-center gap-3">
          <select value={locationId} onChange={(e) => setLocationId(e.target.value)}
            className="h-10 rounded-lg border border-gray-300 bg-white px-3 text-sm focus:border-brand focus:outline-none focus:ring-4 focus:ring-brand-100" aria-label="Location">
            <option value="">{me && me.all_locations ? 'All locations' : 'My locations'}</option>
            {me && me.locations.map((l) => <option key={l.id} value={l.id}>{l.name}</option>)}
          </select>
          <Button variant="outline" size="md" onClick={load} aria-label="Refresh"><Icon name="refresh" className="h-4 w-4" /></Button>
          <SyncPill />
        </div>
      </div>

      {error && <Alert className="mb-4">{error}</Alert>}
      {loading && !data && <div className="grid h-64 place-items-center text-brand"><Spinner className="h-8 w-8" /></div>}

      {data && (
        <>
          <div className="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
            <Kpi tone="green" title="Total Sales (GHS)" value={cedisShort(data.total_sales.amount)}>
              <p className="text-sm text-white/90">
                {change === null ? 'This month' : `${change >= 0 ? '+' : ''}${change}% this month`}
              </p>
              <Sparkline values={trend.map((p) => p.amount)} className="mt-1 h-6 w-full" />
            </Kpi>
            <Kpi tone="gold" title="Branches Active" value={data.branches_active.count}>
              <p className="text-sm leading-snug text-white/95">{data.branches_active.names.join(' • ') || '—'}</p>
            </Kpi>
            <Kpi title="Warehouse Stock" value={`${qty(data.warehouse_stock.units)} units`}>
              <div className="flex items-end justify-between">
                <p className="text-sm text-gray-600">{warehouses.length} warehouse{warehouses.length === 1 ? '' : 's'} · low stock:<br /><span className={data.warehouse_stock.low_stock ? 'font-semibold text-accent-600' : ''}>{data.warehouse_stock.low_stock}</span></p>
                {warehouses.length > 0 && <MiniBars values={warehouses.map((w) => Number(w.units))} labels={warehouses.map((w) => w.name)} />}
              </div>
            </Kpi>
            <Kpi title="Daily Transactions" value={number(data.daily_transactions.count)}>
              <div className="flex items-end justify-between">
                <p className="text-sm text-gray-600">{data.daily_transactions.change >= 0 ? '+' : ''}{data.daily_transactions.change} today</p>
                <MiniBars values={trend.slice(-5).map((p) => p.transactions)} labels={trend.slice(-5).map((p) => p.date)} />
              </div>
            </Kpi>
          </div>

          <Card className="mt-4 p-4">
            <div className="flex items-center justify-between">
              <div><h2 className="font-semibold text-gray-900">Sales Trend (Last 7 Days)</h2><Link to="/analytics" className="text-sm font-medium text-brand hover:underline">Open analytics</Link></div>
              <span className="text-sm text-gray-500">{cedis(trend.reduce((a, p) => a + p.amount, 0))} · {trend.reduce((a, p) => a + p.transactions, 0)} sales</span>
            </div>
            <div className="mt-2"><TrendChart points={trend} label="Sales over the last 7 days" /></div>
          </Card>

          <div className="mt-4 grid gap-4 xl:grid-cols-3">
            <Card className="p-4 xl:col-span-2">
              <div className="mb-2 flex items-center justify-between">
                <h2 className="font-semibold text-gray-900">Recent Products</h2>
                <Link to="/inventory" className="text-sm font-medium text-brand hover:underline">View all</Link>
              </div>
              <ul className="divide-y divide-gray-100">
                {data.recent_products.map((p) => {
                  const [tone, label] = STATUS[p.status];
                  return (
                    <li key={p.id} className="flex items-center gap-4 py-3">
                      {p.image_url ? (
                        <img src={p.image_url} alt="" className="h-14 w-14 rounded-lg object-cover" loading="lazy" />
                      ) : (
                        <span className="grid h-14 w-14 place-items-center rounded-lg bg-accent-50 text-lg font-extrabold text-accent-600">{p.name.slice(0, 2).toUpperCase()}</span>
                      )}
                      <div className="min-w-0 flex-1">
                        <p className="truncate font-semibold text-gray-900">{p.name}</p>
                        <p className="text-sm text-gray-600">Barcode: {p.barcode || p.sku} • Stock: {qty(p.stock)}</p>
                        <p className="text-sm text-gray-600">{cedis(p.sell_price)} GHS</p>
                      </div>
                      <Badge tone={tone} className="px-3 py-1">{label}</Badge>
                    </li>
                  );
                })}
                {!data.recent_products.length && <li className="py-6 text-center text-sm text-gray-500">No products yet.</li>}
              </ul>
            </Card>

            <div className="space-y-4">
              {warehouses.slice(0, 2).map((w) => (
                <Card key={w.id} className="p-4">
                  <div className="flex items-center gap-2 text-brand"><Icon name="warehouses" className="h-6 w-6" /><span className="text-xs font-bold uppercase tracking-wide">{w.type === 'main_warehouse' ? 'Main warehouse' : 'Branch warehouse'}</span></div>
                  <p className="mt-1 text-lg font-extrabold uppercase text-brand-700">{w.name}</p>
                  <p className="text-sm text-gray-700">Stock: {qty(w.units)} units • Inbound: {qty(w.inbound)} units</p>
                  {w.low_stock > 0 && <p className="text-sm font-medium text-accent-600">{w.low_stock} item{w.low_stock > 1 ? 's' : ''} at or below reorder level</p>}
                  <p className="mt-2 inline-flex items-center gap-1.5 rounded-lg border border-gray-200 px-2 py-1 text-sm font-medium text-gray-700"><Icon name="warehouses" className="h-4 w-4" /> Warehouse ID: {w.code}</p>
                </Card>
              ))}
              {data.warehouse_stock.in_transit > 0 && (
                <Card className="p-4 text-sm"><span className="font-semibold">{data.warehouse_stock.in_transit}</span> transfer{data.warehouse_stock.in_transit > 1 ? 's' : ''} in transit</Card>
              )}
            </div>
          </div>

          {branches.length > 0 && (
            <div className="mt-4 grid gap-4 sm:grid-cols-2 xl:grid-cols-3">
              {branches.map((b) => (
                <Card key={b.id} className="flex items-start gap-3 p-4">
                  <span className="text-brand"><Icon name="branches" className="h-10 w-10" strokeWidth={1.6} /></span>
                  <div>
                    <p className="text-lg font-extrabold uppercase leading-tight text-accent-600">{b.name}</p>
                    <p className="mt-1 text-sm text-gray-800">Sales Today: {cedis(b.sales_today)} GHS • Staff: {b.staff}</p>
                    <p className="text-sm text-gray-600">
                      <span className={b.online ? 'text-brand-700' : 'text-gray-500'}>{b.online ? 'Online' : `Offline (till seen ${timeAgo(b.last_heartbeat_at)})`}</span>
                      {' • '}{b.open ? 'Open' : 'Closed'}
                    </p>
                  </div>
                </Card>
              ))}
            </div>
          )}
          <p className="mt-6 text-right text-xs text-gray-400">Updated {timeAgo(data.as_of)} · refreshes every minute</p>
        </>
      )}
    </div>
  );
}
