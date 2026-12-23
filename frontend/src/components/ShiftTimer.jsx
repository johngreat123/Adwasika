// Shift countdown for the till header. A manager gives each cashier a shift time (e.g. Morning
// 07:00–15:00); the server fixes the shift's window when it is opened. This pill counts down to
// the closing time using the SERVER clock (lib/device serverNow), so changing the till's clock
// does not stretch a shift. Clicking it drops down the details: shift name, start → end,
// progress, and Close shift / Extend. Warnings appear at warn_minutes, 5 and 1 minute left.
// When the counter reaches zero while the cashier is signed in, onTimeUp() fires once.
import { useEffect, useRef, useState } from 'react';
import { serverNow } from '../lib/device';
import { toast } from './kit';
import { Button, cx } from './ui';
import Icon from './Icon';

const toTs = (iso) => (iso ? Math.floor(new Date(iso).getTime() / 1000) : null);
const hhmm = (iso) => (iso ? new Date(iso).toLocaleTimeString('en-GH', { hour: '2-digit', minute: '2-digit', hour12: false }) : '—');

export function formatLeft(sec) {
  const s = Math.max(0, Math.floor(sec));
  const h = Math.floor(s / 3600);
  const m = Math.floor((s % 3600) / 60);
  const r = s % 60;
  const two = (n) => String(n).padStart(2, '0');
  return h > 0 ? `${h}:${two(m)}:${two(r)}` : `${two(m)}:${two(r)}`;
}

/** Seconds left on the shift, ticking every second. null when the shift has no fixed time. */
export function useShiftCountdown(schedule) {
  const end = schedule ? toTs(schedule.end) : null;
  const [left, setLeft] = useState(() => (end ? end - serverNow() : null));
  useEffect(() => {
    if (!end) { setLeft(null); return undefined; }
    const tick = () => setLeft(end - serverNow());
    tick();
    const t = setInterval(tick, 1000);
    return () => clearInterval(t);
  }, [end]);
  return left;
}

export default function ShiftTimer({ schedule, shiftId, onTimeUp, onCloseShift, onExtend, offline, canExtendDirect }) {
  const left = useShiftCountdown(schedule);
  const [open, setOpen] = useState(false);
  const [extendBusy, setExtendBusy] = useState(false);
  const [minutes, setMinutes] = useState('30');
  const warned = useRef({});
  const wasRunning = useRef(false);
  const fired = useRef(false);
  const boxRef = useRef(null);
  const endKey = schedule ? schedule.end : '';

  // New end time (extension) → warnings and the zero event may fire again.
  useEffect(() => { warned.current = {}; fired.current = false; }, [endKey]);

  useEffect(() => {
    if (left === null || !schedule) return;
    if (left > 0) wasRunning.current = true;
    const warnAt = [schedule.warn_minutes || 15, 5, 1].filter((m, i, a) => m > 0 && a.indexOf(m) === i);
    warnAt.forEach((m) => {
      if (left <= m * 60 && left > m * 60 - 5 && !warned.current[m]) {
        warned.current[m] = true;
        toast.error(`Your shift ends in ${m} minute${m === 1 ? '' : 's'} (${hhmm(schedule.end)}).${schedule.auto_logout ? ' You will be signed out at zero.' : ''}`);
      }
    });
    // Only a counter that ran down while signed in fires; signing in after the end does not
    // sign the cashier straight back out (they must be able to close the shift).
    if (left <= 0 && wasRunning.current && !fired.current) {
      fired.current = true;
      onTimeUp && onTimeUp();
    }
  }, [left, schedule, onTimeUp]);

  useEffect(() => {
    if (!open) return undefined;
    const close = (e) => { if (boxRef.current && !boxRef.current.contains(e.target)) setOpen(false); };
    const esc = (e) => { if (e.key === 'Escape') setOpen(false); };
    document.addEventListener('mousedown', close);
    document.addEventListener('keydown', esc);
    return () => { document.removeEventListener('mousedown', close); document.removeEventListener('keydown', esc); };
  }, [open]);

  if (!schedule || left === null) return null;
  const over = left <= 0;
  const warnSec = (schedule.warn_minutes || 15) * 60;
  const start = toTs(schedule.start);
  const end = toTs(schedule.end);
  const total = Math.max(1, end - start);
  const done = Math.min(100, Math.max(0, ((serverNow() - start) / total) * 100));
  const tone = over ? 'bg-red-600' : left <= 300 ? 'bg-red-600 animate-pulse' : left <= warnSec ? 'bg-accent' : 'bg-white/15 hover:bg-white/25';

  async function extend() {
    setExtendBusy(true);
    try { await onExtend(Number(minutes)); setOpen(false); } finally { setExtendBusy(false); }
  }

  return (
    <div className="relative" ref={boxRef}>
      <button type="button" onClick={() => setOpen((o) => !o)} aria-expanded={open} aria-haspopup="dialog"
        className={cx('flex items-center gap-1.5 rounded-full px-3 py-1 font-semibold tabular-nums', tone)}
        title={`${schedule.name || 'Shift'} ${hhmm(schedule.start)}–${hhmm(schedule.end)}`}>
        <Icon name="clock" className="h-4 w-4" />
        {over ? 'Shift time over' : <span>{formatLeft(left)} <span className="hidden font-normal sm:inline">left</span></span>}
        <Icon name="chevronDown" className="h-3.5 w-3.5" />
      </button>
      {open && (
        <div role="dialog" aria-label="Shift time" className="absolute right-0 top-full z-40 mt-2 w-80 rounded-xl bg-white p-4 text-gray-900 shadow-xl ring-1 ring-black/10">
          <div className="flex items-start justify-between">
            <div>
              <p className="text-xs font-semibold uppercase tracking-wide text-gray-500">Shift #{shiftId}{schedule.name ? ` · ${schedule.name}` : ''}</p>
              <p className="text-lg font-bold">{hhmm(schedule.start)} – {hhmm(schedule.end)}</p>
            </div>
            <div className={cx('rounded-lg px-2 py-1 text-right tabular-nums', over ? 'bg-red-50 text-red-700' : left <= warnSec ? 'bg-amber-50 text-amber-800' : 'bg-brand-50 text-brand')}>
              <p className="text-xl font-bold leading-tight">{over ? '00:00' : formatLeft(left)}</p>
              <p className="text-[11px]">{over ? 'time over' : 'remaining'}</p>
            </div>
          </div>
          <div className="mt-3 h-2 overflow-hidden rounded-full bg-gray-100" role="progressbar" aria-valuemin={0} aria-valuemax={100} aria-valuenow={Math.round(done)}>
            <div className={cx('h-full rounded-full', over || left <= 300 ? 'bg-red-500' : left <= warnSec ? 'bg-accent' : 'bg-brand')} style={{ width: `${done}%` }} />
          </div>
          <div className="mt-1 flex justify-between text-[11px] text-gray-500"><span>Start {hhmm(schedule.start)}</span><span>Closing {hhmm(schedule.end)}</span></div>
          {schedule.extended_minutes > 0 && <p className="mt-2 text-xs text-gray-600">Extended by {schedule.extended_minutes} min.</p>}
          <p className="mt-2 text-xs text-gray-600">
            {schedule.auto_logout
              ? 'When the counter reaches zero you are signed out of this till. Count the drawer and close the shift before you leave.'
              : 'When the counter reaches zero, selling stops until the shift is closed or extended.'}
          </p>
          <div className="mt-3 flex items-end gap-2 border-t border-gray-100 pt-3">
            <label className="flex-1 text-xs font-medium text-gray-600">
              Extend by
              <select value={minutes} onChange={(e) => setMinutes(e.target.value)} className="mt-1 w-full rounded-lg border-gray-300 py-1.5 text-sm" disabled={offline}>
                {[15, 30, 45, 60, 90, 120, 180, 240].map((m) => <option key={m} value={m}>{m < 60 ? `${m} minutes` : `${m / 60} hour${m === 60 ? '' : 's'}`}</option>)}
              </select>
            </label>
            <Button size="sm" variant="outline" loading={extendBusy} disabled={offline} onClick={extend} title={canExtendDirect ? 'Extend this shift' : 'A manager approves with their PIN'}>
              {canExtendDirect ? 'Extend' : 'Extend (manager)'}
            </Button>
          </div>
          <Button className="mt-2 w-full" size="sm" disabled={offline} onClick={() => { setOpen(false); onCloseShift(); }}>Count drawer &amp; close shift</Button>
          {offline && <p className="mt-2 text-[11px] text-amber-700">Offline: the counter keeps running; extending and closing need the internet.</p>}
        </div>
      )}
    </div>
  );
}
