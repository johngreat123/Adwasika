// Reports: pick a report from the catalogue, set the period (presets or dates), location and
// category, then read the table (heatmap for hourly takings) and export it as CSV or PDF.
// Cost and profit columns are removed by the server for users without cost.view.
import { useEffect, useMemo, useState } from 'react';
import { useSearchParams } from 'react-router-dom';
import { api } from '../lib/api';
import { useAuth } from '../stores/auth';
import { useLookup } from '../lib/lookups';
import { cedis, dateTime, number, qty as fmtQty } from '../lib/money';
import { Modal, Select, toast, useApi } from '../components/kit';
import { Alert, Badge, Button, Card, Input, PageHeader, Spinner, cx } from '../components/ui';
import Icon from '../components/Icon';

export function fmtCell(type, v) {
  if (v === null || v === undefined || v === '') return '—';
  switch (type) {
    case 'money': return cedis(v);
    case 'int': return number(v);
    case 'qty': return fmtQty(v);
    case 'pct': return `${Number(v).toFixed(1)}%`;
    case 'datetime': return dateTime(v);
    default: return String(v);
  }
}

function ReportTable({ report }) {
  const { columns, rows, totals } = report;
  return (
    <div className="overflow-hidden rounded-xl bg-white shadow-card">
      <div className="max-h-[65vh] overflow-auto">
        <table className="min-w-full divide-y divide-gray-100 text-sm">
          <thead className="sticky top-0 bg-gray-50">
            <tr>
              {columns.map((c) => (
                <th key={c.key} className={cx('whitespace-nowrap px-4 py-3 text-xs font-semibold uppercase tracking-wide text-gray-500', c.align === 'right' ? 'text-right' : 'text-left')}>{c.label}</th>
              ))}
            </tr>
          </thead>
          <tbody className="divide-y divide-gray-100">
            {rows.length === 0 && <tr><td colSpan={columns.length} className="px-4 py-10 text-center text-gray-500">No data for these filters.</td></tr>}
            {rows.map((r, i) => (
              <tr key={i} className="hover:bg-gray-50">
                {columns.map((c) => (
                  <td key={c.key} className={cx('whitespace-nowrap px-4 py-2.5', c.align === 'right' && 'text-right tabular-nums', Number(r[c.key]) < 0 && c.type === 'money' && 'text-red-600')}>
                    {fmtCell(c.type, r[c.key])}
                  </td>
                ))}
              </tr>
            ))}
          </tbody>
          {totals && Object.keys(totals).length > 0 && (
            <tfoot className="sticky bottom-0 bg-brand-50 font-bold">
              <tr>
                {columns.map((c, i) => (
                  <td key={c.key} className={cx('whitespace-nowrap px-4 py-3', c.align === 'right' && 'text-right tabular-nums')}>
                    {c.key in totals ? fmtCell(c.type, totals[c.key]) : i === 0 ? 'Total' : ''}
                  </td>
                ))}
              </tr>
            </tfoot>
          )}
        </table>
      </div>
    </div>
  );
}

function Heatmap({ report }) {
  const hours = report.columns.filter((c) => c.key !== 'day');
  const max = Math.max(1, ...report.rows.flatMap((r) => hours.map((h) => Number(r[h.key]) || 0)));
  return (
    <Card className="overflow-x-auto p-4">
      <table className="text-xs">
        <thead>
          <tr><th />{hours.map((h) => <th key={h.key} className="px-1 pb-1 font-semibold text-gray-500">{h.label}</th>)}</tr>
        </thead>
        <tbody>
          {report.rows.map((r) => (
            <tr key={r.day}>
              <th className="pr-3 text-left font-semibold text-gray-700">{r.day}</th>
              {hours.map((h) => {
                const v = Number(r[h.key]) || 0;
                const a = v / max;
                return (
                  <td key={h.key} className="p-0.5">
                    <div title={`${r.day} ${h.label}:00 — ${cedis(v)}`}
                      className="grid h-9 w-12 place-items-center rounded text-[10px] font-semibold"
                      style={{ background: v ? `rgba(27,122,58,${0.08 + a * 0.92})` : '#f3f4f6', color: a > 0.5 ? '#fff' : '#374151' }}>
                      {v ? `₵${Math.round(v / 100)}` : ''}
                    </div>
                  </td>
                );
              })}
            </tr>
          ))}
        </tbody>
      </table>
      <p className="mt-3 text-xs text-gray-500">Darker green = higher takings. Use it to plan staff and stock for the busy hours.</p>
    </Card>
  );
}

export default function Reports() {
  const me = useAuth((s) => s.me);
  const [sp, setSp] = useSearchParams();
  const cat = useApi(() => api.get('/v1/reports'), []);
  const saved = useApi(() => api.get('/v1/report-filters'), []);
  const categories = useLookup('categories');
  const reports = (cat.data && cat.data.reports) || [];
  const presets = (cat.data && cat.data.presets) || [];
  const key = sp.get('r') || '';
  const def = reports.find((r) => r.key === key);
  const [f, setF] = useState({ from: '', to: '', location_id: '', category_id: '', preset: 'last30' });
  const [report, setReport] = useState(null);
  const [loading, setLoading] = useState(false);
  const [error, setError] = useState(null);
  const [saveOpen, setSaveOpen] = useState(false);
  const [saveName, setSaveName] = useState('');
  const [exporting, setExporting] = useState('');

  useEffect(() => {
    if (!f.from && presets.length) {
      const p = presets.find((x) => x.key === 'last30') || presets[0];
      setF((o) => ({ ...o, from: p.from, to: p.to, preset: p.key }));
    }
  }, [presets, f.from]);

  const params = useMemo(() => {
    const p = {};
    const filters = (def && def.filters) || [];
    if (filters.includes('date')) { p.from = f.from || undefined; p.to = f.to || undefined; }
    if (filters.includes('location') && f.location_id) p.location_id = f.location_id;
    if (filters.includes('category') && f.category_id) p.category_id = f.category_id;
    return p;
  }, [def, f]);

  const run = () => {
    if (!def) return;
    setLoading(true); setError(null);
    api.get(`/v1/reports/${def.key}`, params)
      .then((r) => setReport(r.data))
      .catch((e) => { setError(e.message); setReport(null); })
      .finally(() => setLoading(false));
  };
  // eslint-disable-next-line react-hooks/exhaustive-deps
  useEffect(() => { if (def && f.from) run(); }, [key, params]);

  const choosePreset = (k) => {
    const p = presets.find((x) => x.key === k);
    if (p) setF((o) => ({ ...o, preset: k, from: p.from, to: p.to }));
  };
  const exportAs = async (format) => {
    setExporting(format);
    try {
      await api.download(`/v1/reports/${def.key}/export`, { ...params, format }, { fallbackName: `${def.key}.${format}` });
      toast.ok(`${format.toUpperCase()} downloaded`);
    } catch (e) {
      toast.error(e.message);
    } finally {
      setExporting('');
    }
  };
  const saveFilter = async () => {
    try {
      await api.post('/v1/report-filters', { report_key: def.key, name: saveName, filters: { ...f } });
      setSaveOpen(false); setSaveName(''); saved.reload(); toast.ok('Filter saved');
    } catch (e) { toast.error(e.message); }
  };
  const applySaved = (s) => {
    setSp({ r: s.report_key });
    setF((o) => ({ ...o, ...s.filters }));
  };

  if (cat.loading && !cat.data) return <div className="grid h-64 place-items-center text-brand"><Spinner className="h-8 w-8" /></div>;
  if (cat.error) return <Alert>{cat.error}</Alert>;

  const groups = reports.reduce((g, r) => { (g[r.group] = g[r.group] || []).push(r); return g; }, {});

  if (!def) {
    return (
      <>
        <PageHeader title="Reports" subtitle={cat.data.summaries_as_of ? `Sales summaries rebuilt ${dateTime(cat.data.summaries_as_of)}` : 'Choose a report'} />
        {(saved.data || []).length > 0 && (
          <div className="mb-5 flex flex-wrap gap-2">
            <span className="text-sm font-semibold text-gray-600">Saved:</span>
            {saved.data.map((s) => (
              <span key={s.id} className="inline-flex items-center gap-1 rounded-full bg-accent-50 px-3 py-1 text-sm text-accent-700">
                <button type="button" onClick={() => applySaved(s)} className="font-semibold">{s.name}</button>
                <button type="button" aria-label="Delete saved filter" onClick={() => api.del(`/v1/report-filters/${s.id}`).then(saved.reload)}><Icon name="x" className="h-3.5 w-3.5" /></button>
              </span>
            ))}
          </div>
        )}
        <div className="space-y-6">
          {Object.entries(groups).map(([g, list]) => (
            <section key={g}>
              <h2 className="mb-2 text-sm font-bold uppercase tracking-wide text-gray-500">{g}</h2>
              <div className="grid gap-3 sm:grid-cols-2 xl:grid-cols-3">
                {list.map((r) => (
                  <button key={r.key} type="button" onClick={() => setSp({ r: r.key })} className="text-left">
                    <Card className="h-full p-4 transition hover:ring-2 hover:ring-brand-200">
                      <p className="font-semibold text-gray-900">{r.name}</p>
                      <p className="mt-0.5 text-sm text-gray-500">{r.description}</p>
                    </Card>
                  </button>
                ))}
              </div>
            </section>
          ))}
        </div>
      </>
    );
  }

  const filters = def.filters || [];
  return (
    <>
      <PageHeader title={def.name} subtitle={def.description}
        actions={(
          <>
            <Button variant="outline" onClick={() => { setSp({}); setReport(null); }}>All reports</Button>
            <Button variant="outline" onClick={() => setSaveOpen(true)}>Save filter</Button>
            {cat.data.can_export && (
              <>
                <Button variant="outline" loading={exporting === 'csv'} onClick={() => exportAs('csv')}>CSV</Button>
                <Button loading={exporting === 'pdf'} onClick={() => exportAs('pdf')}>PDF</Button>
              </>
            )}
          </>
        )} />
      <Card className="mb-4 p-4">
        <div className="grid gap-3 md:grid-cols-2 xl:grid-cols-6">
          {filters.includes('date') && (
            <>
              <Select label="Period" value={f.preset} onChange={(e) => choosePreset(e.target.value)}>
                {presets.map((p) => <option key={p.key} value={p.key}>{p.label}</option>)}
                <option value="custom">Custom dates</option>
              </Select>
              <Input label="From" type="date" value={f.from} max={f.to} onChange={(e) => setF({ ...f, from: e.target.value, preset: 'custom' })} />
              <Input label="To" type="date" value={f.to} min={f.from} onChange={(e) => setF({ ...f, to: e.target.value, preset: 'custom' })} />
            </>
          )}
          {filters.includes('location') && (
            <Select label="Location" value={f.location_id} onChange={(e) => setF({ ...f, location_id: e.target.value })}>
              <option value="">All my locations</option>
              {((me && me.locations) || []).map((l) => <option key={l.id} value={l.id}>{l.name}</option>)}
            </Select>
          )}
          {filters.includes('category') && (
            <Select label="Category" value={f.category_id} onChange={(e) => setF({ ...f, category_id: e.target.value })}>
              <option value="">All categories</option>
              {categories.map((c) => <option key={c.id} value={c.id}>{c.name}</option>)}
            </Select>
          )}
          <div className="flex items-end"><Button variant="outline" className="w-full" loading={loading} onClick={run}><Icon name="refresh" className="h-4 w-4" /> Refresh</Button></div>
        </div>
      </Card>
      {error && <Alert className="mb-4">{error}</Alert>}
      {loading && !report && <div className="grid h-48 place-items-center text-brand"><Spinner className="h-8 w-8" /></div>}
      {report && (
        <>
          {(report.notes || []).length > 0 && (
            <div className="mb-3 space-y-1">{report.notes.map((n) => <Alert key={n} tone="blue">{n}</Alert>)}</div>
          )}
          {report.truncated && <Alert tone="gold" className="mb-3">Only the first rows are shown. Narrow the filters or export the full report.</Alert>}
          {def.key === 'hourly_heatmap' ? <Heatmap report={report} /> : <ReportTable report={report} />}
          <p className="mt-2 text-xs text-gray-500">
            <Badge tone="gray">{report.rows.length} rows</Badge> Generated {dateTime(report.generated_at)}
          </p>
        </>
      )}
      <Modal open={saveOpen} title="Save these filters" onClose={() => setSaveOpen(false)}
        footer={<><Button variant="outline" onClick={() => setSaveOpen(false)}>Cancel</Button><Button disabled={!saveName.trim()} onClick={saveFilter}>Save</Button></>}>
        <Input label="Name" value={saveName} onChange={(e) => setSaveName(e.target.value)} placeholder="e.g. Accra last month" autoFocus />
      </Modal>
    </>
  );
}
