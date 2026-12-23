// Lightweight SVG/HTML charts (no chart library: keeps the bundle small and CSP-safe).
// One series per chart in brand green; magnitude uses a single green ramp. Text uses
// gray text tokens, never the series colour. Every plot has a hover tooltip.
import { useEffect, useMemo, useRef, useState } from 'react';
import { cedis, cedisShort, number } from '../lib/money';

const GREEN = '#1B7A3A';
// Sequential ramp (light → dark) for heatmaps and meters.
export const RAMP = ['#EEF7F1', '#CBE8D4', '#97CFAA', '#5BAF7A', '#2E8B4E', '#1B7A3A', '#10532A'];

/** Measured width of a container so SVG text stays at its real pixel size. */
function useWidth(initial = 640) {
  const ref = useRef(null);
  const [w, setW] = useState(initial);
  useEffect(() => {
    if (!ref.current || typeof ResizeObserver === 'undefined') return undefined;
    const ro = new ResizeObserver(([e]) => setW(Math.max(160, Math.round(e.contentRect.width))));
    ro.observe(ref.current);
    return () => ro.disconnect();
  }, []);
  return [ref, w];
}

/** Round tick values: 0 … ≥max in 3-5 steps of 1/2/2.5/5 × 10^n. */
export function niceTicks(max, count = 4) {
  if (!(max > 0)) return [0, 1];
  const raw = max / count;
  const mag = 10 ** Math.floor(Math.log10(raw));
  const step = [1, 2, 2.5, 5, 10].map((m) => m * mag).find((s) => s >= raw) || raw;
  const ticks = [];
  for (let v = 0; v < max + step * 0.999; v += step) ticks.push(Math.round(v));
  return ticks;
}

const dayLabel = (date, long) => new Date(date + 'T00:00:00').toLocaleDateString('en-GB', long ? { weekday: 'short', day: 'numeric', month: 'short' } : { weekday: 'short' });
const shortDate = (date) => new Date(date + 'T00:00:00').toLocaleDateString('en-GB', { day: 'numeric', month: 'short' });

/**
 * Sales over time: one green line + soft area, a value axis with light gridlines,
 * and a crosshair tooltip. points = [{ date: 'YYYY-MM-DD', amount: pesewas, transactions }]
 */
export function TrendChart({ points, height = 220, label = 'Sales over time', format = cedis, axisFormat = cedisShort, countLabel = 'sales' }) {
  const [ref, W] = useWidth();
  const [hover, setHover] = useState(null);
  const H = height;
  const pad = { l: 56, r: 16, t: 12, b: 28 };
  const geo = useMemo(() => {
    if (!points.length) return null;
    const ticks = niceTicks(Math.max(1, ...points.map((p) => p.amount)));
    const top = ticks[ticks.length - 1] || 1;
    const iw = W - pad.l - pad.r;
    const step = points.length > 1 ? iw / (points.length - 1) : 0;
    const x = (i) => pad.l + (points.length > 1 ? i * step : iw / 2);
    const y = (v) => pad.t + (H - pad.t - pad.b) * (1 - v / top);
    const c = points.map((p, i) => [x(i), y(Math.max(0, p.amount))]);
    const line = c.map(([cx, cy], i) => `${i ? 'L' : 'M'}${cx.toFixed(1)},${cy.toFixed(1)}`).join(' ');
    const area = `${line} L${c[c.length - 1][0]},${H - pad.b} L${c[0][0]},${H - pad.b} Z`;
    // Thin the x labels so they never collide (≈ 56 px per label).
    const every = Math.max(1, Math.ceil(points.length / Math.max(2, Math.floor(iw / 56))));
    return { ticks, y, c, line, area, every, step };
  }, [points, W, H]);

  if (!geo) return <div ref={ref} className="grid h-24 place-items-center text-sm text-gray-500">No sales in this period.</div>;
  const long = points.length <= 8;

  const onMove = (e) => {
    const r = e.currentTarget.getBoundingClientRect();
    const px = ((e.clientX - r.left) / r.width) * W;
    let best = 0;
    geo.c.forEach(([cx], i) => { if (Math.abs(cx - px) < Math.abs(geo.c[best][0] - px)) best = i; });
    setHover(best);
  };

  return (
    <div ref={ref} className="relative">
      <svg width={W} height={H} className="block max-w-full" role="img" aria-label={label}
           onMouseMove={onMove} onMouseLeave={() => setHover(null)}>
        {geo.ticks.map((t) => (
          <g key={t}>
            <line x1={pad.l} x2={W - pad.r} y1={geo.y(t)} y2={geo.y(t)} stroke="#EEF0F2" />
            <text x={pad.l - 8} y={geo.y(t) + 4} textAnchor="end" fontSize="11" className="fill-gray-500">{axisFormat(t)}</text>
          </g>
        ))}
        <path d={geo.area} fill={GREEN} fillOpacity="0.08" />
        <path d={geo.line} fill="none" stroke={GREEN} strokeWidth="2" strokeLinejoin="round" strokeLinecap="round" />
        {geo.c.map(([cx, cy], i) => (
          <g key={points[i].date}>
            {(points.length <= 14 || hover === i) && <circle cx={cx} cy={cy} r={hover === i ? 5 : 4} fill={GREEN} stroke="#fff" strokeWidth="2" />}
            {i % geo.every === 0 && (
              <text x={cx} y={H - 8} textAnchor={i === 0 && points.length > 1 ? 'start' : i === points.length - 1 && points.length > 1 ? 'end' : 'middle'}
                    fontSize="11" className="fill-gray-500">
                {long ? dayLabel(points[i].date) : shortDate(points[i].date)}
              </text>
            )}
          </g>
        ))}
        {hover !== null && <line x1={geo.c[hover][0]} x2={geo.c[hover][0]} y1={pad.t} y2={H - pad.b} stroke="#9CA3AF" strokeDasharray="3 3" pointerEvents="none" />}
      </svg>
      {hover !== null && (
        <div className="pointer-events-none absolute z-10 rounded-md bg-gray-900 px-2.5 py-1.5 text-xs text-white shadow-lg"
             style={{ left: Math.min(Math.max(geo.c[hover][0], 70), W - 70), top: Math.max(0, geo.c[hover][1] - 52), transform: 'translateX(-50%)' }}>
          <p className="font-semibold">{dayLabel(points[hover].date, true)}</p>
          <p>{format(points[hover].amount)}{points[hover].transactions !== undefined ? ` · ${number(points[hover].transactions)} ${countLabel}` : ''}</p>
        </div>
      )}
    </div>
  );
}

/** Small single-colour bar sparkline for KPI cards (needs ≥ 2 values to mean anything). */
export function MiniBars({ values, labels = [], color = GREEN, className = 'h-9 w-16' }) {
  if (!values || values.length < 2) return null;
  const max = Math.max(1, ...values);
  const gap = 2;
  const w = (64 - gap * (values.length - 1)) / values.length;
  return (
    <svg viewBox="0 0 64 36" className={className} role="img" aria-label={labels.length ? labels.map((l, i) => `${l}: ${values[i]}`).join(', ') : undefined}>
      {values.map((v, i) => {
        const h = Math.max(2, (v / max) * 34);
        return (
          <rect key={i} x={i * (w + gap)} y={36 - h} width={w} height={h} rx="1.5" fill={color} fillOpacity={i === values.length - 1 ? 1 : 0.45}>
            <title>{labels[i] ? `${labels[i]}: ${number(v)}` : number(v)}</title>
          </rect>
        );
      })}
    </svg>
  );
}

/** Thin sparkline under the total-sales figure (gold on green). */
export function Sparkline({ values, className = 'h-6 w-full' }) {
  if (!values || values.length < 2) return null;
  const max = Math.max(1, ...values);
  const min = Math.min(...values, 0);
  const pts = values.map((v, i) => `${(i / Math.max(1, values.length - 1)) * 100},${22 - ((v - min) / (max - min || 1)) * 20}`).join(' ');
  return (
    <svg viewBox="0 0 100 24" preserveAspectRatio="none" className={className} aria-hidden="true">
      <polyline points={pts} fill="none" stroke="#e4c253" strokeWidth="1.8" vectorEffect="non-scaling-stroke" />
    </svg>
  );
}

/** Part-of-whole meter: e.g. stock lines in stock vs at/below reorder vs out. */
export function Meter({ parts, className = '' }) {
  const total = parts.reduce((a, p) => a + p.value, 0);
  if (!total) return null;
  return (
    <div className={className}>
      <div className="flex h-2.5 w-full gap-0.5 overflow-hidden rounded-full bg-gray-100">
        {parts.filter((p) => p.value > 0).map((p) => (
          <span key={p.label} title={`${p.label}: ${number(p.value)}`} style={{ width: `${(p.value / total) * 100}%`, background: p.color }} className="h-full first:rounded-l-full last:rounded-r-full" />
        ))}
      </div>
      <ul className="mt-1.5 flex flex-wrap gap-x-3 gap-y-0.5 text-xs text-gray-600">
        {parts.map((p) => (
          <li key={p.label} className="inline-flex items-center gap-1"><span className="h-2 w-2 rounded-sm" style={{ background: p.color }} />{p.label} {number(p.value)}</li>
        ))}
      </ul>
    </div>
  );
}

/**
 * Ranked horizontal bars (best sellers, branch comparison, payment mix).
 * items = [{ key, label, value, sub? }] — value drives length; labels and values are text.
 */
export function BarList({ items, format = cedis, max: maxProp, empty = 'Nothing to show for this period.', negativeLabel }) {
  const [hover, setHover] = useState(null);
  if (!items.length) return <p className="py-6 text-center text-sm text-gray-500">{empty}</p>;
  const max = maxProp || Math.max(1, ...items.map((i) => Math.abs(i.value)));
  return (
    <ul className="space-y-2.5">
      {items.map((it, i) => (
        <li key={it.key ?? it.label} onMouseEnter={() => setHover(i)} onMouseLeave={() => setHover(null)}
            className={`rounded-md px-1 py-0.5 ${hover === i ? 'bg-gray-50' : ''}`}>
          <div className="flex items-baseline justify-between gap-3 text-sm">
            <span className="min-w-0 truncate text-gray-800" title={it.label}>{it.label}</span>
            <span className="shrink-0 font-semibold tabular-nums text-gray-900">{format(it.value)}</span>
          </div>
          <div className="mt-1 h-2 w-full rounded-full bg-gray-100">
            <div className="h-2 rounded-full" title={`${it.label}: ${format(it.value)}${it.sub ? ` · ${it.sub}` : ''}`}
                 style={{ width: `${Math.max(1.5, (Math.abs(it.value) / max) * 100)}%`, background: it.value < 0 ? '#B42318' : GREEN, opacity: hover === null || hover === i ? 1 : 0.55 }} />
          </div>
          {it.sub && <p className="mt-0.5 text-xs text-gray-500">{it.sub}{it.value < 0 && negativeLabel ? ` · ${negativeLabel}` : ''}</p>}
        </li>
      ))}
    </ul>
  );
}

/** Weekday × hour heatmap on the single green ramp, with a hover readout and a scale key. */
export function Heatmap({ rows, hours, format = cedis }) {
  const [hover, setHover] = useState(null);
  const max = Math.max(1, ...rows.flatMap((r) => hours.map((h) => r['h' + h] || 0)));
  const shade = (v) => (v <= 0 ? '#F7F8F9' : RAMP[Math.min(RAMP.length - 1, 1 + Math.floor((v / max) * (RAMP.length - 1.001)))]);
  return (
    <div>
      <div className="overflow-x-auto">
        <table className="w-full border-separate" style={{ borderSpacing: 2 }}>
          <thead>
            <tr>
              <th className="w-10" />
              {hours.map((h) => <th key={h} className="text-center text-[10px] font-medium text-gray-500">{String(h).padStart(2, '0')}</th>)}
            </tr>
          </thead>
          <tbody>
            {rows.map((r) => (
              <tr key={r.day}>
                <th className="pr-1 text-left text-xs font-medium text-gray-600">{r.day.slice(0, 3)}</th>
                {hours.map((h) => {
                  const v = r['h' + h] || 0;
                  return (
                    <td key={h} className="h-6 min-w-[18px] rounded-[3px]" style={{ background: shade(v), outline: hover && hover.day === r.day && hover.h === h ? '2px solid #111827' : 'none' }}
                        onMouseEnter={() => setHover({ day: r.day, h, v })} onMouseLeave={() => setHover(null)}
                        title={`${r.day} ${String(h).padStart(2, '0')}:00 · ${format(v)}`} />
                  );
                })}
              </tr>
            ))}
          </tbody>
        </table>
      </div>
      <div className="mt-2 flex flex-wrap items-center justify-between gap-2 text-xs text-gray-600">
        <span className="min-h-[1rem]">{hover ? `${hover.day} ${String(hover.h).padStart(2, '0')}:00–${String(hover.h + 1).padStart(2, '0')}:00 · ${format(hover.v)}` : 'Hover a cell for the takings in that hour.'}</span>
        <span className="inline-flex items-center gap-1">Less {RAMP.slice(1).map((c) => <span key={c} className="h-3 w-4 rounded-sm" style={{ background: c }} />)} More</span>
      </div>
    </div>
  );
}
