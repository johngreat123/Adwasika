// Super Admin console: /super-admin/*. Separate sign-in (email + password + authenticator,
// always), separate session, dark-green chrome so it is never confused with a shop.
import { lazy, Suspense, useEffect, useRef, useState } from 'react';
import { Navigate, NavLink, Outlet, Route, Routes, useLocation, useNavigate } from 'react-router-dom';
import QRCode from 'qrcode';
import { useAdmin } from './adminAuth';
import { ApiError } from '../lib/api';
import { Alert, Button, cx, Input, Spinner } from '../components/ui';
import { Toaster } from '../components/kit';
import { StepUpDialog } from '../components/StepUp';
import Icon from '../components/Icon';

const AdminDashboard = lazy(() => import('./pages/AdminDashboard'));
const AdminShops = lazy(() => import('./pages/AdminShops'));
const AdminShop = lazy(() => import('./pages/AdminShop'));
const AdminPlans = lazy(() => import('./pages/AdminPlans'));
const AdminPayments = lazy(() => import('./pages/AdminPayments'));
const AdminSystem = lazy(() => import('./pages/AdminSystem'));
const AdminAudit = lazy(() => import('./pages/AdminAudit'));

const Full = () => <div className="grid min-h-screen place-items-center text-brand"><Spinner className="h-8 w-8" /></div>;

function AdminLogin() {
  const status = useAdmin((s) => s.status);
  const endedReason = useAdmin((s) => s.endedReason);
  const { login, mfa, finish } = useAdmin.getState();
  const nav = useNavigate();
  const loc = useLocation();
  const [step, setStep] = useState('credentials');
  const [email, setEmail] = useState('');
  const [password, setPassword] = useState('');
  const [challenge, setChallenge] = useState(null);
  const [qr, setQr] = useState(null);
  const [code, setCode] = useState('');
  const [useBackup, setUseBackup] = useState(false);
  const [pending, setPending] = useState(null);
  const [error, setError] = useState(null);
  const [busy, setBusy] = useState(false);
  const codeRef = useRef(null);
  useEffect(() => { if (step !== 'credentials' && codeRef.current) codeRef.current.focus(); }, [step]);

  if (status === 'signed_in' && step !== 'backup') return <Navigate to={(loc.state && loc.state.from) || '/super-admin'} replace />;

  const fail = (e) => setError(e instanceof ApiError ? e.message : 'Something went wrong. Please try again.');

  const submitCredentials = async (ev) => {
    ev.preventDefault();
    setBusy(true); setError(null);
    try {
      const r = await login(email, password);
      setChallenge(r);
      if (r.status === 'mfa_enroll_required') {
        setQr(await QRCode.toDataURL(r.otpauth_uri, { margin: 1, width: 200, color: { dark: '#0b3d1e' } }));
        setStep('enroll');
      } else {
        setStep('mfa');
      }
    } catch (e) { fail(e); } finally { setBusy(false); }
  };

  const submitCode = async (ev) => {
    ev.preventDefault();
    setBusy(true); setError(null);
    try {
      const r = await mfa(challenge.challenge_token, useBackup ? null : code.replace(/\s/g, ''), useBackup ? code.trim() : null);
      if (r.backup_codes) { setPending(r); setStep('backup'); } else { await finish(r); }
    } catch (e) {
      fail(e);
      if (e instanceof ApiError && e.code === 'MFA_CHALLENGE_INVALID') { setStep('credentials'); setCode(''); }
    } finally { setBusy(false); }
  };

  return (
    <div className="grid min-h-screen place-items-center bg-gradient-to-br from-[#0b3d1e] to-[#124f28] px-4">
      <div className="w-full max-w-md rounded-2xl bg-white p-8 shadow-2xl">
        <div className="mb-6 flex items-center gap-3">
          <span className="grid h-11 w-11 place-items-center rounded-xl bg-[#0b3d1e] text-accent"><Icon name="shield" className="h-6 w-6" /></span>
          <div>
            <p className="text-xs font-bold uppercase tracking-widest text-accent-600">Platform operator</p>
            <h1 className="text-xl font-extrabold text-gray-900">Super Admin console</h1>
          </div>
        </div>
        {error && <Alert className="mb-4">{error}</Alert>}
        {endedReason && !error && step === 'credentials' && <Alert tone="gold" className="mb-4">{endedReason}</Alert>}

        {step === 'credentials' && (
          <form onSubmit={submitCredentials} className="space-y-4">
            <Input label="Admin email" type="email" autoComplete="username" value={email} onChange={(e) => setEmail(e.target.value)} required autoFocus />
            <Input label="Password" type="password" autoComplete="current-password" value={password} onChange={(e) => setPassword(e.target.value)} required />
            <Button type="submit" className="w-full" size="lg" loading={busy}>Continue</Button>
            <p className="text-center text-xs text-gray-500">An authenticator code is always required. Shop staff sign in at <a href="/login" className="font-semibold text-brand-700 underline">/login</a>.</p>
          </form>
        )}

        {step === 'enroll' && (
          <form onSubmit={submitCode} className="space-y-4">
            <p className="text-sm text-gray-600">Set up two-factor sign-in: scan this QR code with Google Authenticator, Microsoft Authenticator or Authy, then enter the 6-digit code.</p>
            {qr && <img src={qr} alt="Authenticator QR code" className="mx-auto h-48 w-48" />}
            <p className="text-center text-xs text-gray-500">Can't scan? Enter this key:</p>
            <code className="block select-all break-all rounded bg-gray-100 px-2 py-1 text-center text-sm font-semibold tracking-wider">{challenge.secret}</code>
            <Input ref={codeRef} label="6-digit code" inputMode="numeric" autoComplete="one-time-code" maxLength={7} value={code} onChange={(e) => setCode(e.target.value)} required />
            <Button type="submit" className="w-full" size="lg" loading={busy}>Verify and sign in</Button>
          </form>
        )}

        {step === 'mfa' && (
          <form onSubmit={submitCode} className="space-y-4">
            <p className="text-sm text-gray-600">{useBackup ? 'Enter one of your backup codes.' : 'Enter the 6-digit code from your authenticator app.'}</p>
            <Input ref={codeRef} label={useBackup ? 'Backup code' : 'Authenticator code'} inputMode={useBackup ? 'text' : 'numeric'} autoComplete="one-time-code" value={code} onChange={(e) => setCode(e.target.value)} required />
            <Button type="submit" className="w-full" size="lg" loading={busy}>Sign in</Button>
            <button type="button" className="w-full text-center text-sm font-semibold text-brand-700" onClick={() => { setUseBackup(!useBackup); setCode(''); }}>
              {useBackup ? 'Use authenticator code instead' : 'Lost your phone? Use a backup code'}
            </button>
          </form>
        )}

        {step === 'backup' && (
          <div className="space-y-4">
            <Alert tone="gold">Save these backup codes somewhere safe. Each works once if you lose your phone. They will not be shown again.</Alert>
            <div className="grid grid-cols-2 gap-2 rounded-lg bg-gray-50 p-4 font-mono text-sm">
              {pending.backup_codes.map((c) => <span key={c} className="select-all">{c}</span>)}
            </div>
            <div className="flex gap-2">
              <Button variant="outline" className="flex-1" onClick={() => navigator.clipboard && navigator.clipboard.writeText(pending.backup_codes.join('\n'))}>Copy</Button>
              <Button className="flex-1" loading={busy} onClick={async () => { setBusy(true); try { await finish(pending); nav('/super-admin', { replace: true }); } catch (e) { fail(e); } finally { setBusy(false); } }}>I saved them</Button>
            </div>
          </div>
        )}
      </div>
    </div>
  );
}

const NAV = [
  { to: '/super-admin', end: true, label: 'Overview', icon: 'dashboard' },
  { to: '/super-admin/shops', label: 'Shops', icon: 'building' },
  { to: '/super-admin/plans', label: 'Plans & pricing', icon: 'tag' },
  { to: '/super-admin/payments', label: 'Payments', icon: 'card' },
  { to: '/super-admin/system', label: 'System health', icon: 'activity' },
  { to: '/super-admin/audit', label: 'Audit & security', icon: 'shield' },
];

function AdminLayout() {
  const me = useAdmin((s) => s.me);
  const logout = useAdmin((s) => s.logout);
  const [open, setOpen] = useState(false);
  const loc = useLocation();
  useEffect(() => setOpen(false), [loc.pathname]);
  const sidebar = (
    <aside className="flex h-full w-60 flex-col bg-[#0b3d1e] px-3 py-5 text-white">
      <div className="mb-6 flex items-center gap-2 px-2">
        <span className="grid h-9 w-9 place-items-center rounded-lg bg-accent text-[#0b3d1e]"><Icon name="shield" className="h-5 w-5" strokeWidth={2.4} /></span>
        <div>
          <p className="text-sm font-extrabold">SaaS POS Ghana</p>
          <p className="text-xs text-white/60">Super Admin</p>
        </div>
      </div>
      <nav className="flex-1 space-y-0.5">
        {NAV.map((i) => (
          <NavLink key={i.to} to={i.to} end={i.end}
            className={({ isActive }) => cx('flex items-center gap-3 rounded-lg px-3 py-2 text-sm font-medium transition', isActive ? 'bg-white/15 text-white' : 'text-white/75 hover:bg-white/10')}>
            <Icon name={i.icon} className="h-[18px] w-[18px]" /> {i.label}
          </NavLink>
        ))}
      </nav>
      <div className="mt-4 border-t border-white/10 px-2 pt-4 text-xs text-white/70">
        <p className="font-semibold text-white">{me && me.admin.name}</p>
        <p className="truncate">{me && me.admin.email}</p>
        <button onClick={() => logout()} className="mt-3 flex items-center gap-2 font-semibold text-accent hover:underline"><Icon name="logout" className="h-4 w-4" /> Sign out</button>
      </div>
    </aside>
  );
  return (
    <div className="flex min-h-screen bg-gray-50">
      <div className="sticky top-0 hidden h-screen lg:block">{sidebar}</div>
      {open && (
        <div className="fixed inset-0 z-40 lg:hidden">
          <div className="absolute inset-0 bg-black/30" onClick={() => setOpen(false)} />
          <div className="relative h-full w-60">{sidebar}</div>
        </div>
      )}
      <div className="flex min-w-0 flex-1 flex-col">
        <header className="sticky top-0 z-30 flex h-14 items-center gap-3 border-b border-gray-200 bg-white/90 px-4 backdrop-blur lg:px-8">
          <button className="rounded-lg p-2 hover:bg-gray-100 lg:hidden" onClick={() => setOpen(true)} aria-label="Open menu"><Icon name="menu" /></button>
          <span className="rounded bg-red-50 px-2 py-0.5 text-xs font-bold uppercase tracking-wide text-red-700">Platform operator</span>
          <div className="flex-1" />
          <span className="text-sm text-gray-500">Every action here is audited.</span>
        </header>
        <main className="mx-auto w-full max-w-7xl flex-1 px-4 py-6 lg:px-8">
          <Suspense fallback={<div className="grid h-40 place-items-center text-brand"><Spinner /></div>}><Outlet /></Suspense>
        </main>
      </div>
    </div>
  );
}

function RequireAdmin({ children }) {
  const status = useAdmin((s) => s.status);
  const loc = useLocation();
  if (status === 'booting') return <Full />;
  if (status !== 'signed_in') return <Navigate to="/super-admin/login" replace state={{ from: loc.pathname }} />;
  return children;
}

export default function AdminApp() {
  const boot = useAdmin((s) => s.boot);
  useEffect(() => { boot(); }, [boot]);
  return (
    <Suspense fallback={<Full />}>
      <StepUpDialog />
      <Toaster />
      <Routes>
        <Route path="login" element={<AdminLogin />} />
        <Route element={<RequireAdmin><AdminLayout /></RequireAdmin>}>
          <Route index element={<AdminDashboard />} />
          <Route path="shops" element={<AdminShops />} />
          <Route path="shops/:id" element={<AdminShop />} />
          <Route path="plans" element={<AdminPlans />} />
          <Route path="payments" element={<AdminPayments />} />
          <Route path="system" element={<AdminSystem />} />
          <Route path="audit" element={<AdminAudit />} />
          <Route path="*" element={<Navigate to="/super-admin" replace />} />
        </Route>
      </Routes>
    </Suspense>
  );
}
