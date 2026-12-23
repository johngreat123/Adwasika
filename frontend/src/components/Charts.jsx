// Lightweight SVG charts (no chart library: keeps the bundle small and CSP-safe).
import { useMemo, useState } from 'react';
import { cedis } from '../lib/money';

/** 7-day sales trend: green area + gold line with dots, like the mockup. */
export function TrendChart({ points, height = 150 }) {
  const [hover, setHover] = useState(null);
  const W = 640;
  const H = height;
  const pad = { l: 8, r: 8, t: 14, b: 24 };
  const { path, area, coords } = useMemo(() => {
    const vals = points.map((p) => p.amount);
    const max = Math.max(1, ...vals);
    const min = Math.min(0, ...vals);
    const step = (W - pad.l - pad.r) / Math.max(1, points.length - 1);
    const y = (v) => pad.t + (H - pad.t - pad.b) * (1 - (v - min) / (max - min || 1));
    const c = points.map((p, i) => [pad.l + i * step, y(p.amount)]);
    const d = c.map(([x, yy], i) => `${i ? 'L' : 'M'}${x.toFixed(1)},${yy.toFixed(1)}`).join(' ');
    const a = `${d} L${c[c.length - 1][0]},${H - pad.b} L${c[0][0]},${H - pad.b} Z`;
    return { path: d, area: a, coords: c };
  }, [points, H]);
  if (!points.length) return null;
  return (
    <div className="relative">
      <svg viewBox={`0 0 ${W} ${H}`} className="h-auto w-full" role="img" aria-label="Sales over the last 7 days">
        <defs>
          <linearGradient id="trendFill" x1="0" x2="0" y1="0" y2="1">
            <stop offset="0%" stopColor="#1B7A3A" stopOpacity=".18" />
            <stop offset="100%" stopColor="#1B7A3A" stopOpacity="0" />
          </linearGradient>
        </defs>
        <path d={area} fill="url(#trendFill)" />
        <path d={path} fill="none" stroke="#D4A72C" strokeWidth="2.5" strokeLinejoin="round" />
        {coords.map(([x, yy], i) => (
          <g key={points[i].date} onMouseEnter={() => setHover(i)} onMouseLeave={() => setHover(null)}>
            <circle cx={x} cy={yy} r="10" fill="transparent" />
            <circle cx={x} cy={yy} r={hover === i ? 5 : 3.5} fill={i % 2 ? '#D4A72C' : '#1B7A3A'} stroke="#fff" strokeWidth="1.5" />
            <text x={x} y={H - 6} textAnchor="middle" className="fill-gray-400" fontSize="11">
              {new Date(points[i].date + 'T00:00:00').toLocaleDateString('en-GB', { weekday: 'short' })}
            </text>
          </g>
        ))}
      </svg>
      {hover !== null && (
        <div className="pointer-events-none absolute -translate-x-1/2 rounded-md bg-gray-900 px-2 py-1 text-xs text-white shadow"
             style={{ left: `${(coords[hover][0] / W) * 100}%`, top: `${(coords[hover][1] / H) * 100 - 28}%` }}>
          {cedis(points[hover].amount)} · {points[hover].transactions} sales
        </div>
      )}
    </div>
  );
}

/** Small bar sparkline for KPI cards. */
export function MiniBars({ values, color = '#1B7A3A', className = 'h-9 w-14' }) {
  const max = Math.max(1, ...values);
  const w = 56 / values.length;
  return (
    <svg viewBox="0 0 56 36" className={className} aria-hidden="true">
      {values.map((v, i) => {
        const h = Math.max(3, (v / max) * 34);
        return <rect key={i} x={i * w + 1} y={36 - h} width={w - 3} height={h} rx="1.5" fill={i === values.length - 1 ? color : '#D4A72C'} />;
      })}
    </svg>
  );
}

/** Thin zig-zag sparkline under the total-sales figure (white on green). */
export function Sparkline({ values, className = 'h-6 w-full' }) {
  const max = Math.max(1, ...values);
  const min = Math.min(...values, 0);
  const pts = values.map((v, i) => `${(i / Math.max(1, values.length - 1)) * 100},${22 - ((v - min) / (max - min || 1)) * 20}`).join(' ');
  return (
    <svg viewBox="0 0 100 24" preserveAspectRatio="none" className={className} aria-hidden="true">
      <polyline points={pts} fill="none" stroke="#e4c253" strokeWidth="1.8" vectorEffect="non-scaling-stroke" />
    </svg>
  );
}
