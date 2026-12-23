import { useEffect, useState } from 'react';
import { NavLink, Outlet, useLocation } from 'react-router-dom';
import Icon from '../components/Icon';
import { cx, Badge } from '../components/ui';
import { useAuth } from '../stores/auth';
import { api } from '../lib/api';
import { useOffline, syncOutbox, startSyncLoop } from '../lib/offline';
import { useLiveStatus } from '../lib/sse';
import { usePageCache } from '../lib/pagecache';

const NAV = [
  { to: '/dashboard', label: 'Dashboard', icon: 'dashboard', perm: 'dashboard.view' },
  { to: '/sales', label: 'Sales', icon: 'sales', perm: 'report.sales|pos.sell' },
  { to: '/inventory', label: 'Inventory', icon: 'inventory', perm: 'product.view|stock.view' },
  { to: '/transfers', label: 'Transfers', icon: 'transfers', perm: 'transfer.view|transfer.request' },
  { to: '/stocktake', label: 'Stocktake', icon: 'clipboard', perm: 'audit.view|audit.count' },
  { to: '/purchasing', label: 'Purchasing', icon: 'truck', perm: 'po.view|supplier.view|supplier_invoice.manage|supplier_payment.manage' },
  { to: '/customers', label: 'Customers', icon: 'customers', perm: 'customer.view' },
  { to: '/expenses', label: 'Expenses', icon: 'receipt', perm: 'expense.view|expense.create' },
  { to: '/analytics', label: 'Analytics', icon: 'activity', perm: 'report.sales|report.financial' },
  { to: '/reports', label: 'Reports', icon: 'chart', perm: 'report.sales|report.stock|report.financial|report.profit|report.tax' },
  { to: '/controls', label: 'Controls', icon: 'scale', perm: 'recon.view|fraud.view|day.close|period.lock' },
  { to: '/branches', label: 'Branches', icon: 'branches', perm: 'location.view|dashboard.view' },
  { to: '/warehouses', label: 'Warehouses', icon: 'warehouses', perm: 'location.view|stock.view' },
  { to: '/staff', label: 'Staff', icon: 'users', perm: 'user.view' },
  { to: '/staff/roles', label: 'Roles', icon: 'key', perm: 'role.manage' },
  { to: '/shifts', label: 'Shifts', icon: 'clock', perm: 'shift.view_all|shift.open' },
  { to: '/audit-log', label: 'Audit log', icon: 'history', perm: 'auditlog.view' },
  { to: '/billing', label: 'Billing', icon: 'card', perm: 'billing.manage' },
  { to: '/settings', label: 'Settings', icon: 'settings', perm: null },
];

/** Shown while pages are answered from the saved offline copy. */
function StaleBanner() {
  const staleAt = usePageCache((st) => st.staleAt);
  if (!staleAt) return null;
  return (
    <div className="bg-accent-50 px-4 py-1.5 text-center text-sm font-medium text-accent-700" role="status">
      You are offline — showing data saved at {new Date(staleAt).toLocaleString('en-GB', { dateStyle: 'medium', timeStyle: 'short' })}. Changes need a connection; it refreshes by itself when you are back online.
    </div>
  );
}

export function SyncPill() {
  const { online, serverReachable, pending, rejected, syncing } = useOffline();
  const shop = useAuth((s) => s.shopSlug);
  const live = online && serverReachable;
  const stream = useLiveStatus();
  const chip = (pending > 0 || rejected > 0) && (
    <button type="button" onClick={() => syncOutbox(shop)} title="Sales made offline that are waiting to upload"
      className={cx("rounded-full px-2 py-0.5 text-xs font-semibold", rejected > 0 ? "bg-red-100 text-red-700" : "bg-accent-100 text-accent-700")}>
      {syncing ? "Syncing…" : `${pending} waiting${rejected ? ` · ${rejected} need attention` : ""}`}
    </button>
  );
  return live ? (
    <span className="inline-flex items-center gap-1.5 text-sm font-medium text-brand-700"
      title={stream === "live" ? "Real-time: changes from tills and other staff appear within seconds" : "Refreshing every 30 seconds (real-time connection not available)"}>
      <span className={cx("h-2 w-2 rounded-full", stream === "live" ? "bg-brand-500 shadow-[0_0_0_3px_rgba(34,138,70,.18)]" : "bg-gray-400")} />
      {pending > 0 ? "Online" : "Online • Synced"}{stream === "live" ? " • Real-time" : ""} {chip}
    </span>
  ) : (
    <span className="inline-flex items-center gap-1.5 text-sm font-medium text-accent-600">
      <Icon name="wifiOff" className="h-4 w-4" /> Offline — sales are saved on this device {chip}
    </span>
  );
}
function NotificationsBell() {
  const [n, setN] = useState(0);
  useEffect(() => {
    let alive = true;
    const load = () => api.get('/v1/notifications/unread-count').then((r) => alive && setN(r.data.unread)).catch(() => {});
    load();
    const t = setInterval(load, 60000);
    return () => { alive = false; clearInterval(t); };
  }, []);
  return (
    <NavLink to="/notifications" className="relative rounded-lg p-2 text-gray-600 hover:bg-gray-100" aria-label={`Notifications (${n} unread)`}>
      <Icon name="bell" />
      {n > 0 && <span className="absolute -right-0.5 -top-0.5 grid h-5 min-w-5 place-items-center rounded-full bg-red-600 px-1 text-[10px] font-bold text-white">{n > 99 ? '99+' : n}</span>}
    </NavLink>
  );
}

export default function AppLayout() {
  const me = useAuth((s) => s.me);
  const can = useAuth((s) => s.can);
  const logout = useAuth((s) => s.logout);
  const [open, setOpen] = useState(false);
  const loc = useLocation();
  useEffect(() => setOpen(false), [loc.pathname]);

  const sub = me && me.subscription;
  useEffect(() => { startSyncLoop(() => useAuth.getState().shopSlug); }, []);

  const sidebar = (
    <aside className="flex h-full w-60 flex-col border-r border-gray-100 bg-white px-3 py-5">
      <div className="mb-6 flex items-center gap-2 px-2">
        {me && me.shop.logo_url ? (
          <img src={me.shop.logo_url} alt="" className="h-9 w-9 rounded-full object-cover" />
        ) : (
          <span className="grid h-9 w-9 place-items-center rounded-full bg-brand text-white"><Icon name="check" className="h-5 w-5" strokeWidth={3} /></span>
        )}
        <div className="min-w-0">
          <p className="truncate text-sm font-bold text-gray-900">{me ? me.shop.name : 'SaaS POS'}</p>
          <p className="truncate text-xs text-gray-500">{sub && sub.plan ? `${sub.plan.name} plan` : 'SaaS POS Ghana'}</p>
        </div>
      </div>
      <nav className="-mx-1 flex-1 space-y-0.5 overflow-y-auto px-1" aria-label="Main">
        {NAV.filter((i) => !i.perm || can(i.perm)).map((i) => (
          <NavLink key={i.to} to={i.to} end={i.to === '/staff'}
            className={({ isActive }) => cx('flex items-center gap-3 rounded-lg px-3 py-2 text-sm font-medium transition',
              isActive ? 'bg-brand-50 text-brand-700' : 'text-gray-700 hover:bg-gray-50')}>
            <Icon name={i.icon} className="h-[18px] w-[18px]" />
            {i.label}
          </NavLink>
        ))}
      </nav>
      {can('pos.sell') && (
        <NavLink to="/pos" className="mt-4 flex items-center gap-2 rounded-lg bg-brand px-4 py-2.5 text-sm font-bold text-white shadow hover:bg-brand-700">
          <Icon name="pos" className="h-[18px] w-[18px]" /> POS
        </NavLink>
      )}
      <button onClick={() => logout()} className="mt-3 flex items-center gap-3 rounded-lg px-3 py-2 text-sm font-medium text-gray-500 hover:bg-gray-50">
        <Icon name="logout" className="h-[18px] w-[18px]" /> Sign out
      </button>
    </aside>
  );

  return (
    <div className="flex min-h-screen">
      <div className="sticky top-0 hidden h-screen lg:block">{sidebar}</div>
      {open && (
        <div className="fixed inset-0 z-40 lg:hidden">
          <div className="absolute inset-0 bg-black/30" onClick={() => setOpen(false)} />
          <div className="relative h-full w-60">{sidebar}</div>
        </div>
      )}
      <div className="flex min-w-0 flex-1 flex-col">
        <header className="sticky top-0 z-30 flex h-14 items-center gap-3 border-b border-gray-100 bg-white/90 px-4 backdrop-blur lg:px-8">
          <button className="rounded-lg p-2 hover:bg-gray-100 lg:hidden" onClick={() => setOpen(true)} aria-label="Open menu"><Icon name="menu" /></button>
          <div className="flex-1" />
          {sub && sub.state && sub.state !== 'active' && (
            <NavLink to="/billing"><Badge tone={sub.state === 'trial' ? 'blue' : 'gold'}>
              {sub.state === 'trial' ? `Trial · ${sub.days_left ?? 0} days left` : sub.state === 'grace' ? 'Payment due — grace period' : `Subscription ${sub.state} — renew`}
            </Badge></NavLink>
          )}
          <SyncPill />
          <NotificationsBell />
          {me && (
            <NavLink to="/settings/security" className="flex items-center gap-2 rounded-lg px-2 py-1 hover:bg-gray-50">
              <span className="grid h-8 w-8 place-items-center rounded-full bg-accent-100 text-sm font-bold text-accent-700">
                {me.user.name.split(' ').map((p) => p[0]).slice(0, 2).join('')}
              </span>
              <span className="hidden text-left sm:block">
                <span className="block text-sm font-semibold leading-tight">{me.user.name}</span>
                <span className="block text-xs leading-tight text-gray-500">{me.user.role.name}</span>
              </span>
            </NavLink>
          )}
        </header>
        {me && me.grant.impersonated && (
          <div className="bg-red-600 px-4 py-1.5 text-center text-sm font-semibold text-white">Support session: a platform administrator is signed in as this user. Every action is logged.</div>
        )}
        <StaleBanner />
        <main className="mx-auto w-full max-w-7xl flex-1 px-4 py-6 lg:px-8">
          <Outlet />
        </main>
      </div>
    </div>
  );
}
