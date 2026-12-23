// Analytics: charts over the shop's reports for a chosen period and location —
// sales trend, branch comparison, best sellers, categories, payment mix, busy hours and
// profit by branch. Every chart has a table view and a CSV export, and the page explains
// how to pull the same data into Power BI or Excel (Power Query) with a read-only API key.
import { useEffect, useMemo, useState } from 'react';
import { Link } from 'react-router-dom';
import { api } from '../lib/api';
import { useAuth } from '../stores/auth';
import { cedis, number, qty as fmtQty } from '../lib/money';
import { Select, Stat, toast, useLive } from '../components/kit';
import { Alert, Button, Card, PageHeader, Spinner, cx } from '../components/ui';
import { BarList, Heatmap, TrendChart } from '../components/Charts';
import Icon from '../components/Icon';
import { fmtCell } from './Reports';
import { powerQueryFile, saveText } from '../lib/powerbi';

const today = () => new Date().toISOString().slice(0, 10);
const daysAgo = (n) => new Date(Date.now() - n * 86400000).toISOString().slice(0, 10);
const PERIODS = [
  { key: '7', label: 'Last 7 days', from: () => daysAgo(6) },
  { key: '30', label: 'Last 30 days', from: () => daysAgo(29) },
  { key: '90', label: 'Last 90 days', from: () => daysAgo(89) },
  { key: 'mtd', label: 'This month', from: () => today().slice(0, 8) + '01' },
  { key: '365', label: 'Last 12 months', from: () => daysAgo(364) },
];

/** Which reports the page uses and the permission each one needs. */
const WANT = {
  sales_summary: 'report.sales',
  sales_by_branch: 'report.sales',
  sales_by_product: 'report.sales',
  sales_by_category: 'report.sales',
  sales_by_payment: 'report.sales',
  hourly_heatmap: 'report.sales',
  pnl: 'report.financial',
};

function ChartCard({ title, subtitle, report, children, className }) {
  const [table, setTable] = useState(false);
  const canExport = useAuth((s) => s.can('report.export'));
  const exportCsv = async () => {
    try { await api.download(`/v1/reports/${report.key}/export`, { format: 'csv', from: report.filters.from, to: report.filters.to, location_id: report.filters.location_id || undefined }); }
    catch (e) { toast.error(e.message); }
  };
  return (
    <Card className={cx('p-4', className)}>
      <div className="mb-3 flex flex-wrap items-start justify-between gap-2">
        <div>
          <h2 className="font-semibold text-gray-900">{title}</h2>
          {subtitle && <p className="text-xs text-gray-500">{subtitle}</p>}
        </div>
        {report && (
          <div className="flex items-center gap-1">
            <Button size="sm" variant="ghost" onClick={() => setTable(!table)} aria-pressed={table}>
              <Icon name={table ? 'chart' : 'list'} className="h-4 w-4" /> {table ? 'Chart' : 'Table'}
            </Button>
            {canExport && <Button size="sm" variant="ghost" onClick={exportCsv} title="Download CSV (opens in Excel)"><Icon name="download" className="h-4 w-4" /> CSV</Button>}
          </div>
        )}
      </div>
      {report && table ? <MiniTable report={report} /> : children}
    </Card>
  );
}

function MiniTable({ report }) {
  return (
    <div className="max-h-80 overflow-auto rounded-lg border border-gray-100">
      <table className="min-w-full text-sm">
        <thead className="sticky top-0 bg-gray-50">
          <tr>{report.columns.map((c) => <th key={c.key} className={cx('whitespace-nowrap px-3 py-2 text-xs font-semibold uppercase text-gray-500', c.align === 'right' ? 'text-right' : 'text-left')}>{c.label}</th>)}</tr>
        </thead>
        <tbody className="divide-y divide-gray-100">
          {report.rows.length === 0 && <tr><td colSpan={report.columns.length} className="px-3 py-6 text-center text-gray-500">No data.</td></tr>}
          {report.rows.map((r, i) => (
            <tr key={i}>{report.columns.map((c) => <td key={c.key} className={cx('whitespace-nowrap px-3 py-1.5', c.align === 'right' && 'text-right tabular-nums')}>{fmtCell(c.type, r[c.key])}</td>)}</tr>
          ))}
        </tbody>
      </table>
    </div>
  );
}

function PowerBiCard() {
  const me = useAuth((s) => s.me);
  const canKeys = useAuth((s) => s.can('apikey.manage'));
  const hasApi = Boolean(me && me.features && me.features.api_access);
  return (
    <Card className="p-5">
      <div className="flex flex-wrap items-start justify-between gap-4">
        <div className="max-w-2xl">
          <h2 className="flex items-center gap-2 font-semibold text-gray-900"><Icon name="chart" className="h-5 w-5 text-brand" /> Power BI &amp; Excel</h2>
          <p className="mt-1 text-sm text-gray-600">
            Build your own dashboards on live shop data. Every report on this page (and the Reports page) is a data feed for
            Power BI Desktop or Excel <em>Get Data → Power Query</em>. Money comes in cedis, dates as dates, one table per report.
          </p>
          <ol className="mt-3 list-decimal space-y-1 pl-5 text-sm text-gray-700">
            <li>{canKeys ? <>Create a read-only <Link className="font-semibold text-brand underline" to="/settings/shop?tab=api">API key</Link> with the <b>analytics</b> scope.</> : 'Ask the shop owner for a read-only API key with the analytics scope.'}</li>
            <li>Download the Power Query file below (or download it from the key screen with your key already filled in).</li>
            <li>In Power BI: <em>Get Data → Blank Query → Advanced Editor</em>, paste the file, then <em>Close &amp; Apply</em>. In Excel: <em>Data → Get Data → From Other Sources → Blank Query</em>.</li>
            <li>Refresh any time — or schedule refresh in the Power BI service through a gateway.</li>
          </ol>
          {!hasApi && <p className="mt-3 text-sm text-accent-700">API keys come with the Enterprise plan. On other plans, use the CSV buttons on each chart — they open straight in Excel or Power BI.</p>}
        </div>
        <Button variant="outline" onClick={() => saveText('saas-pos-powerbi.pq', powerQueryFile({ shopName: me ? me.shop.name : 'Shop' }))}>
          <Icon name="download" className="h-4 w-4" /> Power Query file (.pq)
        </Button>
      </div>
    </Card>
  );
}

export default function Analytics() {
  const me = useAuth((s) => s.me);
  const can = useAuth((s) => s.can);
  const [period, setPeriod] = useState('30');
  const [locationId, setLocationId] = useState('');
  const [data, setData] = useState({});
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState(null);

  const range = useMemo(() => ({ from: PERIODS.find((p) => p.key === period).from(), to: today() }), [period]);
  const keys = useMemo(() => Object.keys(WANT).filter((k) => can(WANT[k])), [can, me]);

  const load = async (quiet) => {
    if (!quiet) setLoading(true);
    setError(null);
    const params = { from: range.from, to: range.to, ...(locationId ? { location_id: locationId } : {}) };
    const res = await Promise.allSettled(keys.map((k) => api.get(`/v1/reports/${k}`, k === 'sales_by_branch' || k === 'pnl' ? { from: range.from, to: range.to } : params)));
    const next = {};
    res.forEach((r, i) => { if (r.status === 'fulfilled') next[keys[i]] = r.value.data; });
    const failed = res.find((r) => r.status === 'rejected');
    if (failed && !Object.keys(next).length) setError(failed.reason.message);
    setData(next);
    setLoading(false);
  };
  useEffect(() => { load(); }, [range, locationId, keys.join()]);
  useLive(() => load(true), 120000);

  const s = data.sales_summary;
  const trend = s ? s.rows.map((r) => ({ date: r.date, amount: r.takings, transactions: r.receipts })) : [];
  const tot = s && s.totals;
  const pnlTot = data.pnl && data.pnl.totals;

  if (!keys.length) return <><PageHeader title="Analytics" /><Alert tone="gold">Your role does not include sales reports. Ask the owner for report access.</Alert></>;

  return (
    <div>
      <PageHeader title="Analytics" subtitle={`${me ? me.shop.name + ' · ' : ''}${range.from} to ${range.to}`}
        actions={(
          <>
            <Select value={period} onChange={(e) => setPeriod(e.target.value)} aria-label="Period" className="w-40">
              {PERIODS.map((p) => <option key={p.key} value={p.key}>{p.label}</option>)}
            </Select>
            <Select value={locationId} onChange={(e) => setLocationId(e.target.value)} aria-label="Location" className="w-48">
              <option value="">{me && me.all_locations ? 'All locations' : 'My locations'}</option>
              {me && me.locations.map((l) => <option key={l.id} value={l.id}>{l.name}</option>)}
            </Select>
            <Button variant="outline" onClick={() => load()} aria-label="Refresh"><Icon name="refresh" className="h-4 w-4" /></Button>
          </>
        )} />

      {error && <Alert className="mb-4">{error}</Alert>}
      {loading && !Object.keys(data).length && <div className="grid h-64 place-items-center text-brand"><Spinner className="h-8 w-8" /></div>}

      {tot && (
        <div className="mb-4 grid gap-4 sm:grid-cols-2 xl:grid-cols-5">
          <Stat label="Net takings" value={cedis(tot.takings)} sub={`${number(tot.receipts)} receipts`} />
          <Stat label="Average basket" value={cedis(tot.avg_basket)} sub="per receipt" />
          <Stat label="Daily average" value={cedis(trend.length ? Math.round(tot.takings / trend.length) : 0)} sub={`${trend.length} trading day${trend.length === 1 ? '' : 's'}`} />
          <Stat label="Refunds & voids" value={cedis(tot.refunds)} sub={`${number(tot.refund_count)} reversals`} tone={tot.refunds > 0 ? 'gold' : undefined} />
          {pnlTot ? <Stat label="Net profit" value={cedis(pnlTot.net_profit)} sub={`margin ${Number(pnlTot.margin).toFixed(1)}%`} tone={pnlTot.net_profit < 0 ? 'red' : undefined} />
            : <Stat label="Tax collected" value={cedis(tot.tax)} sub="VAT, NHIL, GETFund" />}
        </div>
      )}

      <div className="grid gap-4 xl:grid-cols-3">
        {s && (
          <ChartCard title="Sales trend" subtitle="Net takings per day (after refunds)" report={s} className="xl:col-span-3">
            <TrendChart points={trend} height={240} label="Net takings per day" countLabel="receipts" />
          </ChartCard>
        )}
        {data.sales_by_branch && (
          <ChartCard title="Branch comparison" subtitle="Net takings per branch / warehouse (all locations)" report={data.sales_by_branch}>
            <BarList items={[...data.sales_by_branch.rows].sort((a, b) => b.takings - a.takings).map((r) => ({ key: r.location, label: r.location, value: r.takings, sub: `${number(r.receipts)} receipts · ${r.type}` }))} />
          </ChartCard>
        )}
        {data.sales_by_product && (
          <ChartCard title="Best sellers" subtitle="Top 10 products by takings" report={data.sales_by_product}>
            <BarList items={[...data.sales_by_product.rows].sort((a, b) => b.takings - a.takings).slice(0, 10).map((r) => ({ key: r.sku || r.product, label: r.product, value: r.takings, sub: `${fmtQty(r.qty)} sold · ${r.category}` }))} />
          </ChartCard>
        )}
        {data.sales_by_category && (
          <ChartCard title="Categories" subtitle="Share of takings" report={data.sales_by_category}>
            <BarList items={[...data.sales_by_category.rows].sort((a, b) => b.takings - a.takings).slice(0, 10).map((r) => ({ key: r.category, label: r.category, value: r.takings, sub: `${Number(r.share).toFixed(1)}% · ${fmtQty(r.qty)} sold` }))} />
          </ChartCard>
        )}
        {data.sales_by_payment && (
          <ChartCard title="Payment methods" subtitle="Cash, MoMo, card and bank" report={data.sales_by_payment}>
            <BarList items={data.sales_by_payment.rows.map((r) => ({ key: r.method, label: r.method, value: r.amount, sub: `${Number(r.share).toFixed(1)}% · ${number(r.payments)} payments` }))} />
          </ChartCard>
        )}
        {data.pnl && (
          <ChartCard title="Profit by branch" subtitle="Revenue − cost of goods − approved expenses" report={data.pnl} className="xl:col-span-2">
            <BarList negativeLabel="loss" items={data.pnl.rows.map((r) => ({ key: r.location, label: r.location, value: r.net_profit, sub: `revenue ${cedis(r.revenue)} · margin ${Number(r.margin).toFixed(1)}%` }))} />
          </ChartCard>
        )}
        {data.hourly_heatmap && (
          <ChartCard title="Busy hours" subtitle="Takings by weekday and hour (Ghana time) — plan staff for the dark cells" report={data.hourly_heatmap} className="xl:col-span-3">
            <Heatmap rows={data.hourly_heatmap.rows} hours={data.hourly_heatmap.columns.filter((c) => /^h\d+$/.test(c.key)).map((c) => Number(c.key.slice(1)))} />
          </ChartCard>
        )}
      </div>

      <div className="mt-4"><PowerBiCard /></div>
    </div>
  );
}
