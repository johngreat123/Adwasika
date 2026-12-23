// Search-as-you-type product picker plus an editable line list, used by stock adjustments
// and transfers. Scanning a barcode into the box and pressing Enter adds the product.
import { useEffect, useState } from 'react';
import { api } from '../lib/api';
import { qty as fmtQty } from '../lib/money';
import { useDebounced } from './kit';
import Icon from './Icon';

export function ProductSearch({ onPick, locationId, placeholder = 'Search or scan a product…' }) {
  const [q, setQ] = useState('');
  const [rows, setRows] = useState([]);
  const [open, setOpen] = useState(false);
  const dq = useDebounced(q, 250);
  useEffect(() => {
    let alive = true;
    if (dq.trim().length < 2) { setRows([]); return undefined; }
    api.get('/v1/products', { q: dq.trim(), per_page: 8, location_id: locationId || undefined })
      .then((r) => alive && setRows(r.data)).catch(() => alive && setRows([]));
    return () => { alive = false; };
  }, [dq, locationId]);
  const pick = (p) => { onPick(p); setQ(''); setRows([]); setOpen(false); };
  const onKey = async (e) => {
    if (e.key !== 'Enter') return;
    e.preventDefault();
    const code = q.trim();
    if (!code) return;
    try {
      const r = await api.get('/v1/products/lookup', { barcode: code, location_id: locationId || undefined });
      pick(r.data);
    } catch {
      if (rows[0]) pick(rows[0]);
    }
  };
  return (
    <div className="relative">
      <span className="pointer-events-none absolute inset-y-0 left-3 grid place-items-center text-gray-400"><Icon name="search" className="h-4 w-4" /></span>
      <input value={q} onChange={(e) => { setQ(e.target.value); setOpen(true); }} onKeyDown={onKey} onFocus={() => setOpen(true)}
        onBlur={() => setTimeout(() => setOpen(false), 150)} placeholder={placeholder}
        className="h-11 w-full rounded-lg border border-gray-300 bg-white pl-9 pr-3 text-sm outline-none focus:border-brand focus:ring-4 focus:ring-brand-100" />
      {open && rows.length > 0 && (
        <ul className="absolute z-20 mt-1 max-h-64 w-full overflow-y-auto rounded-lg border border-gray-200 bg-white py-1 shadow-lg">
          {rows.map((p) => (
            <li key={p.id}>
              <button type="button" onMouseDown={(e) => e.preventDefault()} onClick={() => pick(p)} className="flex w-full items-center justify-between gap-3 px-3 py-2 text-left text-sm hover:bg-brand-50">
                <span><span className="font-medium">{p.name}</span> <span className="text-xs text-gray-500">{p.sku}</span></span>
                {p.stock !== undefined && p.stock !== null && <span className="text-xs text-gray-500">{fmtQty(p.stock)} in stock</span>}
              </button>
            </li>
          ))}
        </ul>
      )}
    </div>
  );
}

/**
 * lines: [{ product_id, name, sku, unit, qty, stock? }]
 * qtyLabel: column title; signed: allow negative numbers (adjustments).
 */
export function LineEditor({ lines, onChange, qtyLabel = 'Quantity', signed = false, errors = {}, errorPrefix = 'items' }) {
  const update = (i, v) => onChange(lines.map((l, j) => (j === i ? { ...l, qty: v } : l)));
  const remove = (i) => onChange(lines.filter((_, j) => j !== i));
  if (lines.length === 0) return <p className="rounded-lg border border-dashed border-gray-300 p-4 text-center text-sm text-gray-500">No products added yet.</p>;
  return (
    <div className="overflow-hidden rounded-lg border border-gray-200">
      <table className="min-w-full text-sm">
        <thead className="bg-gray-50 text-xs uppercase text-gray-500">
          <tr><th className="px-3 py-2 text-left">Product</th><th className="px-3 py-2 text-right">On hand</th><th className="px-3 py-2 text-right">{qtyLabel}</th><th /></tr>
        </thead>
        <tbody className="divide-y divide-gray-100">
          {lines.map((l, i) => (
            <tr key={l.product_id}>
              <td className="px-3 py-2"><p className="font-medium">{l.name}</p><p className="text-xs text-gray-500">{l.sku}</p></td>
              <td className="px-3 py-2 text-right tabular-nums text-gray-600">{l.stock !== undefined && l.stock !== null ? fmtQty(l.stock) : '—'}</td>
              <td className="px-3 py-2 text-right">
                <input value={l.qty} onChange={(e) => update(i, e.target.value)} inputMode="decimal" required
                  pattern={signed ? '-?\\d+(\\.\\d{1,3})?' : '\\d+(\\.\\d{1,3})?'}
                  className={`h-9 w-28 rounded-md border px-2 text-right tabular-nums ${errors[`${errorPrefix}.${i}.qty`] || errors[`${errorPrefix}.${i}.qty_change`] ? 'border-red-400' : 'border-gray-300'}`} />
                {(errors[`${errorPrefix}.${i}.qty`] || errors[`${errorPrefix}.${i}.qty_change`]) && <p className="text-xs text-red-600">{errors[`${errorPrefix}.${i}.qty`] || errors[`${errorPrefix}.${i}.qty_change`]}</p>}
              </td>
              <td className="px-2"><button type="button" onClick={() => remove(i)} className="rounded p-1 text-gray-400 hover:bg-gray-100 hover:text-red-600" aria-label="Remove"><Icon name="x" className="h-4 w-4" /></button></td>
            </tr>
          ))}
        </tbody>
      </table>
    </div>
  );
}

export const addLine = (lines, p, defaultQty = '1') => (lines.some((l) => l.product_id === p.id)
  ? lines
  : [...lines, { product_id: p.id, name: p.name, sku: p.sku, unit: p.unit, stock: p.stock ?? null, qty: defaultQty }]);
