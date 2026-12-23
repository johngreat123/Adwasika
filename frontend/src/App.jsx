import { lazy, Suspense, useEffect } from 'react';
import { Navigate, Route, Routes, useLocation } from 'react-router-dom';
import { useAuth } from './stores/auth';
import { Spinner } from './components/ui';
import AppLayout from './layouts/AppLayout';
import { StepUpDialog } from './components/StepUp';
import { Toaster, toast } from './components/kit';
import { onLiveNotification, startLiveStream, stopLiveStream } from './lib/sse';

const Login = lazy(() => import('./pages/Login'));
const Dashboard = lazy(() => import('./pages/Dashboard'));
const Analytics = lazy(() => import('./pages/Analytics'));
const Branches = lazy(() => import('./pages/Branches'));
const Warehouses = lazy(() => import('./pages/Warehouses'));
const Notifications = lazy(() => import('./pages/Notifications'));
const Settings = lazy(() => import('./pages/Settings'));
const Security = lazy(() => import('./pages/Security'));
const Devices = lazy(() => import('./pages/Devices'));
const Sales = lazy(() => import('./pages/Sales'));
const Customers = lazy(() => import('./pages/Customers'));
const Shifts = lazy(() => import('./pages/Shifts'));
const Billing = lazy(() => import('./pages/Billing'));
const Register = lazy(() => import('./pages/Register'));
const MockPay = lazy(() => import('./pages/MockPay'));
const Users = lazy(() => import('./pages/Users'));
const Roles = lazy(() => import('./pages/Roles'));
const Inventory = lazy(() => import('./pages/Inventory'));
const Transfers = lazy(() => import('./pages/Transfers'));
const AcceptInvite = lazy(() => import('./pages/AcceptInvite'));
const ChangePassword = lazy(() => import('./pages/ChangePassword'));
const NotFound = lazy(() => import('./pages/NotFound'));
const POS = lazy(() => import('./pages/POS'));
const Purchasing = lazy(() => import('./pages/Purchasing'));
const Expenses = lazy(() => import('./pages/Expenses'));
const Stocktake = lazy(() => import('./pages/Stocktake'));
const Reports = lazy(() => import('./pages/Reports'));
const Controls = lazy(() => import('./pages/Controls'));
const AuditLog = lazy(() => import('./pages/AuditLog'));
const ShopSettings = lazy(() => import('./pages/ShopSettings'));
const PublicReceipt = lazy(() => import('./pages/PublicReceipt'));
const CustomerDisplay = lazy(() => import('./pages/CustomerDisplay'));

function FullScreenSpinner() {
  return <div className="grid min-h-screen place-items-center text-brand"><Spinner className="h-8 w-8" /></div>;
}

function RequireAuth({ children }) {
  const status = useAuth((s) => s.status);
  const mustChange = useAuth((s) => Boolean(s.me && s.me.user.must_change_password && !s.me.grant.impersonated));
  const loc = useLocation();
  if (status === 'booting') return <FullScreenSpinner />;
  if (status !== 'signed_in') return <Navigate to="/login" replace state={{ from: loc.pathname + loc.search }} />;
  if (mustChange) return <ChangePassword />;
  return children;
}

export default function App() {
  const boot = useAuth((s) => s.boot);
  useEffect(() => { boot(); }, [boot]);

  // Live updates (server-sent events) for every signed-in staff member, tills included.
  const liveUser = useAuth((s) => (s.status === 'signed_in' && s.me && s.me.type === 'user' && !s.offlineSession ? s.me.user.id : null));
  useEffect(() => {
    if (!liveUser) { stopLiveStream(); return undefined; }
    startLiveStream();
    const off = onLiveNotification((n) => toast.ok(n.title));
    return () => { off(); stopLiveStream(); };
  }, [liveUser]);

  return (
    <Suspense fallback={<FullScreenSpinner />}>
      <StepUpDialog />
      <Toaster />
      <Routes>
        <Route path="/login" element={<Login />} />
        <Route path="/accept-invite" element={<AcceptInvite />} />
        <Route path="/register" element={<Register />} />
        <Route path="/pay/mock/:reference" element={<MockPay />} />
        <Route path="/r/:token" element={<PublicReceipt />} />
        <Route path="/verify" element={<PublicReceipt />} />
        <Route path="/display" element={<CustomerDisplay />} />
        <Route path="/pos" element={<RequireAuth><POS /></RequireAuth>} />
        <Route element={<RequireAuth><AppLayout /></RequireAuth>}>
          <Route index element={<Navigate to="/dashboard" replace />} />
          <Route path="/dashboard" element={<Dashboard />} />
          <Route path="/branches" element={<Branches />} />
          <Route path="/warehouses" element={<Warehouses />} />
          <Route path="/notifications" element={<Notifications />} />
          <Route path="/settings" element={<Settings />} />
          <Route path="/settings/security" element={<Security />} />
          <Route path="/settings/devices" element={<Devices />} />
          <Route path="/sales" element={<Sales />} />
          <Route path="/shifts" element={<Shifts />} />
          <Route path="/billing" element={<Billing />} />
          <Route path="/inventory" element={<Inventory />} />
          <Route path="/transfers" element={<Transfers />} />
          <Route path="/staff" element={<Users />} />
          <Route path="/staff/roles" element={<Roles />} />
          <Route path="/customers" element={<Customers />} />
          <Route path="/purchasing" element={<Purchasing />} />
          <Route path="/expenses" element={<Expenses />} />
          <Route path="/stocktake" element={<Stocktake />} />
          <Route path="/audits" element={<Navigate to="/stocktake" replace />} />
          <Route path="/reports" element={<Reports />} />
          <Route path="/analytics" element={<Analytics />} />
          <Route path="/controls" element={<Controls />} />
          <Route path="/audit-log" element={<AuditLog />} />
          <Route path="/settings/shop" element={<ShopSettings />} />

          <Route path="*" element={<NotFound />} />
        </Route>
      </Routes>
    </Suspense>
  );
}
