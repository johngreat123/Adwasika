import { useEffect, useRef, useState } from 'react';
import { Link, Navigate, useLocation, useNavigate, useSearchParams } from 'react-router-dom';
import QRCode from 'qrcode';
import TillPinLogin from '../components/TillPinLogin';
import { getTill } from '../lib/till';
import { useAuth } from '../stores/auth';
import { api, ApiError } from '../lib/api';
import { Alert, Button, Input } from '../components/ui';
import Icon from '../components/Icon';

function BrandPanel({ shop }) {
  return (
    <div className="relative hidden overflow-hidden bg-brand lg:flex lg:w-[46%] lg:flex-col lg:justify-between lg:p-12">
      <div className="absolute -right-24 -top-24 h-80 w-80 rounded-full bg-brand-500/40" />
      <div className="absolute -bottom-32 -left-16 h-96 w-96 rounded-full bg-brand-800/50" />
      <div className="relative flex items-center gap-3 text-white">
        {shop && shop.logo_url ? (
          <img src={shop.logo_url} alt="" className="h-11 w-11 rounded-full bg-white object-cover" />
        ) : (
          <span className="grid h-11 w-11 place-items-center rounded-full bg-white text-brand"><Icon name="check" className="h-6 w-6" strokeWidth={3} /></span>
        )}
        <span className="text-lg font-bold">{shop ? shop.name : 'SaaS POS Ghana'}</span>
      </div>
      <div className="relative text-white">
        <h1 className="text-4xl font-extrabold leading-tight">Branches, warehouses,<br />barcodes &amp; transfers.</h1>
        <p className="mt-3 text-lg font-medium text-accent-200">Multi-tenant • Real-time inventory • Cloud sync</p>
        <ul className="mt-8 space-y-3 text-brand-50">
          {['Sell online or offline at every till — sales sync when the network returns', 'Move stock between warehouses and branches', 'Tills take cash & MoMo in Ghana cedis', 'The warehouse runs customer credit accounts and collects payments'].map((t) => (
            <li key={t} className="flex items-center gap-3"><span className="grid h-6 w-6 place-items-center rounded-full bg-accent"><Icon name="check" className="h-4 w-4 text-white" strokeWidth={3} /></span>{t}</li>
          ))}
        </ul>
      </div>
      <p className="relative text-sm text-brand-100">Secure cloud • Monthly or yearly subscription • Built for Ghanaian retail</p>
    </div>
  );
}

export default function Login() {
  const status = useAuth((s) => s.status);
  const storedShop = useAuth((s) => s.shopSlug);
  const endedReason = useAuth((s) => s.endedReason);
  const login = useAuth((s) => s.login);
  const finish = useAuth((s) => s.finish);
  const [params] = useSearchParams();
  const nav = useNavigate();
  const loc = useLocation();

  const [step, setStep] = useState('credentials'); // credentials | mfa | enroll | backup
  const [form, setForm] = useState({ shop: params.get('shop') || storedShop || '', identifier: '', password: '' });
  const [shop, setShop] = useState(null);
  const [error, setError] = useState(null);
  const [fieldErrors, setFieldErrors] = useState({});
  const [busy, setBusy] = useState(false);
  const [challenge, setChallenge] = useState(null);
  const [qr, setQr] = useState(null);
  const [code, setCode] = useState('');
  const [useBackup, setUseBackup] = useState(false);
  const [pending, setPending] = useState(null); // tokens held until backup codes are saved
  const codeRef = useRef(null);
  const [till, setTill] = useState(null);
  const [mode, setMode] = useState('password'); // password | pin (on a registered till)
  useEffect(() => { getTill().then((t) => { if (t) { setTill(t); setMode('pin'); } }); }, []);
  // Set by the till when the shift countdown reached zero and signed the cashier out.
  const [shiftNotice, setShiftNotice] = useState(() => {
    try { return JSON.parse(sessionStorage.getItem('saas-pos.signout-notice') || 'null'); } catch { return null; }
  });
  const dismissShiftNotice = () => { sessionStorage.removeItem('saas-pos.signout-notice'); setShiftNotice(null); };
  useEffect(() => { if (status === 'signed_in') sessionStorage.removeItem('saas-pos.signout-notice'); }, [status]);

  // Shop branding for the login page (?shop=slug)
  useEffect(() => {
    const slug = form.shop.trim().toLowerCase();
    if (!/^[a-z0-9][a-z0-9-]{1,62}$/.test(slug)) { setShop(null); return undefined; }
    const t = setTimeout(() => {
      api.anon('GET', `/v1/public/shops/${slug}`).then((r) => setShop(r.data)).catch(() => setShop(null));
    }, 350);
    return () => clearTimeout(t);
  }, [form.shop]);

  useEffect(() => { if ((step === 'mfa' || step === 'enroll') && codeRef.current) codeRef.current.focus(); }, [step]);

  if (status === 'signed_in' && step !== 'backup') {
    return <Navigate to={(loc.state && loc.state.from) || (mode === 'pin' ? '/pos' : '/dashboard')} replace />;
  }

  const fail = (e) => {
    if (e instanceof ApiError) {
      setError(e.code === 'VALIDATION_FAILED' ? 'Please check the highlighted fields.' : e.message);
      setFieldErrors(e.fieldErrors());
    } else {
      setError('Something went wrong. Please try again.');
    }
  };

  async function submitCredentials(ev) {
    ev.preventDefault();
    setBusy(true); setError(null); setFieldErrors({});
    try {
      const r = await login(form);
      if (r.status === 'ok') return;
      setChallenge(r);
      if (r.status === 'mfa_enroll_required') {
        setQr(await QRCode.toDataURL(r.otpauth_uri, { margin: 1, width: 200, color: { dark: '#124f28' } }));
        setStep('enroll');
      } else {
        setStep('mfa');
      }
    } catch (e) { fail(e); } finally { setBusy(false); }
  }

  async function submitCode(ev) {
    ev.preventDefault();
    setBusy(true); setError(null);
    try {
      const body = { challenge_token: challenge.challenge_token };
      if (useBackup) body.backup_code = code.trim(); else body.code = code.replace(/\s/g, '');
      const r = await api.anon('POST', '/v1/auth/mfa', body);
      if (r.data.backup_codes) {
        setPending(r.data);
        setStep('backup');
      } else {
        await finish(r.data);
      }
    } catch (e) {
      fail(e);
      if (e instanceof ApiError && e.code === 'MFA_CHALLENGE_INVALID') { setStep('credentials'); setCode(''); }
    } finally { setBusy(false); }
  }

  async function continueAfterBackup() {
    setBusy(true);
    try { await finish(pending); nav('/dashboard', { replace: true }); } catch (e) { fail(e); } finally { setBusy(false); }
  }

  return (
    <div className="flex min-h-screen bg-white">
      <BrandPanel shop={shop} />
      <div className="flex flex-1 items-center justify-center px-6 py-10">
        <div className="w-full max-w-md">
          {shiftNotice && step === 'credentials' && (
            <div role="status" className="mb-4 rounded-xl border border-red-200 bg-red-50 p-4 text-sm text-red-800">
              <div className="flex items-start justify-between gap-3">
                <p className="font-semibold">{shiftNotice.title}</p>
                <button type="button" onClick={dismissShiftNotice} className="text-red-600 hover:text-red-800" aria-label="Dismiss">×</button>
              </div>
              <p className="mt-1">{shiftNotice.message}</p>
            </div>
          )}
          {step === 'credentials' && mode === 'pin' && till && (
            <TillPinLogin till={till} onDone={() => nav('/pos', { replace: true })} onPassword={() => setMode('password')} onForgotten={() => { setTill(null); setMode('password'); }} />
          )}

          {step === 'credentials' && mode === 'password' && (
            <form onSubmit={submitCredentials} noValidate className="space-y-4">
              <div className="mb-2">
                <h2 className="text-2xl font-bold text-gray-900">Sign in{shop ? ` to ${shop.name}` : ''}</h2>
                <p className="mt-1 text-sm text-gray-500">Owners, managers and back-office staff. Cashiers sign in on the till with their PIN.</p>
              </div>
              {endedReason && !error && <Alert tone="gold">{endedReason}</Alert>}
              {error && <Alert>{error}</Alert>}
              {shop && shop.status === 'pending_approval' && <Alert tone="blue">This shop is waiting for approval. You can sign in once it is approved.</Alert>}
              <Input label="Shop ID" name="shop" autoComplete="organization" placeholder="e.g. melcom-demo" value={form.shop}
                onChange={(e) => setForm({ ...form, shop: e.target.value })} error={fieldErrors.shop} hint="The short name of your shop account." />
              <Input label="Email or phone" name="identifier" autoComplete="username" placeholder="you@shop.com or 024 000 0000" value={form.identifier}
                onChange={(e) => setForm({ ...form, identifier: e.target.value })} error={fieldErrors.identifier} />
              <Input label="Password" name="password" type="password" autoComplete="current-password" value={form.password}
                onChange={(e) => setForm({ ...form, password: e.target.value })} error={fieldErrors.password} />
              <Button type="submit" size="lg" className="w-full" loading={busy}>Sign in</Button>
              <p className="text-center text-sm text-gray-600">New shop? <Link to="/register" className="font-semibold text-brand hover:underline">Register and start a free trial</Link></p>
              <p className="text-center text-xs text-gray-400">This device is identified with a secure key that never leaves this browser.</p>
              {till && <p className="text-center text-sm"><button type="button" className="font-semibold text-brand hover:underline" onClick={() => setMode('pin')}>Cashier PIN sign-in on this till</button></p>}
            </form>
          )}

          {(step === 'mfa' || step === 'enroll') && (
            <form onSubmit={submitCode} className="space-y-4">
              <div>
                <h2 className="text-2xl font-bold text-gray-900">{step === 'enroll' ? 'Set up two-step verification' : 'Two-step verification'}</h2>
                <p className="mt-1 text-sm text-gray-500">
                  {step === 'enroll'
                    ? 'Your role requires it. Scan this code with Google Authenticator, Microsoft Authenticator or Authy, then enter the 6-digit code.'
                    : useBackup ? 'Enter one of your backup codes.' : 'Enter the 6-digit code from your authenticator app.'}
                </p>
              </div>
              {error && <Alert>{error}</Alert>}
              {step === 'enroll' && (
                <div className="flex flex-col items-center gap-2 rounded-xl border border-gray-200 p-4">
                  {qr && <img src={qr} alt="Authenticator QR code" className="h-48 w-48" />}
                  <p className="text-xs text-gray-500">Can't scan? Enter this key:</p>
                  <code className="select-all break-all rounded bg-gray-100 px-2 py-1 text-center text-sm font-semibold tracking-wider">{challenge.secret}</code>
                </div>
              )}
              <Input ref={codeRef} label={useBackup ? 'Backup code' : '6-digit code'} name="code" inputMode={useBackup ? 'text' : 'numeric'} autoComplete="one-time-code"
                maxLength={useBackup ? 20 : 7} value={code} onChange={(e) => setCode(e.target.value)} className="text-center text-lg tracking-[0.3em]" />
              <Button type="submit" size="lg" className="w-full" loading={busy} disabled={code.trim().length < 6}>Verify</Button>
              <div className="flex justify-between text-sm">
                <button type="button" className="font-medium text-gray-500 hover:text-gray-700" onClick={() => { setStep('credentials'); setCode(''); setError(null); }}>← Back</button>
                {step === 'mfa' && (
                  <button type="button" className="font-medium text-brand hover:underline" onClick={() => { setUseBackup(!useBackup); setCode(''); }}>
                    {useBackup ? 'Use authenticator code' : 'Use a backup code'}
                  </button>
                )}
              </div>
            </form>
          )}

          {step === 'backup' && pending && (
            <div className="space-y-4">
              <div>
                <h2 className="text-2xl font-bold text-gray-900">Save your backup codes</h2>
                <p className="mt-1 text-sm text-gray-500">If you lose your phone, each code signs you in once. They will not be shown again.</p>
              </div>
              <div className="grid grid-cols-2 gap-2 rounded-xl border border-gray-200 bg-gray-50 p-4 font-mono text-sm">
                {pending.backup_codes.map((c) => <span key={c} className="select-all">{c}</span>)}
              </div>
              <div className="flex gap-2">
                <Button variant="outline" className="flex-1" onClick={() => navigator.clipboard && navigator.clipboard.writeText(pending.backup_codes.join('\n'))}>Copy</Button>
                <Button variant="outline" className="flex-1" onClick={() => window.print()}>Print</Button>
              </div>
              <Button size="lg" className="w-full" loading={busy} onClick={continueAfterBackup}>I have saved them — continue</Button>
            </div>
          )}
        </div>
      </div>
    </div>
  );
}
