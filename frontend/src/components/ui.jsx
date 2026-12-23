import { forwardRef } from 'react';
import Icon from './Icon';

const cx = (...c) => c.filter(Boolean).join(' ');
export { cx };

export function Button({ variant = 'primary', size = 'md', loading, className, children, ...rest }) {
  const v = {
    primary: 'bg-brand text-white hover:bg-brand-700 focus-visible:ring-brand-300',
    accent: 'bg-accent text-white hover:bg-accent-500 focus-visible:ring-accent-200',
    outline: 'border border-gray-300 bg-white text-gray-800 hover:bg-gray-50 focus-visible:ring-gray-200',
    ghost: 'text-gray-700 hover:bg-gray-100 focus-visible:ring-gray-200',
    danger: 'bg-red-600 text-white hover:bg-red-700 focus-visible:ring-red-200',
  }[variant];
  const s = { sm: 'h-8 px-3 text-sm', md: 'h-10 px-4 text-sm', lg: 'h-12 px-5 text-base' }[size];
  return (
    <button
      className={cx('inline-flex items-center justify-center gap-2 rounded-lg font-semibold transition focus:outline-none focus-visible:ring-4 disabled:cursor-not-allowed disabled:opacity-60', v, s, className)}
      disabled={loading || rest.disabled}
      {...rest}
    >
      {loading && <Spinner className="h-4 w-4" />}
      {children}
    </button>
  );
}

export const Input = forwardRef(function Input({ label, error, hint, className, id, ...rest }, ref) {
  const inputId = id || rest.name;
  return (
    <label className="block" htmlFor={inputId}>
      {label && <span className="mb-1 block text-sm font-medium text-gray-700">{label}</span>}
      <input
        ref={ref}
        id={inputId}
        className={cx('h-11 w-full rounded-lg border bg-white px-3 text-sm outline-none transition focus:ring-4',
          error ? 'border-red-400 focus:ring-red-100' : 'border-gray-300 focus:border-brand focus:ring-brand-100', className)}
        aria-invalid={Boolean(error)}
        {...rest}
      />
      {error ? <span className="mt-1 block text-xs text-red-600">{error}</span> : hint ? <span className="mt-1 block text-xs text-gray-500">{hint}</span> : null}
    </label>
  );
});

export function Card({ className, children, ...rest }) {
  return <div className={cx('rounded-xl bg-white shadow-card', className)} {...rest}>{children}</div>;
}

export function Badge({ tone = 'gray', children, className }) {
  const t = {
    green: 'bg-brand-50 text-brand-700 ring-brand-200',
    solidGreen: 'bg-brand text-white ring-brand',
    gold: 'bg-accent-50 text-accent-700 ring-accent-200',
    red: 'bg-red-50 text-red-700 ring-red-200',
    gray: 'bg-gray-100 text-gray-700 ring-gray-200',
    blue: 'bg-blue-50 text-blue-700 ring-blue-200',
  }[tone];
  return <span className={cx('inline-flex items-center gap-1 rounded-md px-2 py-0.5 text-xs font-semibold ring-1 ring-inset', t, className)}>{children}</span>;
}

export function Spinner({ className = 'h-5 w-5' }) {
  return (
    <svg className={cx('animate-spin', className)} viewBox="0 0 24 24" fill="none" aria-hidden="true">
      <circle cx="12" cy="12" r="10" stroke="currentColor" strokeOpacity=".25" strokeWidth="4" />
      <path d="M22 12a10 10 0 00-10-10" stroke="currentColor" strokeWidth="4" strokeLinecap="round" />
    </svg>
  );
}

export function Alert({ tone = 'red', children, className }) {
  const t = { red: 'bg-red-50 text-red-800 border-red-200', green: 'bg-brand-50 text-brand-800 border-brand-200', gold: 'bg-accent-50 text-accent-700 border-accent-200', blue: 'bg-blue-50 text-blue-800 border-blue-200' }[tone];
  return (
    <div role="alert" className={cx('flex items-start gap-2 rounded-lg border px-3 py-2 text-sm', t, className)}>
      <Icon name={tone === 'green' ? 'check' : 'alert'} className="mt-0.5 h-4 w-4 shrink-0" />
      <div>{children}</div>
    </div>
  );
}

export function PageHeader({ title, subtitle, actions }) {
  return (
    <div className="mb-6 flex flex-wrap items-end justify-between gap-3">
      <div>
        <h1 className="text-2xl font-bold tracking-tight text-gray-900">{title}</h1>
        {subtitle && <p className="mt-0.5 text-sm text-gray-500">{subtitle}</p>}
      </div>
      {actions && <div className="flex items-center gap-2">{actions}</div>}
    </div>
  );
}

export function Empty({ title, children }) {
  return (
    <div className="rounded-xl border border-dashed border-gray-300 bg-white p-8 text-center">
      <p className="font-semibold text-gray-800">{title}</p>
      {children && <div className="mt-1 text-sm text-gray-500">{children}</div>}
    </div>
  );
}
