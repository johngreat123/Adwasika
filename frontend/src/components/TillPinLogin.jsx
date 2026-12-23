// Cashier sign-in on a registered till: staff number + 4–6 digit PIN on a big keypad
// (touch screens and number pads). Online only — the server checks the PIN, the branch and
// the till.
//
// Cashiers see only their own sign-in. After the shop's number of wrong PINs (3 or 4) the PIN
// locks; the cashier taps "Forgot PIN?" to ask a manager, waits here until a manager approves
// it in the back office, then chooses the new PIN they will use from now on.
//
// Managers reach the back-office sign-in with Ctrl+Shift+M, or by tapping the till name five times.
import { useCallback, useEffect, useRef, useState } from 'react';
import { ApiError } from '../lib/api';
import { useAuth } from '../stores/auth';
import { pinSignIn, tillInfo, syncPinVerifiers, forgetTill, pinResetRequest, pinResetStatus, pinResetComplete } from '../lib/till';
import { useOffline } from '../lib/offline';
import { Alert, Button, Input } from './ui';
import Icon from './Icon';

const STAFF_KEY = 'saas-pos.last-staff-no';
const RESET_KEY = 'saas-pos.pin-reset';

const loadReset = () => { try { return JSON.parse(localStorage.getItem(RESET_KEY) || 'null'); } catch { return null; } };
const saveReset = (v) => { if (v) localStorage.setItem(RESET_KEY, JSON.stringify(v)); else localStorage.removeItem(RESET_KEY); };
const message = (e) => (e instanceof ApiError ? (e.status === 0 ? 'Cannot reach the server. Check the connection.' : e.message) : 'Something went wrong. Please try again.');

function PinDots({ length, label }) {
  return (
    <div>
      <p className="mb-1 text-sm font-medium text-gray-700">{label}</p>
      <div className="flex h-12 items-center justify-center gap-3 rounded-lg border border-gray-300 bg-gray-50" aria-label={`${length} digits entered`}>
        {Array.from({ length: 6 }, (_, i) => (
          <span key={i} className={`h-3.5 w-3.5 rounded-full ${i < length ? 'bg-brand' : 'bg-gray-300'} ${i >= 4 && i >= length ? 'opacity-40' : ''}`} />
        ))}
      </div>
    </div>
  );
}

function Keypad({ onDigit, onClear, onBack }) {
  const key = 'h-14 rounded-xl border border-gray-200 bg-white text-xl font-bold text-gray-900 shadow-sm hover:bg-gray-50 active:bg-brand-50';
  const side = 'h-14 rounded-xl border border-gray-200 bg-white text-sm font-semibold text-gray-600 hover:bg-gray-50';
  return (
    <div className="grid grid-cols-3 gap-2">
      {['1', '2', '3', '4', '5', '6', '7', '8', '9'].map((d) => <button key={d} type="button" onClick={() => onDigit(d)} className={key}>{d}</button>)}
      <button type="button" onClick={onClear} className={side}>Clear</button>
      <button type="button" onClick={() => onDigit('0')} className={key}>0</button>
      <button type="button" onClick={onBack} className={side} aria-label="Delete last digit">⌫</button>
    </div>
  );
}

export default function TillPinLogin({ till, onDone, onPassword, onForgotten }) {
  const finish = useAuth((s) => s.finish);
  const net = useOffline();
  const [info, setInfo] = useState(null);
  const [view, setView] = useState('signin'); // signin | forgot | waiting | newpin
  const [staffNo, setStaffNo] = useState(() => localStorage.getItem(STAFF_KEY) || '');
  const [pin, setPin] = useState('');
  const [newPin, setNewPin] = useState('');
  const [confirmPin, setConfirmPin] = useState('');
  const [pinStep, setPinStep] = useState(1); // 1 = choose, 2 = again
  const [reset, setReset] = useState(loadReset);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState(null);
  const [notice, setNotice] = useState(null);
  const [locked, setLocked] = useState(false);
  const [staffTools, setStaffTools] = useState(false);
  const taps = useRef([]);
  const staffRef = useRef(null);

  useEffect(() => {
    tillInfo().then(setInfo).catch((e) => {
      if (e instanceof ApiError && ['DEVICE_REVOKED', 'INVALID_TOKEN', 'NOT_A_TILL'].includes(e.code)) { setError(e.message); onForgotten(); }
    });
    syncPinVerifiers().catch(() => {});
    if (loadReset()) setView('waiting');
  }, []); // eslint-disable-line react-hooks/exhaustive-deps

  const clearReset = useCallback(() => { saveReset(null); setReset(null); setNewPin(''); setConfirmPin(''); setPinStep(1); }, []);

  // Waiting for a manager: check every few seconds.
  useEffect(() => {
    if (view !== 'waiting' || !reset) return undefined;
    let stop = false;
    const check = async () => {
      try {
        const s = await pinResetStatus(reset.ref);
        if (stop) return;
        if (s.status === 'approved') { setReset({ ...reset, approvedUntil: s.approved_until }); setError(null); setView('newpin'); }
        else if (s.status === 'rejected') { clearReset(); setView('signin'); setError(`A manager refused the PIN reset${s.note ? `: ${s.note}` : '.'} Speak to your manager.`); }
        else if (s.status === 'expired') { clearReset(); setView('forgot'); setError('The PIN reset request ran out of time. Ask again.'); }
        else if (s.status === 'completed' || s.status === 'cancelled') { clearReset(); setView('signin'); }
      } catch (e) {
        if (!stop && e instanceof ApiError && e.code === 'PIN_RESET_NOT_FOUND') { clearReset(); setView('forgot'); }
      }
    };
    check();
    const t = setInterval(check, 4000);
    return () => { stop = true; clearInterval(t); };
  }, [view, reset, clearReset]);

  const tapTitle = () => {
    const now = Date.now();
    taps.current = [...taps.current.filter((t) => now - t < 3000), now];
    if (taps.current.length >= 5) { taps.current = []; setStaffTools((v) => !v); }
  };

  const submitSignIn = async () => {
    if (!staffNo.trim()) { setError('Enter your staff number.'); staffRef.current && staffRef.current.focus(); return; }
    if (pin.length < 4) { setError('Enter your PIN (4 to 6 digits).'); return; }
    if (!net.online) { setError('Cashier sign-in needs the internet. Once signed in, you can keep selling offline.'); return; }
    setBusy(true); setError(null); setNotice(null); setLocked(false);
    try {
      const pair = await pinSignIn(staffNo, pin);
      localStorage.setItem(STAFF_KEY, staffNo.trim().toUpperCase());
      await finish(pair);
      onDone();
    } catch (e) {
      setError(message(e));
      if (e instanceof ApiError && e.code === 'PIN_RESET_REQUIRED') setLocked(true);
      setPin('');
    } finally {
      setBusy(false);
    }
  };

  const askReset = async () => {
    if (!staffNo.trim()) { setError('Enter your staff number.'); staffRef.current && staffRef.current.focus(); return; }
    if (!net.online) { setError('Asking for a PIN reset needs the internet.'); return; }
    setBusy(true); setError(null);
    try {
      const r = await pinResetRequest(staffNo);
      const v = { ref: r.ref, staffNo: r.staff_no };
      saveReset(v); setReset(v); setView('waiting');
    } catch (e) { setError(message(e)); } finally { setBusy(false); }
  };

  const submitNewPin = async () => {
    if (pinStep === 1) {
      if (newPin.length < 4) { setError('Your new PIN needs 4 to 6 digits.'); return; }
      setError(null); setPinStep(2); return;
    }
    if (confirmPin !== newPin) { setError('The two PINs do not match. Start again.'); setNewPin(''); setConfirmPin(''); setPinStep(1); return; }
    setBusy(true); setError(null);
    try {
      const r = await pinResetComplete(reset.ref, newPin, confirmPin);
      clearReset();
      setStaffNo(r.staff_no); setPin(''); setView('signin'); setLocked(false);
      setNotice('Your new PIN is saved. Sign in with it now.');
    } catch (e) {
      setError(message(e));
      if (e instanceof ApiError && e.code === 'PIN_RESET_NOT_APPROVED') { clearReset(); setView('forgot'); }
      else { setNewPin(''); setConfirmPin(''); setPinStep(1); }
    } finally { setBusy(false); }
  };

  // Keypad from the physical keyboard / number pad; Ctrl+Shift+M shows the manager options.
  const pad = view === 'newpin' ? (pinStep === 1 ? [newPin, setNewPin] : [confirmPin, setConfirmPin]) : [pin, setPin];
  const press = (d) => { setError(null); pad[1]((p) => (p.length < 6 ? p + d : p)); };
  useEffect(() => {
    const onKey = (e) => {
      if (e.ctrlKey && e.shiftKey && (e.key === 'M' || e.key === 'm')) { e.preventDefault(); setStaffTools((v) => !v); return; }
      if (document.activeElement === staffRef.current) return;
      if (view !== 'signin' && view !== 'newpin') return;
      if (/^\d$/.test(e.key)) press(e.key);
      else if (e.key === 'Backspace') pad[1]((p) => p.slice(0, -1));
      else if (e.key === 'Enter') { if (view === 'signin') submitSignIn(); else submitNewPin(); }
    };
    window.addEventListener('keydown', onKey);
    return () => window.removeEventListener('keydown', onKey);
  });

  const name = (info && info.name) || (till.device && till.device.name) || 'This till';
  const branch = info && info.location ? info.location.name : null;
  const header = (title, sub) => (
    <div>
      <p className="flex select-none items-center gap-2 text-sm font-semibold text-brand" onClick={tapTitle}>
        <Icon name="monitor" className="h-4 w-4" /> {name}{branch ? ` · ${branch}` : ''}
      </p>
      <h2 className="mt-1 text-2xl font-bold text-gray-900">{title}</h2>
      {sub && <p className="mt-1 text-sm text-gray-500">{sub}</p>}
    </div>
  );
  const staffInput = (
    <Input ref={staffRef} label="Staff number" name="staff_no" placeholder="e.g. MEL-S004" value={staffNo} autoCapitalize="characters"
      onChange={(e) => { setStaffNo(e.target.value.toUpperCase()); setError(null); setLocked(false); }}
      onKeyDown={(e) => { if (e.key === 'Enter') { e.preventDefault(); e.currentTarget.blur(); } }} />
  );
  const tools = staffTools && (
    <div className="rounded-lg border border-gray-200 bg-gray-50 p-3 text-sm">
      <p className="mb-2 font-semibold text-gray-700">Manager options</p>
      <div className="flex flex-wrap justify-between gap-2">
        <button type="button" className="font-medium text-brand hover:underline" onClick={onPassword}>Manager / back-office sign-in</button>
        <button type="button" className="font-medium text-gray-500 hover:text-gray-700"
          onClick={async () => { if (window.confirm('Stop using this computer as a till? A manager will have to register it again.')) { await forgetTill(); onForgotten(); } }}>
          Not a till?
        </button>
      </div>
    </div>
  );

  if (view === 'forgot') {
    return (
      <form onSubmit={(e) => { e.preventDefault(); askReset(); }} className="space-y-4">
        {header('Forgot your PIN?', 'Enter your staff number. A manager will be asked to approve a PIN reset. Then you choose your new PIN here.')}
        {error && <Alert>{error}</Alert>}
        {staffInput}
        <Button type="submit" size="lg" className="w-full" loading={busy}>Ask a manager for a PIN reset</Button>
        <p className="text-center text-sm"><button type="button" className="font-medium text-gray-500 hover:text-gray-700" onClick={() => { setError(null); setView('signin'); }}>Back to sign-in</button></p>
        {tools}
      </form>
    );
  }

  if (view === 'waiting') {
    return (
      <div className="space-y-4">
        {header('Waiting for a manager', null)}
        {error && <Alert>{error}</Alert>}
        <div className="rounded-xl border border-accent-200 bg-accent-50 p-5 text-center">
          <span className="mx-auto mb-3 block h-8 w-8 animate-spin rounded-full border-4 border-accent-200 border-t-accent-500" aria-hidden="true" />
          <p className="font-semibold text-gray-900">PIN reset asked for {reset && reset.staffNo}</p>
          <p className="mt-1 text-sm text-gray-600">Ask your manager to approve it under <b>Staff → PIN resets</b>. This screen moves on by itself once they approve.</p>
        </div>
        <p className="text-center text-sm">
          <button type="button" className="font-medium text-gray-500 hover:text-gray-700" onClick={() => { clearReset(); setView('signin'); }}>Cancel</button>
        </p>
        {tools}
      </div>
    );
  }

  if (view === 'newpin') {
    return (
      <form onSubmit={(e) => { e.preventDefault(); submitNewPin(); }} className="space-y-4">
        {header('Choose your new PIN', `Approved for ${reset ? reset.staffNo : ''}. This is the PIN you will use from now on. Do not use 1234, 0000 or your old PIN.`)}
        {error && <Alert>{error}</Alert>}
        <PinDots length={pinStep === 1 ? newPin.length : confirmPin.length} label={pinStep === 1 ? 'New PIN (4 to 6 digits)' : 'Enter the new PIN again'} />
        <Keypad onDigit={press} onClear={() => pad[1]('')} onBack={() => pad[1]((p) => p.slice(0, -1))} />
        <Button type="submit" size="lg" className="w-full" loading={busy} disabled={(pinStep === 1 ? newPin : confirmPin).length < 4}>
          {pinStep === 1 ? 'Next' : 'Save my new PIN'}
        </Button>
        {pinStep === 2 && <p className="text-center text-sm"><button type="button" className="font-medium text-gray-500 hover:text-gray-700" onClick={() => { setConfirmPin(''); setPinStep(1); }}>Back</button></p>}
      </form>
    );
  }

  return (
    <form onSubmit={(e) => { e.preventDefault(); submitSignIn(); }} className="space-y-4">
      {header(`Cashier sign-in${info && info.shop ? ` — ${info.shop.name}` : ''}`, 'Enter your staff number and PIN.')}
      {notice && <Alert tone="green">{notice}</Alert>}
      {error && <Alert>{error}</Alert>}
      {locked && <Button type="button" variant="outline" className="w-full" onClick={() => { setError(null); setView('forgot'); }}>Ask for a PIN reset</Button>}
      {staffInput}
      <PinDots length={pin.length} label="PIN" />
      <Keypad onDigit={press} onClear={() => setPin('')} onBack={() => setPin((p) => p.slice(0, -1))} />
      <Button type="submit" size="lg" className="w-full" loading={busy} disabled={pin.length < 4}>Sign in to the till</Button>
      <p className="text-center text-sm">
        <button type="button" className="font-medium text-brand hover:underline" onClick={() => { setError(null); setLocked(false); setView('forgot'); }}>Forgot PIN?</button>
      </p>
      {tools}
    </form>
  );
}
