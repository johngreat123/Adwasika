// Shared building blocks for the management pages: modal, form fields, tables, pager,
// data-loading hook and toasts. Everything stays dependency-free and Tailwind-only.
import { forwardRef, useCallback, useEffect, useRef, useState } from 'react';
import { create } from 'zustand';
import { Alert, Button, cx, Spinner } from './ui';
import Icon from './Icon';
import { isStreamConnected, onChange } from '../lib/live';

/* ------------------------------------------------------------------ data */

/** const { data, meta, error, loading, reload } = useApi(() => api.get(...), [deps]) */
export function useApi(fn, deps = []) {
  const [state, setState] = useState({ data: null, meta: null, error: null, loading: true });
  const fnRef = useRef(fn);
  fnRef.current = fn;
  const seq = useRef(0);
  const reload = useCallback(() => {
    const n = ++seq.current;
    setState((s) => ({ ...s, loading: true, error: null }));
    return fnRef.current()
      .then((r) => { if (n === seq.current) setState({ data: r.data, meta: r.meta || null, error: null, loading: false }); return r; })
      .catch((e) => { if (n === seq.current) setState((s) => ({ ...s, error: e.message, loading: false })); });
  }, []);
  // eslint-disable-next-line react-hooks/exhaustive-deps
  useEffect(() => { reload(); }, deps);
  // Refetch quietly whenever data is changed anywhere in the app (this tab or another).
  useEffect(() => onChange(() => { reload(); }), [reload]);
  return { ...state, reload };
}

/**
 * Keep a screen fresh: refetch after any change in the app (any tab), when the window
 * regains focus, and every `interval` ms for changes made on other devices (tills).
 */
export function useLive(reload, interval = 30000) {
  const ref = useRef(reload);
  ref.current = reload;
  useEffect(() => {
    const run = () => ref.current();
    const off = onChange(run);
    const vis = () => { if (document.visibilityState === 'visible') run(); };
    document.addEventListener('visibilitychange', vis);
    window.addEventListener('focus', run);
    // Polling is the fallback for changes on other devices; the live stream (lib/sse.js) makes it unneeded.
    const t = setInterval(() => { if (document.visibilityState === 'visible' && !isStreamConnected()) run(); }, interval);
    return () => { off(); document.removeEventListener('visibilitychange', vis); window.removeEventListener('focus', run); clearInterval(t); };
  }, [interval]);
}

/** Debounced value for search boxes. */
export function useDebounced(value, ms = 300) {
  const [v, setV] = useState(value);
  useEffect(() => { const t = setTimeout(() => setV(value), ms); return () => clearTimeout(t); }, [value, ms]);
  return v;
}

/* ------------------------------------------------------------------ toasts */

const useToasts = create((set) => ({
  items: [],
  push: (tone, text) => {
    const id = Math.random().toString(36).slice(2);
    set((s) => ({ items: [...s.items, { id, tone, text }] }));
    setTimeout(() => set((s) => ({ items: s.items.filter((i) => i.id !== id) })), 4500);
  },
}));

export const toast = {
  ok: (text) => useToasts.getState().push('green', text),
  error: (text) => useToasts.getState().push('red', text),
};

export function Toaster() {
  const items = useToasts((s) => s.items);
  return (
    <div className="pointer-events-none fixed bottom-4 right-4 z-[60] flex w-80 flex-col gap-2" aria-live="polite">
      {items.map((t) => (
        <div key={t.id} className={cx('pointer-events-auto rounded-lg px-4 py-3 text-sm font-medium text-white shadow-lg', t.tone === 'green' ? 'bg-brand' : 'bg-red-600')}>
          {t.text}
        </div>
      ))}
    </div>
  );
}

/* ------------------------------------------------------------------ modal */

export function Modal({ open, title, subtitle, onClose, children, footer, wide }) {
  useEffect(() => {
    if (!open) return undefined;
    const esc = (e) => e.key === 'Escape' && onClose && onClose();
    window.addEventListener('keydown', esc);
    return () => window.removeEventListener('keydown', esc);
  }, [open, onClose]);
  if (!open) return null;
  return (
    <div className="fixed inset-0 z-50 flex items-start justify-center overflow-y-auto bg-black/40 p-4 sm:items-center" role="dialog" aria-modal="true">
      <div className={cx('w-full rounded-xl bg-white shadow-xl', wide ? 'max-w-3xl' : 'max-w-lg')}>
        <div className="flex items-start justify-between gap-4 border-b border-gray-100 px-6 py-4">
          <div>
            <h2 className="text-lg font-bold text-gray-900">{title}</h2>
            {subtitle && <p className="text-sm text-gray-500">{subtitle}</p>}
          </div>
          <button type="button" onClick={onClose} className="rounded-lg p-1 text-gray-500 hover:bg-gray-100" aria-label="Close"><Icon name="x" /></button>
        </div>
        <div className="px-6 py-5">{children}</div>
        {footer && <div className="flex justify-end gap-2 border-t border-gray-100 px-6 py-4">{footer}</div>}
      </div>
    </div>
  );
}

/**
 * A modal form with standard submit/cancel, error banner and field errors.
 * onSubmit must return a promise; on ApiError the field errors are shown.
 */
export function FormModal({ open, title, subtitle, onClose, onSubmit, submitLabel = 'Save', danger, wide, children }) {
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState(null);
  const [fieldErrors, setFieldErrors] = useState({});
  useEffect(() => { if (open) { setError(null); setFieldErrors({}); } }, [open]);
  const submit = async (ev) => {
    ev.preventDefault();
    setBusy(true); setError(null); setFieldErrors({});
    try {
      await onSubmit();
    } catch (e) {
      if (e && e.code === 'STEP_UP_CANCELLED') { setBusy(false); return; }
      setError(e.message || 'Something went wrong.');
      if (e.fieldErrors) setFieldErrors(e.fieldErrors());
    } finally {
      setBusy(false);
    }
  };
  return (
    <Modal open={open} title={title} subtitle={subtitle} onClose={onClose} wide={wide}>
      <form onSubmit={submit} className="space-y-4">
        {error && <Alert>{error}</Alert>}
        {typeof children === 'function' ? children(fieldErrors) : children}
        <div className="flex justify-end gap-2 pt-2">
          <Button type="button" variant="outline" onClick={onClose}>Cancel</Button>
          <Button type="submit" variant={danger ? 'danger' : 'primary'} loading={busy}>{submitLabel}</Button>
        </div>
      </form>
    </Modal>
  );
}

/** Simple confirm dialog with an optional reason box. */
export function ConfirmModal({ open, title, message, confirmLabel = 'Confirm', danger, askReason, reasonLabel = 'Reason', onConfirm, onClose }) {
  const [reason, setReason] = useState('');
  useEffect(() => { if (open) setReason(''); }, [open]);
  return (
    <FormModal open={open} title={title} onClose={onClose} submitLabel={confirmLabel} danger={danger}
      onSubmit={async () => { await onConfirm(reason); onClose(); }}>
      {message && <p className="text-sm text-gray-600">{message}</p>}
      {askReason && <Textarea label={reasonLabel} value={reason} onChange={(e) => setReason(e.target.value)} required minLength={3} rows={3} />}
    </FormModal>
  );
}

/* ------------------------------------------------------------------ fields */

export const Select = forwardRef(function Select({ label, error, hint, className, children, id, ...rest }, ref) {
  const sid = id || rest.name;
  return (
    <label className="block" htmlFor={sid}>
      {label && <span className="mb-1 block text-sm font-medium text-gray-700">{label}</span>}
      <select ref={ref} id={sid}
        className={cx('h-11 w-full rounded-lg border bg-white px-3 text-sm outline-none transition focus:ring-4',
          error ? 'border-red-400 focus:ring-red-100' : 'border-gray-300 focus:border-brand focus:ring-brand-100', className)}
        {...rest}>
        {children}
      </select>
      {error ? <span className="mt-1 block text-xs text-red-600">{error}</span> : hint ? <span className="mt-1 block text-xs text-gray-500">{hint}</span> : null}
    </label>
  );
});

export function Textarea({ label, error, hint, className, id, ...rest }) {
  const tid = id || rest.name;
  return (
    <label className="block" htmlFor={tid}>
      {label && <span className="mb-1 block text-sm font-medium text-gray-700">{label}</span>}
      <textarea id={tid}
        className={cx('w-full rounded-lg border bg-white px-3 py-2 text-sm outline-none transition focus:ring-4',
          error ? 'border-red-400 focus:ring-red-100' : 'border-gray-300 focus:border-brand focus:ring-brand-100', className)}
        {...rest} />
      {error ? <span className="mt-1 block text-xs text-red-600">{error}</span> : hint ? <span className="mt-1 block text-xs text-gray-500">{hint}</span> : null}
    </label>
  );
}

export function Checkbox({ label, hint, ...rest }) {
  return (
    <label className="flex items-start gap-2 text-sm">
      <input type="checkbox" className="mt-0.5 h-4 w-4 rounded border-gray-300 text-brand focus:ring-brand" {...rest} />
      <span>
        <span className="font-medium text-gray-800">{label}</span>
        {hint && <span className="block text-xs text-gray-500">{hint}</span>}
      </span>
    </label>
  );
}

export function SearchBox({ value, onChange, placeholder = 'Search…', className }) {
  return (
    <div className={cx('relative', className)}>
      <span className="pointer-events-none absolute inset-y-0 left-3 grid place-items-center text-gray-400"><Icon name="search" className="h-4 w-4" /></span>
      <input type="search" value={value} onChange={(e) => onChange(e.target.value)} placeholder={placeholder}
        className="h-10 w-full rounded-lg border border-gray-300 bg-white pl-9 pr-3 text-sm outline-none focus:border-brand focus:ring-4 focus:ring-brand-100" />
    </div>
  );
}

/* ------------------------------------------------------------------ tables */

/**
 * columns: [{ key, label, render?(row), className?, align? }]
 */
export function Table({ columns, rows, loading, error, empty = 'Nothing here yet.', onRowClick, rowKey = 'id' }) {
  return (
    <div className="overflow-hidden rounded-xl bg-white shadow-card">
      {error && <div className="p-4"><Alert>{error}</Alert></div>}
      <div className="overflow-x-auto">
        <table className="min-w-full divide-y divide-gray-100 text-sm">
          <thead className="bg-gray-50">
            <tr>
              {columns.map((c) => (
                <th key={c.key} scope="col" className={cx('whitespace-nowrap px-4 py-3 text-xs font-semibold uppercase tracking-wide text-gray-500', c.align === 'right' ? 'text-right' : 'text-left')}>{c.label}</th>
              ))}
            </tr>
          </thead>
          <tbody className="divide-y divide-gray-100">
            {loading && !rows && (
              <tr><td colSpan={columns.length} className="px-4 py-10 text-center text-brand"><Spinner className="mx-auto h-6 w-6" /></td></tr>
            )}
            {rows && rows.length === 0 && (
              <tr><td colSpan={columns.length} className="px-4 py-10 text-center text-gray-500">{empty}</td></tr>
            )}
            {rows && rows.map((r, i) => (
              <tr key={r[rowKey] ?? i} onClick={onRowClick ? () => onRowClick(r) : undefined}
                className={cx(onRowClick && 'cursor-pointer hover:bg-brand-50/40')}>
                {columns.map((c) => (
                  <td key={c.key} className={cx('whitespace-nowrap px-4 py-3 text-gray-800', c.align === 'right' && 'text-right tabular-nums', c.className)}>
                    {c.render ? c.render(r) : r[c.key] ?? '—'}
                  </td>
                ))}
              </tr>
            ))}
          </tbody>
        </table>
      </div>
    </div>
  );
}

export function Pager({ meta, onPage }) {
  if (!meta || !meta.pages || meta.pages <= 1) return null;
  const { page, pages, total } = meta;
  return (
    <div className="mt-3 flex items-center justify-between text-sm text-gray-600">
      <span>{total} records · page {page} of {pages}</span>
      <div className="flex gap-2">
        <Button size="sm" variant="outline" disabled={page <= 1} onClick={() => onPage(page - 1)}>Previous</Button>
        <Button size="sm" variant="outline" disabled={page >= pages} onClick={() => onPage(page + 1)}>Next</Button>
      </div>
    </div>
  );
}

export function Tabs({ tabs, value, onChange }) {
  return (
    <div className="mb-4 flex flex-wrap gap-1 border-b border-gray-200">
      {tabs.map((t) => (
        <button key={t.value} type="button" onClick={() => onChange(t.value)}
          className={cx('-mb-px border-b-2 px-4 py-2 text-sm font-semibold transition',
            value === t.value ? 'border-brand text-brand-700' : 'border-transparent text-gray-500 hover:text-gray-800')}>
          {t.label}{t.count != null && <span className="ml-1.5 rounded-full bg-gray-100 px-1.5 text-xs text-gray-600">{t.count}</span>}
        </button>
      ))}
    </div>
  );
}

export function Stat({ label, value, sub, tone }) {
  return (
    <div className="rounded-xl bg-white p-4 shadow-card">
      <p className="text-xs font-semibold uppercase tracking-wide text-gray-500">{label}</p>
      <p className={cx('mt-1 text-2xl font-extrabold', tone === 'gold' ? 'text-accent-600' : tone === 'red' ? 'text-red-600' : 'text-gray-900')}>{value}</p>
      {sub && <p className="mt-0.5 text-xs text-gray-500">{sub}</p>}
    </div>
  );
}

export function KV({ label, children }) {
  return (
    <div>
      <dt className="text-xs font-medium uppercase tracking-wide text-gray-500">{label}</dt>
      <dd className="mt-0.5 text-sm text-gray-900">{children ?? '—'}</dd>
    </div>
  );
}

export async function copyText(text) {
  try {
    await navigator.clipboard.writeText(text);
    toast.ok('Copied to clipboard');
  } catch {
    window.prompt('Copy this:', text);
  }
}
