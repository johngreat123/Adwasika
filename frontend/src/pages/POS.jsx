// POS till — full screen, keyboard and scanner first, works offline.
//
//  Branch till  : the customer brings goods to the counter; the cashier scans or types each
//                 product code (or "3*CODE" for three), adjusts quantities, removes lines and
//                 takes CASH or MOMO only. No credit at the till.
//  Warehouse    : the same screen also offers a customer account, bank transfer and CREDIT
//                 (pay later). Credit payments are collected on the Customers page.
//  Offline      : the catalogue and tax rules are cached; prices are computed on the till with
//                 the same integer maths as the server; a sale that cannot reach the server is
//                 queued with a provisional receipt and uploaded when the network returns.
import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { Link, useNavigate } from 'react-router-dom';
import { api, ApiError } from '../lib/api';
import { uuid } from '../lib/b64';
import { useAuth } from '../stores/auth';
import { cache, catalog, isNetworkError, outbox, queueSale, syncCatalog, syncOutbox, useOffline } from '../lib/offline';
import { onChange } from '../lib/live';
import { pesewasToString, priceCart, toPesewas } from '../lib/pricing';
import { cedis, dateTime, qty as fmtQty } from '../lib/money';
import { Modal, toast, useDebounced } from '../components/kit';
import { Alert, Badge, Button, cx, Input, Spinner } from '../components/ui';
import Icon from '../components/Icon';
import Receipt, { printReceipt } from '../components/Receipt';
import { printA4Invoice } from '../components/InvoiceA4';
import ManagerOverride, { overrideFromError } from '../components/ManagerOverride';
import TillLock, { useTillLock } from '../components/TillLock';
import CameraScan, { cameraScanSupported } from '../components/CameraScan';
import { openCustomerDisplay, publishDisplay } from '../lib/display';
import { getTill, syncPinVerifiers, tillHeartbeat } from '../lib/till';
import ShiftTimer, { useShiftCountdown } from '../components/ShiftTimer';
import { serverNow } from '../lib/device';

const LOC_KEY = 'saas-pos.till-location';
const NETWORKS = [['mtn', 'MTN MoMo'], ['telecel', 'Telecel Cash'], ['at', 'AT Money']];
const isWarehouse = (l) => l && l.type !== 'branch';
const money = (pesewas) => pesewasToString(Math.max(0, Math.round(pesewas)));
const qtyStr = (n) => (Math.round(Number(n) * 1000) / 1000).toFixed(3);

/** "3*CODE", "3 x CODE", "CODE" → { q, code } */
function parseEntry(text) {
  const m = String(text).trim().match(/^(\d+(?:\.\d{1,3})?)\s*[*xX]\s*(.+)$/);
  return m ? { q: Number(m[1]), code: m[2].trim() } : { q: null, code: String(text).trim() };
}

export default function POS() {
  const me = useAuth((s) => s.me);
  const shopSlug = useAuth((s) => s.shopSlug) || (me && me.shop.slug);
  const offlineSession = useAuth((s) => s.offlineSession);
  const net = useOffline();
  const offline = !net.online || !net.serverReachable || offlineSession;
  const perms = (me && me.permissions) || [];
  const can = (p) => p.split('|').some((x) => perms.includes(x));
  const navigate = useNavigate();

  // ---------------------------------------------------------------- location
  const sellable = useMemo(() => ((me && me.locations) || []).filter((l) => l.is_active), [me]);
  const [locId, setLocId] = useState(() => {
    const saved = Number(localStorage.getItem(LOC_KEY));
    const list = (me && me.locations) || [];
    if (saved && list.some((l) => l.id === saved)) return saved;
    const primary = me && me.user.primary_location_id;
    if (primary && list.some((l) => l.id === primary)) return primary;
    const firstBranch = list.find((l) => l.type === 'branch');
    return (firstBranch || list[0] || {}).id || null;
  });
  const location = sellable.find((l) => l.id === locId) || null;
  const atWarehouse = isWarehouse(location);
  useEffect(() => { if (locId) localStorage.setItem(LOC_KEY, String(locId)); }, [locId]);

  // Registered till: sell from the till's own branch, report a heartbeat every minute and keep
  // the offline PIN verifiers fresh.
  const [tillReg, setTillReg] = useState(null);
  useEffect(() => {
    let timer = null;
    getTill().then((t) => {
      if (!t) return;
      setTillReg(t);
      const lid = t.device && t.device.location_id;
      if (lid && ((me && me.locations) || []).some((l) => l.id === lid)) setLocId(lid);
      const beat = () => {
        if (!navigator.onLine) return;
        const st = useOffline.getState();
        tillHeartbeat({ queue_pending: st.pending || 0 });
      };
      beat();
      syncPinVerifiers().catch(() => {});
      timer = setInterval(beat, 60000);
    });
    return () => clearInterval(timer);
  }, []); // eslint-disable-line react-hooks/exhaustive-deps

  // ---------------------------------------------------------------- catalogue
  const [catState, setCatState] = useState({ loading: true, error: null, tax: null });
  const loadCatalog = useCallback(async () => {
    if (!locId || !shopSlug) return;
    setCatState((s) => ({ ...s, loading: true, error: null }));
    try {
      const r = await syncCatalog(shopSlug, locId);
      setCatState({ loading: false, error: r.count ? null : 'No products are cached for this location yet. Connect to the internet once to download the catalogue.', tax: r.tax });
    } catch (e) {
      setCatState({ loading: false, error: e.message, tax: catalog.tax() });
    }
  }, [locId, shopSlug]);
  useEffect(() => { loadCatalog(); }, [loadCatalog]);
  // Refresh prices and stock every 2 minutes while the till is open.
  useEffect(() => { const t = setInterval(() => { if (!offline) loadCatalog(); }, 120000); return () => clearInterval(t); }, [loadCatalog, offline]);
  // Live stream: a price change or a transfer into this branch refreshes the till within seconds.
  useEffect(() => onChange((d) => {
    if (!d.remote || offline || !Array.isArray(d.events)) return;
    if (d.events.some((e) => /^(product|price|stock|transfer|category|tax|promotion|catalog)/.test(e.entity || '') || /^(product|price|stock|transfer)\./.test(e.action || ''))) loadCatalog();
  }), [loadCatalog, offline]);

  // ---------------------------------------------------------------- shift (branches only)
  const needsShift = !atWarehouse && can('shift.open');
  const [shift, setShift] = useState(null);
  const [shiftLoading, setShiftLoading] = useState(false);
  const loadShift = useCallback(async () => {
    if (!locId || !needsShift) { setShift(null); return; }
    setShiftLoading(true);
    try {
      const r = await api.get('/v1/shifts/current', { location_id: locId });
      setShift(r.data);
      cache.set(`shift:${locId}`, r.data).catch(() => {});
    } catch (e) {
      if (isNetworkError(e)) setShift((await cache.get(`shift:${locId}`).catch(() => null)) || null);
      else toast.error(e.message);
    } finally {
      setShiftLoading(false);
    }
  }, [locId, needsShift]);
  useEffect(() => { loadShift(); }, [loadShift]);
  const [shiftModal, setShiftModal] = useState(null); // 'open' | 'close' | null
  const schedule = shift && shift.schedule ? shift.schedule : null;
  const shiftLeft = useShiftCountdown(schedule);
  const shiftTimeOver = Boolean(schedule) && shiftLeft !== null && shiftLeft <= 0;
  const [timeUpPending, setTimeUpPending] = useState(false); // counter hit zero mid-sale

  // ---------------------------------------------------------------- cart
  const [cart, setCart] = useState([]); // { key, product_id, name, sku, unit, unit_price, qty, tax_class_id, allow_discount, discount, stock }
  const [cartDiscount, setCartDiscount] = useState(null);
  const [customer, setCustomer] = useState(null);
  const [clientUuid, setClientUuid] = useState(uuid);
  const [selected, setSelected] = useState(null);
  const [showTaxes, setShowTaxes] = useState(false);
  const tax = catState.tax || catalog.tax();
  const priced = useMemo(() => priceCart(cart, tax, cartDiscount), [cart, tax, cartDiscount]);
  const total = priced.totals.total;
  const itemCount = cart.reduce((s, l) => s + Number(l.qty), 0);

  const addProduct = useCallback((p, q = 1) => {
    if (!p) return;
    setCart((c) => {
      const i = c.findIndex((l) => l.product_id === p.id && !l.discount);
      if (i >= 0) {
        const copy = [...c];
        copy[i] = { ...copy[i], qty: qtyStr(Number(copy[i].qty) + q) };
        setSelected(copy[i].key);
        return copy;
      }
      const line = {
        key: uuid(), product_id: p.id, name: p.name, sku: p.sku, unit: p.unit, unit_price: p.sell_price, qty: qtyStr(q),
        tax_class_id: p.tax_class_id, allow_discount: p.allow_discount !== false, discount: null, stock: p.stock,
      };
      setSelected(line.key);
      return [...c, line];
    });
  }, []);
  const setQty = (key, q) => setCart((c) => c.map((l) => (l.key === key ? { ...l, qty: qtyStr(Math.max(0.001, q)) } : l)));
  const removeLine = (key) => setCart((c) => c.filter((l) => l.key !== key));
  const setLineDiscount = (key, d) => setCart((c) => c.map((l) => (l.key === key ? { ...l, discount: d } : l)));
  const newSale = () => { setCart([]); setCartDiscount(null); setCustomer(null); setClientUuid(uuid()); setSelected(null); };

  // ---------------------------------------------------------------- scan / search
  const codeRef = useRef(null);
  const [entry, setEntry] = useState('');
  const [entryQty, setEntryQty] = useState('1');
  const [scanError, setScanError] = useState(null);
  const results = useMemo(() => (entry.trim().length >= 2 && !catalog.byCode(parseEntry(entry).code) ? catalog.search(parseEntry(entry).code, 8) : []), [entry, catState]);
  const focusCode = () => setTimeout(() => codeRef.current && codeRef.current.focus(), 0);

  function submitEntry(e) {
    e.preventDefault();
    const { q, code } = parseEntry(entry);
    if (!code) return;
    const n = q || Number(entryQty) || 1;
    const p = catalog.byCode(code) || (results.length === 1 ? results[0] : null);
    if (!p) {
      setScanError(`No product with code “${code}”.`);
      return;
    }
    addProduct(p, n);
    setEntry(''); setEntryQty('1'); setScanError(null);
    focusCode();
  }

  // ---------------------------------------------------------------- modals
  const [payOpen, setPayOpen] = useState(false);
  const [receipt, setReceipt] = useState(null);
  const [override, setOverride] = useState(null);
  const pendingSubmit = useRef(null);
  const [heldOpen, setHeldOpen] = useState(false);
  const [outboxOpen, setOutboxOpen] = useState(false);
  const [discountFor, setDiscountFor] = useState(null); // line key | 'cart'
  const [customerOpen, setCustomerOpen] = useState(false);
  const [cameraOpen, setCameraOpen] = useState(false);
  const [locked, setLocked] = useTillLock(me && me.settings ? me.settings.auto_lock_minutes : 0);
  const logout = useAuth((s) => s.logout);

  // Customer-facing display (second screen): basket while scanning, change after payment.
  useEffect(() => {
    if (!me) return;
    const base = { shop: me.shop.name, branch: location ? location.name : null };
    if (receipt && receipt.sale) {
      const paid = (receipt.sale.payments || []).reduce((t, p) => t + Number(p.tendered != null ? p.tendered : p.amount || 0), 0);
      publishDisplay({ ...base, status: 'paid', total: receipt.sale.total, paid, change: receipt.sale.change_given || 0, lines: [] });
    } else if (cart.length) {
      publishDisplay({ ...base, status: 'cart', lines: cart.map((l, i) => ({ name: l.name, qty: l.qty, unit_price: l.unit_price, total: (priced.lines[i] || {}).total || 0 })),
        subtotal: priced.totals.subtotal, discount: priced.totals.discount_total, total, customer: customer ? customer.name : null });
    } else {
      publishDisplay({ ...base, status: 'idle', lines: [] });
    }
  }, [me, location, cart, priced, total, receipt, customer]);

  // Keyboard: F2 pay, F4 park, F8 new sale, +/- on the selected line, Delete removes it.
  useEffect(() => {
    const onKey = (e) => {
      if (locked || cameraOpen || payOpen || receipt || override || shiftModal || heldOpen || outboxOpen || discountFor || customerOpen) return;
      if (e.key === 'F2') { e.preventDefault(); if (cart.length) setPayOpen('cash'); }
      if (e.key === 'F3') { e.preventDefault(); if (cart.length) setPayOpen('momo'); }
      if (e.key === 'F4') { e.preventDefault(); if (cart.length && !offline && can('pos.hold')) park(); }
      if (e.key === 'F8') { e.preventDefault(); newSale(); focusCode(); }
      const typing = document.activeElement && ['INPUT', 'TEXTAREA', 'SELECT'].includes(document.activeElement.tagName);
      if (!typing && selected) {
        const l = cart.find((x) => x.key === selected);
        if (!l) return;
        if (e.key === '+') setQty(l.key, Number(l.qty) + 1);
        if (e.key === '-') setQty(l.key, Number(l.qty) - 1);
        if (e.key === 'Delete') removeLine(l.key);
      }
    };
    window.addEventListener('keydown', onKey);
    return () => window.removeEventListener('keydown', onKey);
  });

  // ---------------------------------------------------------------- checkout
  function buildPayload(payments) {
    return {
      location_id: locId,
      client_uuid: clientUuid,
      customer_id: customer ? customer.id : null,
      items: cart.map((l) => ({ product_id: l.product_id, qty: l.qty, ...(l.discount ? { discount: l.discount } : {}) })),
      cart_discount: cartDiscount,
      payments,
    };
  }

  function provisionalReceipt(payload, ref, payments) {
    const comps = {};
    priced.taxes.forEach((t) => { comps[t.component_id] = t; });
    const cashPaid = payments.filter((p) => p.method === 'cash').reduce((s, p) => s + toPesewas(p.amount), 0);
    const nonCash = payments.filter((p) => p.method !== 'cash').reduce((s, p) => s + toPesewas(p.amount), 0);
    const change = Math.max(0, cashPaid - Math.max(0, total - nonCash));
    return {
      provisional: true,
      shop: me.shop,
      branch: location ? { name: location.name } : null,
      receipt_header: me.shop.receipt_header,
      receipt_footer: me.shop.receipt_footer,
      settings: me.settings && me.settings.receipt,
      sale: {
        sale_no: ref, sale_type: 'sale', created_at: new Date().toISOString(), cashier: { name: me.user.name }, customer: customer ? { name: customer.name } : null,
        items: cart.map((l, i) => ({ name: l.name, qty: l.qty, unit_price: l.unit_price, line_total: priced.lines[i].total, line_discount: priced.lines[i].line_discount + priced.lines[i].cart_discount_alloc })),
        subtotal: priced.totals.subtotal, discount_total: priced.totals.discount_total, total,
        prices_include_tax: tax ? tax.prices_include_tax !== false : true,
        taxes: priced.taxes.map((t) => ({ code: t.code, rate: t.rate_ppm / 10000, tax_amount: t.tax })),
        payments: payments.map((p) => ({ method: p.method, amount: toPesewas(p.amount), tendered: p.method === 'cash' ? toPesewas(p.amount) : null, momo_network: p.momo_network, reference: p.reference })),
        change_given: change,
      },
    };
  }

  /** Returns true when the sale is done (online receipt or queued offline). */
  async function submitSale(payments, overrideToken = null) {
    const payload = buildPayload(payments);
    const goOffline = async () => {
      if (payments.some((p) => p.method === 'credit')) {
        toast.error('Credit sales need the internet (the customer’s balance must be checked). Take cash or MoMo, or try again when online.');
        return false;
      }
      const ref = await queueSale({ ...payload, shift_id: shift ? shift.id : null, offline_created_at: new Date().toISOString() }, shopSlug);
      catalog.consume(payload.items);
      setReceipt(provisionalReceipt(payload, ref, payments));
      setPayOpen(false);
      newSale();
      toast.ok(`Saved offline as ${ref}. It will upload automatically.`);
      return true;
    };
    if (offline) return goOffline();
    try {
      const r = await api.post('/v1/sales', payload, { idem: clientUuid, override: overrideToken || undefined });
      setReceipt(r.data);
      setPayOpen(false);
      newSale();
      syncOutbox(shopSlug).catch(() => {});
      return true;
    } catch (e) {
      const ov = overrideFromError(e);
      if (ov) {
        pendingSubmit.current = payments;
        setOverride(ov);
        return false;
      }
      if (e instanceof ApiError && e.code === 'SHIFT_TIME_OVER') {
        setPayOpen(false);
        loadShift();
        toast.error(e.message);
        return false;
      }
      if (e instanceof ApiError && e.code === 'SHIFT_NOT_OPEN') {
        setPayOpen(false);
        setShiftModal('open');
        toast.error(e.message);
        return false;
      }
      if (isNetworkError(e)) {
        useOffline.getState().set({ serverReachable: false });
        return goOffline();
      }
      throw e;
    }
  }

  // ---------------------------------------------------------------- shift time
  // The counter reached zero while signed in. An empty till signs out at once; a customer being
  // served is finished first (the server allows grace_minutes), then the cashier is signed out.
  const signOutForShiftEnd = useCallback(async () => {
    setTimeUpPending(false);
    const endAt = schedule ? new Date(schedule.end).toLocaleTimeString('en-GH', { hour: '2-digit', minute: '2-digit', hour12: false }) : '';
    if (shift && !offline) await api.post(`/v1/shifts/${shift.id}/time-up`, {}, { idem: false }).catch(() => {});
    try {
      sessionStorage.setItem('saas-pos.signout-notice', JSON.stringify({
        title: 'Your shift time is over',
        message: `${schedule && schedule.name ? schedule.name + ' shift' : 'Your shift'} ended at ${endAt}. You were signed out automatically. Sign in again to count the drawer and close shift #${shift ? shift.id : ''}, or ask a manager to extend it.`,
      }));
    } catch { /* storage full or blocked */ }
    await logout();
    navigate('/login');
  }, [schedule, shift, offline, logout, navigate]);

  const onShiftTimeUp = useCallback(() => {
    if (!schedule || !schedule.auto_logout) { toast.error('Your shift time is over. Close the shift or ask a manager to extend it.'); return; }
    if (cart.length || payOpen || receipt) {
      setTimeUpPending(true);
      toast.error('Shift time is over. Finish this customer — you will be signed out after this sale.');
      return;
    }
    signOutForShiftEnd();
  }, [schedule, cart.length, payOpen, receipt, signOutForShiftEnd]);

  // Finish-this-customer mode: sign out once the counter is clear, or when the grace runs out
  // (the cart is parked when possible so the customer is not lost).
  useEffect(() => {
    if (!timeUpPending) return undefined;
    if (!cart.length && !payOpen && !receipt) { signOutForShiftEnd(); return undefined; }
    const graceEnd = schedule ? Math.floor(new Date(schedule.end).getTime() / 1000) + (schedule.grace_minutes || 0) * 60 : 0;
    const t = setInterval(async () => {
      if (serverNow() < graceEnd || payOpen) return;
      clearInterval(t);
      if (cart.length && !offline && can('pos.hold')) {
        await api.post('/v1/held-sales', { location_id: locId, client_uuid: clientUuid, label: 'Shift ended — ' + me.user.name, customer_id: customer ? customer.id : null,
          items: buildPayload([]).items, cart_discount: cartDiscount, total_preview: money(total) }).catch(() => {});
      }
      signOutForShiftEnd();
    }, 1000);
    return () => clearInterval(t);
  }, [timeUpPending, cart.length, payOpen, receipt]); // eslint-disable-line react-hooks/exhaustive-deps

  const pendingExtend = useRef(null);
  async function extendShift(minutes, overrideToken = null) {
    if (!shift) return;
    try {
      const r = await api.post(`/v1/shifts/${shift.id}/extend`, { minutes }, { override: overrideToken || undefined });
      setShift(r.data);
      cache.set(`shift:${locId}`, r.data).catch(() => {});
      setTimeUpPending(false);
      toast.ok(r.message || 'Shift extended');
    } catch (e) {
      const ov = overrideFromError(e);
      if (ov) { pendingExtend.current = minutes; setOverride({ ...ov, params: ov.params && ov.params.shift_id ? ov.params : { shift_id: shift.id, minutes } }); return; }
      toast.error(e.message);
    }
  }

  // ---------------------------------------------------------------- park / resume
  async function park() {
    if (!cart.length) return;
    const label = window.prompt('Name for this parked sale (optional):', customer ? customer.name : '') ?? null;
    if (label === null) return;
    try {
      await api.post('/v1/held-sales', {
        location_id: locId, client_uuid: clientUuid, label: label || null, customer_id: customer ? customer.id : null,
        items: buildPayload([]).items, cart_discount: cartDiscount, total_preview: money(total),
      });
      toast.ok('Sale parked. Serve the next customer.');
      newSale();
    } catch (e) {
      toast.error(e.message);
    }
  }

  function resumeCart(held) {
    const lines = [];
    const missing = [];
    (held.cart.items || []).forEach((it) => {
      const p = catalog.byId(it.product_id);
      if (!p) { missing.push(it.product_id); return; }
      lines.push({
        key: uuid(), product_id: p.id, name: p.name, sku: p.sku, unit: p.unit, unit_price: p.sell_price, qty: qtyStr(it.qty),
        tax_class_id: p.tax_class_id, allow_discount: p.allow_discount !== false, discount: it.discount || null, stock: p.stock,
      });
    });
    setCart(lines);
    setCartDiscount(held.cart.cart_discount || null);
    setCustomer(held.customer_id ? { id: held.customer_id, name: held.customer, debt_balance: 0, credit_limit: 0 } : null);
    setClientUuid(uuid());
    if (missing.length) toast.error(`${missing.length} item(s) are no longer on sale and were left out.`);
  }

  // ---------------------------------------------------------------- render
  if (!me) return null;
  if (!can('pos.sell')) {
    return (
      <div className="grid min-h-screen place-items-center bg-gray-50 p-6 text-center">
        <div>
          <p className="text-lg font-semibold">You do not have permission to sell.</p>
          <Link to="/dashboard" className="mt-3 inline-block text-brand underline">Back to the dashboard</Link>
        </div>
      </div>
    );
  }
  const blockedByShift = needsShift && ((!shift && !shiftLoading) || (shiftTimeOver && !timeUpPending));
  const methods = atWarehouse ? ['cash', 'momo', 'bank', ...(can('pos.credit_sale') ? ['credit'] : [])] : ['cash', 'momo'];

  return (
    <div className="flex h-screen flex-col bg-gray-100">
      {/* ---------- top bar */}
      <header className="flex flex-wrap items-center gap-3 bg-brand px-4 py-2 text-white">
        <button type="button" onClick={() => navigate('/dashboard')} className="flex items-center gap-2 rounded-lg px-2 py-1 hover:bg-white/10" title="Back to the dashboard">
          <Icon name="dashboard" className="h-5 w-5" />
          <span className="hidden text-sm font-semibold sm:inline">{me.shop.name}</span>
        </button>
        <select
          value={locId || ''}
          onChange={(e) => { if (cart.length && !window.confirm('Switching location clears the current sale. Continue?')) return; newSale(); setLocId(Number(e.target.value)); }}
          className="rounded-lg border-0 bg-white/15 py-1 pl-2 pr-8 text-sm font-semibold text-white focus:ring-2 focus:ring-white/50"
          aria-label="Selling location"
        >
          {sellable.map((l) => <option key={l.id} value={l.id} className="text-gray-900">{l.name} {l.type === 'branch' ? '· till' : '· warehouse'}</option>)}
        </select>
        {tillReg && tillReg.device && <Badge tone="gray">{tillReg.device.name}</Badge>}
        {atWarehouse ? <Badge tone="gold">Warehouse · credit allowed</Badge> : <Badge tone="gray">Till · cash &amp; MoMo</Badge>}
        <div className="ml-auto flex items-center gap-2 text-sm">
          <button type="button" onClick={() => setOutboxOpen(true)} className={cx('flex items-center gap-1 rounded-full px-3 py-1 font-semibold', offline ? 'bg-red-500' : 'bg-white/15')}>
            <Icon name={offline ? 'wifiOff' : 'wifi'} className="h-4 w-4" />
            {offline ? 'Offline' : 'Online'}
            {net.pending > 0 && <span className="ml-1 rounded-full bg-accent px-2 text-xs text-white">{net.pending} to sync</span>}
            {net.rejected > 0 && <span className="ml-1 rounded-full bg-red-700 px-2 text-xs">{net.rejected} failed</span>}
          </button>
          {needsShift && (
            shift
              ? (schedule
                ? <ShiftTimer schedule={schedule} shiftId={shift.id} offline={offline} canExtendDirect={can('shift.view_all')}
                    onTimeUp={onShiftTimeUp} onCloseShift={() => setShiftModal('close')} onExtend={(m) => extendShift(m)} />
                : <button type="button" onClick={() => setShiftModal('close')} className="rounded-full bg-white/15 px-3 py-1 font-semibold hover:bg-white/25">Shift #{shift.id} · close</button>)
              : <button type="button" onClick={() => setShiftModal('open')} className="rounded-full bg-accent px-3 py-1 font-semibold">Open shift</button>
          )}
          <button type="button" onClick={() => { if (!openCustomerDisplay()) toast.error('Allow pop-ups to open the customer display.'); }} className="hidden rounded-full bg-white/15 p-1.5 hover:bg-white/25 sm:block" title="Open the customer display" aria-label="Open the customer display"><Icon name="monitor" className="h-4 w-4" /></button>
          <button type="button" onClick={() => setLocked(true)} className="rounded-full bg-white/15 p-1.5 hover:bg-white/25" title="Lock the till" aria-label="Lock the till"><Icon name="lock" className="h-4 w-4" /></button>
          <span className="hidden font-medium md:inline">{me.user.name}</span>
        </div>
      </header>

      {offline && (
        <div className="bg-amber-100 px-4 py-1.5 text-center text-sm text-amber-900">
          You are offline. Keep selling: sales are saved on this till and upload automatically when the connection returns.
          {catState.tax === null && !catalog.ready() && ' The catalogue has not been downloaded yet on this till.'}
        </div>
      )}

      <div className="flex min-h-0 flex-1 flex-col gap-3 p-3 lg:flex-row">
        {/* ---------- left: scanner + product grid */}
        <section className="flex min-h-0 flex-1 flex-col gap-3">
          <div className="rounded-2xl bg-white shadow-sm">
            <form onSubmit={submitEntry} className="relative flex gap-2 p-3">
              <div className="relative flex-1">
                <Icon name="products" className="pointer-events-none absolute left-3 top-1/2 h-5 w-5 -translate-y-1/2 text-gray-400" />
                <input
                  ref={codeRef}
                  autoFocus
                  value={entry}
                  onChange={(e) => { setEntry(e.target.value); setScanError(null); }}
                  placeholder={`Scan barcode or type code / name — e.g. 3*${(useAuth.getState().me?.shop?.sku_prefix) || 'SKU'}-0001`}
                  className="h-12 w-full rounded-xl border border-gray-300 bg-gray-50 pl-11 pr-3 text-base focus:border-brand focus:bg-white focus:ring-2 focus:ring-brand-200"
                  aria-label="Product code"
                  disabled={blockedByShift}
                />
                {results.length > 0 && (
                  <ul className="absolute z-20 mt-1 max-h-80 w-full overflow-y-auto rounded-xl border border-gray-200 bg-white shadow-lg">
                    {results.map((p) => (
                      <li key={p.id}>
                        <button type="button" onClick={() => { addProduct(p, Number(entryQty) || 1); setEntry(''); setEntryQty('1'); focusCode(); }}
                          className="flex w-full items-center justify-between gap-3 px-3 py-2 text-left hover:bg-brand-50">
                          <span>
                            <span className="block font-medium text-gray-900">{p.name}</span>
                            <span className="text-xs text-gray-500">{p.sku}{p.barcode && p.barcode !== p.sku ? ` · ${p.barcode}` : ''}{p.stock !== undefined ? ` · ${fmtQty(p.stock)} in stock` : ''}</span>
                          </span>
                          <span className="font-semibold">{cedis(p.sell_price)}</span>
                        </button>
                      </li>
                    ))}
                  </ul>
                )}
              </div>
              <input value={entryQty} onChange={(e) => setEntryQty(e.target.value.replace(/[^\d.]/g, ''))} className="h-12 w-20 rounded-xl border border-gray-300 text-center text-base font-semibold" aria-label="Quantity" title="Quantity for the next item" disabled={blockedByShift} />
              {cameraScanSupported() && (
                <Button type="button" size="lg" variant="outline" disabled={blockedByShift} onClick={() => setCameraOpen(true)} title="Scan with the camera" aria-label="Scan with the camera"><Icon name="camera" className="h-5 w-5" /></Button>
              )}
              <Button type="submit" size="lg" disabled={blockedByShift}>Add</Button>
            </form>
            {(scanError || catState.error) && (
              <div className="space-y-2 px-3 pb-3">
                {scanError && <Alert>{scanError}</Alert>}
                {catState.error && <Alert tone="gold">{catState.error}</Alert>}
              </div>
            )}
          </div>

          {needsShift && shift && shiftTimeOver && (
            <div className={cx('rounded-xl p-3 text-sm', timeUpPending ? 'bg-amber-50 text-amber-900' : 'bg-red-50 text-red-800')}>
              {timeUpPending
                ? <>Shift time is over. Finish this customer — you will be signed out after this sale.</>
                : <>Your {schedule.name ? schedule.name + ' ' : ''}shift time ended at {new Date(schedule.end).toLocaleTimeString('en-GH', { hour: '2-digit', minute: '2-digit', hour12: false })}. Count the drawer and close the shift, or ask a manager to extend it.</>}
              {!timeUpPending && (
                <span className="ml-2 inline-flex gap-2">
                  <Button size="sm" onClick={() => setShiftModal('close')} disabled={offline}>Close shift</Button>
                  <Button size="sm" variant="outline" onClick={() => extendShift(30)} disabled={offline}>{can('shift.view_all') ? 'Extend 30 min' : 'Extend 30 min (manager)'}</Button>
                </span>
              )}
            </div>
          )}
          {blockedByShift && !shift && (
            <div className="rounded-xl border border-accent/40 bg-amber-50 p-4 text-sm text-amber-900">
              Count your opening float and open a shift before selling.
              <Button size="sm" variant="accent" className="ml-3" onClick={() => setShiftModal('open')}>Open shift</Button>
            </div>
          )}

          <ProductGrid version={catState} loading={catState.loading} disabled={blockedByShift}
            onPick={(p) => { addProduct(p, Number(entryQty) || 1); setEntryQty('1'); focusCode(); }} />
        </section>

        {/* ---------- right: the current sale */}
        <aside className="flex min-h-0 w-full flex-col overflow-hidden rounded-2xl bg-white shadow-sm lg:w-[26rem] xl:w-[28rem]">
          <div className="flex items-center justify-between gap-2 border-b border-gray-100 px-4 py-3">
            <div>
              <p className="text-base font-bold text-gray-900">Current sale</p>
              <p className="text-xs text-gray-500">{cart.length ? `${cart.length} line${cart.length === 1 ? '' : 's'} · ${fmtQty(qtyStr(itemCount))} items` : 'Empty'}{location ? ` · ${location.name}` : ''}</p>
            </div>
            {can('customer.view') && (customer ? (
              <div className="flex max-w-[55%] items-center gap-2 rounded-full bg-brand-50 py-1 pl-3 pr-1 text-sm">
                <span className="truncate font-semibold text-brand-800" title={customer.name}>{customer.name}</span>
                <button type="button" onClick={() => setCustomer(null)} className="rounded-full p-1 text-brand-700 hover:bg-brand-100" aria-label="Remove customer"><Icon name="x" className="h-3.5 w-3.5" /></button>
              </div>
            ) : (
              <button type="button" disabled={offline} onClick={() => setCustomerOpen(true)} title={offline ? 'Customers need the internet' : ''}
                className="flex items-center gap-1.5 rounded-full border border-brand-200 px-3 py-1.5 text-sm font-semibold text-brand hover:bg-brand-50 disabled:border-gray-200 disabled:text-gray-400">
                <Icon name="customers" className="h-4 w-4" /> {atWarehouse ? 'Customer' : 'Loyalty'}
              </button>
            ))}
          </div>
          {customer && atWarehouse && customer.credit_limit > 0 && (
            <p className="border-b border-gray-100 bg-gray-50 px-4 py-1.5 text-xs text-gray-600">Owes {cedis(customer.debt_balance)} of {cedis(customer.credit_limit)} credit limit</p>
          )}

          <div className="min-h-[8rem] flex-1 overflow-y-auto">
            {!cart.length && (
              <div className="grid h-full place-items-center p-8 text-center text-gray-400">
                <div>
                  <Icon name="pos" className="mx-auto h-10 w-10" />
                  <p className="mt-2 text-sm">Scan an item or tap a product.</p>
                  <p className="mt-1 text-xs">F2 cash · F3 MoMo · F4 park · F8 new sale · + / − / Delete on the selected line</p>
                </div>
              </div>
            )}
            {cart.length > 0 && (
              <ul className="divide-y divide-gray-100">
                {cart.map((l, i) => {
                  const pl = priced.lines[i] || {};
                  const short = l.stock !== undefined && Number(l.stock) < Number(l.qty);
                  return (
                    <li key={l.key} onClick={() => setSelected(l.key)} className={cx('cursor-pointer px-4 py-2.5', selected === l.key ? 'bg-brand-50' : 'hover:bg-gray-50')}>
                      <div className="flex items-start justify-between gap-2">
                        <div className="min-w-0">
                          <p className="truncate font-semibold text-gray-900">{l.name}</p>
                          <p className="text-xs text-gray-500">
                            {cedis(l.unit_price)} × {fmtQty(l.qty)}{l.unit && l.unit !== 'each' ? ` ${l.unit}` : ''} · {l.sku}
                            {short && <span className="ml-1 font-semibold text-red-600">· only {fmtQty(l.stock)} in stock</span>}
                            {l.discount && <span className="ml-1 font-semibold text-accent-700">· −{l.discount.type === 'percent' ? `${l.discount.value}%` : `₵${l.discount.value}`}</span>}
                          </p>
                        </div>
                        <p className="shrink-0 font-bold tabular-nums text-gray-900">{cedis(pl.total)}</p>
                      </div>
                      <div className="mt-1.5 flex items-center justify-between">
                        <div className="flex items-center gap-1">
                          <button type="button" onClick={(e) => { e.stopPropagation(); setQty(l.key, Number(l.qty) - 1); }} className="h-8 w-8 rounded-lg border border-gray-300 bg-white text-lg leading-none hover:bg-gray-50" aria-label="Less">−</button>
                          <input
                            value={Number(l.qty)}
                            onClick={(e) => e.stopPropagation()}
                            onChange={(e) => { const v = Number(e.target.value.replace(/[^\d.]/g, '')); if (v > 0) setQty(l.key, v); }}
                            className="h-8 w-14 rounded-lg border border-gray-300 text-center font-semibold"
                            aria-label={`Quantity of ${l.name}`}
                          />
                          <button type="button" onClick={(e) => { e.stopPropagation(); setQty(l.key, Number(l.qty) + 1); }} className="h-8 w-8 rounded-lg border border-gray-300 bg-white text-lg leading-none hover:bg-gray-50" aria-label="More">+</button>
                        </div>
                        <div className="flex items-center gap-1">
                          {can('pos.discount') && l.allow_discount && (
                            <button type="button" onClick={(e) => { e.stopPropagation(); setDiscountFor(l.key); }} className="rounded-lg p-1.5 text-gray-500 hover:bg-gray-100" title="Discount this line"><Icon name="tag" className="h-4 w-4" /></button>
                          )}
                          <button type="button" onClick={(e) => { e.stopPropagation(); removeLine(l.key); }} className="rounded-lg p-1.5 text-red-600 hover:bg-red-50" title="Remove"><Icon name="x" className="h-4 w-4" /></button>
                        </div>
                      </div>
                    </li>
                  );
                })}
              </ul>
            )}
          </div>

          <div className="border-t border-gray-100 bg-gray-50/70 px-4 py-3">
            <Row label="Subtotal" value={cedis(priced.totals.subtotal)} />
            {priced.totals.discount_total > 0 && <Row label="Discount" value={`−${cedis(priced.totals.discount_total)}`} tone="text-accent-700" />}
            {priced.taxes.some((t) => t.tax > 0) && (
              <button type="button" onClick={() => setShowTaxes((v) => !v)} className="w-full" aria-expanded={showTaxes}>
                <Row small label={`${tax && tax.prices_include_tax !== false ? 'Tax included' : 'Tax'} ${showTaxes ? '▴' : '▾'}`}
                  value={cedis(priced.taxes.reduce((s, t) => s + t.tax, 0))} />
              </button>
            )}
            {showTaxes && priced.taxes.filter((t) => t.tax > 0).map((t) => (
              <Row key={t.component_id} small label={`· ${t.code} ${(t.rate_ppm / 10000).toString()}%`} value={cedis(t.tax)} />
            ))}
            <div className="mt-2 flex items-end justify-between rounded-xl bg-brand px-4 py-3 text-white">
              <span className="text-sm font-semibold uppercase tracking-wide text-white/80">Total</span>
              <span className="text-4xl font-extrabold tabular-nums">{cedis(total)}</span>
            </div>
            {can('pos.discount') && cart.length > 0 && (
              <button type="button" onClick={() => setDiscountFor('cart')} className="mt-2 text-sm font-semibold text-brand hover:underline">
                {cartDiscount ? `Bill discount: ${cartDiscount.type === 'percent' ? `${cartDiscount.value}%` : `₵${cartDiscount.value}`} (change)` : 'Discount the whole bill'}
              </button>
            )}
          </div>

          <div className="space-y-2 px-4 pb-4 pt-1">
            {atWarehouse ? (
              <Button size="lg" className="h-14 w-full text-lg" disabled={!cart.length || blockedByShift || total <= 0} onClick={() => setPayOpen('cash')}>
                Take payment <span className="ml-2 text-sm font-normal opacity-80">F2</span>
              </Button>
            ) : (
              <div className="grid grid-cols-2 gap-2">
                <button type="button" disabled={!cart.length || blockedByShift || total <= 0} onClick={() => setPayOpen('cash')}
                  className="flex h-16 flex-col items-center justify-center rounded-xl bg-brand text-white shadow-sm hover:bg-brand-700 disabled:opacity-40">
                  <span className="text-lg font-bold">Cash</span><span className="text-xs opacity-80">F2</span>
                </button>
                <button type="button" disabled={!cart.length || blockedByShift || total <= 0} onClick={() => setPayOpen('momo')}
                  className="flex h-16 flex-col items-center justify-center rounded-xl bg-accent text-gray-900 shadow-sm hover:bg-accent-300 disabled:opacity-40">
                  <span className="text-lg font-bold">MoMo</span><span className="text-xs opacity-70">F3</span>
                </button>
              </div>
            )}
            <div className="grid grid-cols-3 gap-2">
              <Button variant="outline" disabled={!cart.length || offline || !can('pos.hold')} onClick={park} title={offline ? 'Parking needs the internet' : 'Park this sale (F4)'}>Park</Button>
              <Button variant="outline" disabled={offline || !can('pos.hold')} onClick={() => setHeldOpen(true)}>Parked</Button>
              <Button variant="outline" disabled={!cart.length} onClick={() => { if (window.confirm('Clear this sale?')) newSale(); focusCode(); }}>Clear</Button>
            </div>
            <p className="text-center text-[11px] text-gray-400">
              Catalogue: {net.catalogCount} products{net.catalogAt ? ` · ${dateTime(net.catalogAt)}` : ''}
              <button type="button" onClick={loadCatalog} disabled={offline} className="ml-2 font-semibold text-brand disabled:text-gray-400">Refresh</button>
            </p>
          </div>
        </aside>
      </div>

      {/* ---------- modals */}
      <PayModal open={Boolean(payOpen)} initialMethod={typeof payOpen === 'string' ? payOpen : 'cash'} onClose={() => setPayOpen(false)} total={total} methods={methods} customer={customer} atWarehouse={atWarehouse} offline={offline}
        onPay={async (payments) => { try { await submitSale(payments); } catch (e) { toast.error(e.message); } }} />

      <ManagerOverride
        request={override}
        onClose={() => { setOverride(null); pendingSubmit.current = null; pendingExtend.current = null; }}
        onApproved={async (token) => {
          setOverride(null);
          const ext = pendingExtend.current;
          pendingExtend.current = null;
          if (ext) { await extendShift(ext, token); return; }
          const p = pendingSubmit.current;
          pendingSubmit.current = null;
          if (p) { try { await submitSale(p, token); } catch (e) { toast.error(e.message); } }
        }}
      />

      <Modal open={Boolean(receipt)} title={receipt && receipt.provisional ? 'Sale saved offline' : 'Sale complete'} subtitle={receipt ? `Change: ${cedis(receipt.sale.change_given || 0)}` : ''}
        onClose={() => { setReceipt(null); focusCode(); }}
        footer={<>
          {atWarehouse && <Button variant="outline" onClick={async () => { if (!(await printA4Invoice(receipt))) toast.error('Allow pop-ups to print the invoice.'); }}>A4 invoice</Button>}
          <Button variant="outline" onClick={async () => { if (!(await printReceipt(receipt))) toast.error('Allow pop-ups to print the receipt.'); }}>Print receipt</Button>
          <Button onClick={() => { setReceipt(null); focusCode(); }} autoFocus>Next customer</Button>
        </>}>
        {receipt && (
          <>
            {receipt.sale.change_given > 0 && <p className="mb-3 rounded-lg bg-brand-50 p-3 text-center text-2xl font-bold text-brand">Give change: {cedis(receipt.sale.change_given)}</p>}
            <div className="max-h-[55vh] overflow-y-auto rounded-lg border border-gray-200"><Receipt data={receipt} /></div>
          </>
        )}
      </Modal>

      <DiscountModal
        target={discountFor}
        current={discountFor === 'cart' ? cartDiscount : (cart.find((l) => l.key === discountFor) || {}).discount}
        onClose={() => setDiscountFor(null)}
        onSave={(d) => { if (discountFor === 'cart') setCartDiscount(d); else setLineDiscount(discountFor, d); setDiscountFor(null); }}
      />

      <CustomerModal open={customerOpen} onClose={() => setCustomerOpen(false)} onPick={(c) => { setCustomer(c); setCustomerOpen(false); focusCode(); }} />

      <HeldModal open={heldOpen} locationId={locId} onClose={() => setHeldOpen(false)}
        onResume={(h) => { if (cart.length && !window.confirm('Replace the current sale with the parked one?')) return false; resumeCart(h); setHeldOpen(false); return true; }} />

      <CameraScan open={cameraOpen} onClose={() => { setCameraOpen(false); focusCode(); }} continuous
        onCode={(code) => { const p = catalog.byCode(code); if (p) { addProduct(p, 1); setScanError(null); } else setScanError(`No product with code “${code}”.`); }} />

      <TillLock open={locked} user={me.user} session={me.session} offline={offline} onUnlock={() => { setLocked(false); focusCode(); }}
        onSwitch={async () => { if (cart.length && !window.confirm('The current sale will be cleared. Switch cashier?')) return; await logout(); navigate('/login'); }} />

      <OutboxModal open={outboxOpen} onClose={() => setOutboxOpen(false)} shopSlug={shopSlug} offline={offline} />

      <ShiftModal mode={shiftModal} shift={shift} locationId={locId} offline={offline} me={me} isManager={can('shift.view_all')} onClose={() => setShiftModal(null)}
        onDone={(s) => { setShift(s); cache.set(`shift:${locId}`, s).catch(() => {}); setShiftModal(null); focusCode(); }} />
    </div>
  );
}

// Tile colours per category (brand green / gold family and calm neutrals), picked by name so a
// category keeps its colour on every till.
const TILE_TONES = [
  'bg-brand-50 text-brand-800', 'bg-accent-50 text-accent-700', 'bg-sky-50 text-sky-800', 'bg-rose-50 text-rose-800',
  'bg-violet-50 text-violet-800', 'bg-teal-50 text-teal-800', 'bg-orange-50 text-orange-800', 'bg-slate-100 text-slate-700',
];
const toneFor = (s) => TILE_TONES[[...String(s || '')].reduce((h, c) => (h * 31 + c.charCodeAt(0)) >>> 0, 7) % TILE_TONES.length];
const initials = (name) => String(name || '?').split(/\s+/).filter((w) => /[A-Za-z0-9]/.test(w)).slice(0, 2).map((w) => w[0].toUpperCase()).join('') || '?';

/** Tap-to-add product grid with category tabs (works offline from the till's catalogue). */
function ProductGrid({ version, loading, disabled, onPick }) {
  const [cat, setCat] = useState('');
  const [filter, setFilter] = useState('');
  const products = useMemo(() => catalog.all(), [version]); // eslint-disable-line react-hooks/exhaustive-deps
  const categories = useMemo(() => catalog.categories(), [version]); // eslint-disable-line react-hooks/exhaustive-deps
  const shown = useMemo(() => {
    const f = filter.trim().toLowerCase();
    return products.filter((p) => (!cat || p.category === cat) && (!f || p.name.toLowerCase().includes(f) || (p.sku || '').toLowerCase().includes(f)));
  }, [products, cat, filter]);
  const chip = (value, label, count) => (
    <button key={value || 'all'} type="button" onClick={() => setCat(value)}
      className={cx('shrink-0 rounded-full border px-3.5 py-1.5 text-sm font-semibold transition', cat === value ? 'border-brand bg-brand text-white' : 'border-gray-200 bg-white text-gray-700 hover:border-brand-200 hover:bg-brand-50')}>
      {label}<span className={cx('ml-1.5 text-xs', cat === value ? 'text-white/80' : 'text-gray-400')}>{count}</span>
    </button>
  );
  return (
    <div className="flex min-h-[16rem] flex-1 flex-col rounded-2xl bg-white shadow-sm">
      <div className="flex items-center gap-2 border-b border-gray-100 px-3 py-2.5">
        <div className="flex min-w-0 flex-1 gap-2 overflow-x-auto pb-0.5">
          {chip('', 'All', products.length)}
          {categories.map((c) => chip(c, c, products.filter((p) => p.category === c).length))}
        </div>
        <input value={filter} onChange={(e) => setFilter(e.target.value)} placeholder="Filter…" aria-label="Filter products"
          className="hidden h-9 w-36 rounded-lg border border-gray-200 bg-gray-50 px-3 text-sm focus:border-brand focus:bg-white md:block" />
      </div>
      <div className="min-h-0 flex-1 overflow-y-auto p-3">
        {loading && !products.length && <div className="grid place-items-center p-10 text-brand"><Spinner className="h-6 w-6" /></div>}
        {!loading && !shown.length && <p className="p-8 text-center text-sm text-gray-400">{products.length ? 'No products in this view.' : 'The catalogue is empty on this till. Press Refresh when online.'}</p>}
        <div className="grid grid-cols-2 gap-2.5 sm:grid-cols-3 xl:grid-cols-4 2xl:grid-cols-5">
          {shown.map((p) => {
            const stock = p.stock !== undefined && p.stock !== null ? Number(p.stock) : null;
            const out = stock !== null && stock <= 0;
            const low = stock !== null && !out && stock <= Math.max(Number(p.reorder_level) || 0, 5);
            return (
              <button key={p.id} type="button" disabled={disabled} onClick={() => onPick(p)}
                className={cx('group flex flex-col rounded-xl border bg-white p-2.5 text-left transition hover:-translate-y-0.5 hover:border-brand-200 hover:shadow-md active:translate-y-0 disabled:opacity-50',
                  out ? 'border-red-100' : 'border-gray-200')}>
                <div className="flex items-start justify-between gap-2">
                  <span className={cx('grid h-10 w-10 shrink-0 place-items-center rounded-lg text-sm font-extrabold', toneFor(p.category))}>{initials(p.name)}</span>
                  {stock !== null && (
                    <span className={cx('rounded-full px-2 py-0.5 text-[11px] font-semibold', out ? 'bg-red-50 text-red-700' : low ? 'bg-accent-50 text-accent-700' : 'bg-brand-50 text-brand-700')}>
                      {out ? 'Out' : low ? `Low · ${fmtQty(stock)}` : fmtQty(stock)}
                    </span>
                  )}
                </div>
                <p className="mt-2 line-clamp-2 min-h-[2.5rem] text-sm font-semibold leading-5 text-gray-900">{p.name}</p>
                <div className="mt-1 flex items-end justify-between gap-1">
                  <span className="truncate text-[11px] text-gray-400">{p.sku}</span>
                  <span className="shrink-0 text-base font-extrabold text-brand-800">{cedis(p.sell_price)}</span>
                </div>
              </button>
            );
          })}
        </div>
      </div>
    </div>
  );
}

function Row({ label, value, small, tone }) {
  return (
    <div className={cx('flex justify-between py-0.5', small ? 'text-xs text-gray-500' : 'text-sm text-gray-700', tone)}>
      <span>{label}</span><span className="font-medium">{value}</span>
    </div>
  );
}

/* ================================================================== payment */
function PayModal({ open, initialMethod = 'cash', onClose, total, methods, customer, atWarehouse, offline, onPay }) {
  const [method, setMethod] = useState('cash');
  const [split, setSplit] = useState(false);
  const [tendered, setTendered] = useState('');
  const [other, setOther] = useState({ method: 'momo', amount: '', momo_network: 'mtn', payer_phone: '', reference: '' });
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState(null);
  const tenderRef = useRef(null);

  useEffect(() => {
    if (open) {
      setMethod(methods.includes(initialMethod) ? initialMethod : 'cash'); setSplit(false); setTendered(''); setError(null); setBusy(false);
      setOther({ method: methods.includes('momo') ? 'momo' : methods[1], amount: '', momo_network: 'mtn', payer_phone: '', reference: '' });
      setTimeout(() => tenderRef.current && tenderRef.current.focus(), 50);
    }
  }, [open]); // eslint-disable-line react-hooks/exhaustive-deps

  const nonCashMethod = split ? other.method : method;
  const nonCashAmount = split ? Math.min(total, toPesewas(other.amount)) : method === 'cash' ? 0 : total;
  const cashDue = Math.max(0, total - nonCashAmount);
  const cashGiven = tendered === '' ? cashDue : toPesewas(tendered);
  const usesCash = method === 'cash' || split;
  const change = usesCash ? cashGiven - cashDue : 0;
  const quick = [...new Set([cashDue, Math.ceil(cashDue / 500) * 500, Math.ceil(cashDue / 1000) * 1000, Math.ceil(cashDue / 2000) * 2000, Math.ceil(cashDue / 5000) * 5000, Math.ceil(cashDue / 10000) * 10000])].filter((x) => x >= cashDue).slice(0, 5);

  async function pay() {
    setError(null);
    const payments = [];
    const needsDetails = !usesCash || split;
    if (needsDetails) {
      const m = nonCashMethod;
      if (m === 'momo' && !other.momo_network) return setError('Choose the MoMo network.');
      if (m === 'credit' && !customer) return setError('Choose the customer first — credit needs an account.');
      if (split && (nonCashAmount <= 0 || nonCashAmount >= total)) return setError(`Enter the ${m === 'momo' ? 'MoMo' : m} part (less than the total); the rest is cash.`);
      payments.push({
        method: m, amount: money(nonCashAmount), client_payment_uuid: uuid(),
        ...(m === 'momo' ? { momo_network: other.momo_network, payer_phone: other.payer_phone || null, reference: other.reference || null } : {}),
        ...(m === 'bank' ? { reference: other.reference || null } : {}),
      });
    }
    if (usesCash && cashDue > 0) {
      if (cashGiven < cashDue) return setError(`Cash is short by ${cedis(cashDue - cashGiven)}.`);
      payments.push({ method: 'cash', amount: money(cashGiven), client_payment_uuid: uuid() });
    }
    setBusy(true);
    try { await onPay(payments); } finally { setBusy(false); }
  }

  const label = { cash: 'Cash', momo: 'MoMo', bank: 'Bank transfer', credit: 'Credit (pay later)' };
  return (
    <Modal open={open} title={`Take payment · ${cedis(total)}`} subtitle={atWarehouse ? 'Warehouse: cash, MoMo, bank or credit' : 'Till: cash or MoMo only'} onClose={onClose}
      footer={<>
        <Button variant="outline" onClick={onClose}>Back</Button>
        <Button size="lg" loading={busy} onClick={pay}>{offline ? 'Complete (save offline)' : 'Complete sale'}</Button>
      </>}>
      <div className="space-y-4">
        {error && <Alert>{error}</Alert>}
        <div className="flex flex-wrap gap-2">
          {methods.map((m) => (
            <button key={m} type="button" onClick={() => { setMethod(m); setSplit(false); setError(null); }}
              disabled={m === 'credit' && offline}
              className={cx('rounded-lg border px-4 py-2 text-sm font-semibold disabled:opacity-40', !split && method === m ? 'border-brand bg-brand text-white' : 'border-gray-300 bg-white text-gray-800 hover:bg-gray-50')}>
              {label[m]}
            </button>
          ))}
          {methods.length > 1 && (
            <button type="button" onClick={() => { setSplit(true); setMethod('cash'); setError(null); }}
              className={cx('rounded-lg border px-4 py-2 text-sm font-semibold', split ? 'border-accent bg-accent text-white' : 'border-gray-300 bg-white text-gray-800 hover:bg-gray-50')}>
              Split
            </button>
          )}
        </div>

        {(!usesCash || split) && (
          <div className="space-y-3 rounded-lg border border-gray-200 p-3">
            {split && (
              <div className="flex gap-2">
                <select value={other.method} onChange={(e) => setOther({ ...other, method: e.target.value })} className="rounded-lg border-gray-300 text-sm">
                  {methods.filter((m) => m !== 'cash' && !(m === 'credit' && offline)).map((m) => <option key={m} value={m}>{label[m]}</option>)}
                </select>
                <Input className="flex-1" placeholder="Amount (₵)" inputMode="decimal" value={other.amount} onChange={(e) => setOther({ ...other, amount: e.target.value.replace(/[^\d.]/g, '') })} />
              </div>
            )}
            {nonCashMethod === 'momo' && (
              <>
                <div className="flex gap-2">
                  {NETWORKS.map(([k, n]) => (
                    <button key={k} type="button" onClick={() => setOther({ ...other, momo_network: k })}
                      className={cx('flex-1 rounded-lg border px-2 py-2 text-xs font-semibold', other.momo_network === k ? 'border-brand bg-brand-50 text-brand' : 'border-gray-300')}>{n}</button>
                  ))}
                </div>
                <div className="grid grid-cols-2 gap-2">
                  <Input label="Payer phone" placeholder="024 000 0000" inputMode="tel" value={other.payer_phone} onChange={(e) => setOther({ ...other, payer_phone: e.target.value })} />
                  <Input label="MoMo transaction ID" placeholder="From the SMS" value={other.reference} onChange={(e) => setOther({ ...other, reference: e.target.value })} />
                </div>
                <p className="text-xs text-gray-500">Confirm the MoMo SMS on the customer’s phone before completing.</p>
              </>
            )}
            {nonCashMethod === 'bank' && <Input label="Bank reference" value={other.reference} onChange={(e) => setOther({ ...other, reference: e.target.value })} />}
            {nonCashMethod === 'credit' && (
              customer
                ? <p className="text-sm">Charged to <b>{customer.name}</b>. Current balance {cedis(customer.debt_balance)} of {cedis(customer.credit_limit)} limit. Above the limit a manager must approve.</p>
                : <Alert tone="gold">Close this and add the customer first — credit needs an account.</Alert>
            )}
          </div>
        )}

        {usesCash && (
          <div className="space-y-2">
            <div className="flex items-baseline justify-between text-sm"><span>Cash due</span><span className="text-xl font-bold">{cedis(cashDue)}</span></div>
            <Input ref={tenderRef} label="Cash received (₵)" inputMode="decimal" placeholder={money(cashDue)} value={tendered}
              onChange={(e) => setTendered(e.target.value.replace(/[^\d.]/g, ''))} onKeyDown={(e) => { if (e.key === 'Enter') { e.preventDefault(); pay(); } }} />
            <div className="flex flex-wrap gap-2">
              {quick.map((q, i) => (
                <button key={q} type="button" onClick={() => setTendered(money(q))} className="rounded-lg border border-gray-300 px-3 py-1.5 text-sm font-semibold hover:bg-gray-50">
                  {i === 0 ? 'Exact' : cedis(q)}
                </button>
              ))}
            </div>
            <div className={cx('flex items-baseline justify-between rounded-lg p-3', change < 0 ? 'bg-red-50 text-red-700' : 'bg-brand-50 text-brand')}>
              <span className="font-semibold">{change < 0 ? 'Still to pay' : 'Change'}</span>
              <span className="text-3xl font-extrabold">{cedis(Math.abs(change))}</span>
            </div>
          </div>
        )}
      </div>
    </Modal>
  );
}

/* ================================================================== discount */
function DiscountModal({ target, current, onClose, onSave }) {
  const [type, setType] = useState('percent');
  const [value, setValue] = useState('');
  useEffect(() => { if (target) { setType((current && current.type) || 'percent'); setValue((current && current.value) || ''); } }, [target]); // eslint-disable-line react-hooks/exhaustive-deps
  return (
    <Modal open={Boolean(target)} title={target === 'cart' ? 'Discount the whole bill' : 'Discount this line'} subtitle="Above your limit a manager approves at payment." onClose={onClose}
      footer={<>
        {current && <Button variant="ghost" onClick={() => onSave(null)}>Remove discount</Button>}
        <Button variant="outline" onClick={onClose}>Cancel</Button>
        <Button onClick={() => onSave(value && Number(value) > 0 ? { type, value: type === 'percent' ? String(Number(value)) : money(toPesewas(value)) } : null)}>Apply</Button>
      </>}>
      <div className="flex gap-2">
        <select value={type} onChange={(e) => setType(e.target.value)} className="rounded-lg border-gray-300">
          <option value="percent">Percent (%)</option>
          <option value="amount">Amount (₵)</option>
        </select>
        <Input className="flex-1" autoFocus inputMode="decimal" value={value} onChange={(e) => setValue(e.target.value.replace(/[^\d.]/g, ''))} placeholder={type === 'percent' ? 'e.g. 5' : 'e.g. 2.00'} />
      </div>
    </Modal>
  );
}

/* ================================================================== customer */
function CustomerModal({ open, onClose, onPick }) {
  const [q, setQ] = useState('');
  const dq = useDebounced(q, 300);
  const [rows, setRows] = useState([]);
  const [loading, setLoading] = useState(false);
  useEffect(() => { if (open) { setQ(''); setRows([]); } }, [open]);
  useEffect(() => {
    if (!open) return;
    let live = true;
    setLoading(true);
    api.get('/v1/customers', { q: dq || undefined, per_page: 15 })
      .then((r) => { if (live) setRows(r.data || []); })
      .catch((e) => toast.error(e.message))
      .finally(() => { if (live) setLoading(false); });
    return () => { live = false; };
  }, [dq, open]);
  return (
    <Modal open={open} title="Choose customer" subtitle="Search by name or phone number" onClose={onClose}>
      <Input autoFocus value={q} onChange={(e) => setQ(e.target.value)} placeholder="Name or phone" />
      <div className="mt-3 max-h-80 overflow-y-auto">
        {loading && <div className="grid place-items-center p-6 text-brand"><Spinner /></div>}
        {!loading && !rows.length && <p className="p-4 text-center text-sm text-gray-500">No customers found. Add customers on the Customers page.</p>}
        {rows.map((c) => (
          <button key={c.id} type="button" onClick={() => onPick(c)} className="flex w-full items-center justify-between rounded-lg px-3 py-2 text-left hover:bg-brand-50">
            <span>
              <span className="block font-medium">{c.name}</span>
              <span className="text-xs text-gray-500">{c.phone_display || c.phone || ''} · {c.loyalty_points} pts</span>
            </span>
            <span className="text-right text-xs">
              {c.credit_limit > 0 ? <>Owes {cedis(c.debt_balance)}<br />Limit {cedis(c.credit_limit)}</> : <span className="text-gray-400">No credit account</span>}
            </span>
          </button>
        ))}
      </div>
    </Modal>
  );
}

/* ================================================================== parked sales */
function HeldModal({ open, locationId, onClose, onResume }) {
  const [rows, setRows] = useState(null);
  const load = useCallback(() => {
    setRows(null);
    api.get('/v1/held-sales', { location_id: locationId }).then((r) => setRows(r.data || [])).catch((e) => { toast.error(e.message); setRows([]); });
  }, [locationId]);
  useEffect(() => { if (open) load(); }, [open, load]);
  async function resume(h) {
    try {
      const r = await api.post(`/v1/held-sales/${h.id}/resume`, {});
      onResume(r.data);
    } catch (e) { toast.error(e.message); }
  }
  async function discard(h) {
    if (!window.confirm('Discard this parked sale?')) return;
    try { await api.del(`/v1/held-sales/${h.id}`); load(); } catch (e) { toast.error(e.message); }
  }
  return (
    <Modal open={open} title="Parked sales" subtitle="Customers who stepped away from the counter" onClose={onClose}>
      {rows === null && <div className="grid place-items-center p-6 text-brand"><Spinner /></div>}
      {rows && !rows.length && <p className="p-4 text-center text-sm text-gray-500">No parked sales at this location.</p>}
      <ul className="divide-y divide-gray-100">
        {(rows || []).map((h) => (
          <li key={h.id} className="flex items-center justify-between gap-2 py-2">
            <div>
              <p className="font-medium">{h.label || `Parked #${h.id}`}</p>
              <p className="text-xs text-gray-500">{h.item_count} items · {cedis(h.total_preview)} · {dateTime(h.created_at)}{h.user ? ` · ${h.user}` : ''}{h.customer ? ` · ${h.customer}` : ''}</p>
            </div>
            <div className="flex gap-2">
              <Button size="sm" onClick={() => resume(h)}>Resume</Button>
              <Button size="sm" variant="ghost" onClick={() => discard(h)}>Discard</Button>
            </div>
          </li>
        ))}
      </ul>
    </Modal>
  );
}

/* ================================================================== offline outbox */
function OutboxModal({ open, onClose, shopSlug, offline }) {
  const net = useOffline();
  const [rows, setRows] = useState([]);
  const load = useCallback(() => outbox.list().then((r) => setRows((r || []).sort((a, b) => b.created_at.localeCompare(a.created_at)))), []);
  useEffect(() => { if (open) load(); }, [open, load, net.pending, net.rejected]);
  return (
    <Modal open={open} title="Offline sales on this till" wide onClose={onClose}
      subtitle={offline ? 'You are offline. These upload automatically when the connection returns.' : `Last upload ${net.lastSyncAt ? dateTime(net.lastSyncAt) : 'not yet'}.`}
      footer={<>
        <Button variant="outline" onClick={onClose}>Close</Button>
        <Button loading={net.syncing} disabled={offline || !net.pending} onClick={() => syncOutbox(shopSlug).then((r) => { toast.ok(`${r.synced || 0} uploaded`); load(); })}>Upload now</Button>
      </>}>
      {net.lastError && <Alert className="mb-3">{net.lastError}</Alert>}
      {!rows.length && <p className="p-4 text-center text-sm text-gray-500">Nothing waiting. Every sale on this till has reached the server.</p>}
      <ul className="divide-y divide-gray-100">
        {rows.map((x) => (
          <li key={x.client_uuid} className="flex items-center justify-between gap-3 py-2 text-sm">
            <div>
              <p className="font-semibold">{x.payload.client_ref} <Badge tone={x.status === 'rejected' ? 'red' : 'gold'}>{x.status === 'rejected' ? 'needs attention' : 'waiting'}</Badge></p>
              <p className="text-xs text-gray-500">{dateTime(x.created_at)} · {x.payload.items.length} items · {x.payload.payments.map((p) => `${p.method} ₵${p.amount}`).join(', ')}</p>
              {x.error && <p className="text-xs text-red-600">{x.error}</p>}
            </div>
            {x.status === 'rejected' && (
              <div className="flex gap-2">
                <Button size="sm" variant="outline" onClick={() => outbox.retry(x.client_uuid).then(load)}>Retry</Button>
                <Button size="sm" variant="ghost" onClick={() => { if (window.confirm('Discard this sale? It will not be recorded. Only do this after a manager has checked it.')) outbox.discard(x.client_uuid).then(load); }}>Discard</Button>
              </div>
            )}
          </li>
        ))}
      </ul>
    </Modal>
  );
}

/* ================================================================== shift */
/** Is the local time inside a template's start–end (overnight shifts wrap past midnight)? */
function inWindow(t) {
  const now = new Date();
  const m = now.getHours() * 60 + now.getMinutes();
  const [sh, sm] = t.start.split(':').map(Number);
  const [eh, em] = t.end.split(':').map(Number);
  const a = sh * 60 + sm; const b = eh * 60 + em;
  return a < b ? m >= a - 60 && m < b : m >= a - 60 || m < b;
}
function ShiftModal({ mode, shift, locationId, offline, me, isManager, onClose, onDone }) {
  const templates = (me && me.settings && Array.isArray(me.settings.shift_templates)) ? me.settings.shift_templates : [];
  const timer = (me && me.settings && me.settings.shift_timer) || {};
  const timed = timer.enabled !== false && templates.length > 0;
  const assigned = me && me.user ? me.user.shift_template : null;
  const assignedTpl = templates.find((t) => t.key === assigned) || null;
  const locked = Boolean(assignedTpl) && !isManager;
  const allowNone = isManager || timer.require_shift_time === false;
  const [tplKey, setTplKey] = useState('');
  const [amount, setAmount] = useState('');
  const [notes, setNotes] = useState('');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState(null);
  const [result, setResult] = useState(null);
  const [x, setX] = useState(null);
  useEffect(() => {
    if (mode) { setAmount(''); setNotes(''); setError(null); setResult(null); setX(null); setTplKey(assignedTpl ? assignedTpl.key : (allowNone ? '' : ((templates.find((t) => inWindow(t)) || templates[0] || {}).key || ''))); }
    if (mode === 'close' && shift && !offline) api.get(`/v1/shifts/${shift.id}/x-report`).then((r) => setX(r.data)).catch(() => {});
  }, [mode]); // eslint-disable-line react-hooks/exhaustive-deps

  async function submit(e) {
    e.preventDefault();
    setBusy(true); setError(null);
    try {
      if (mode === 'open') {
        const r = await api.post('/v1/shifts/open', { location_id: locationId, opening_float: money(toPesewas(amount || '0')), client_uuid: uuid(), notes: notes || null,
          ...(timed ? { shift_template: tplKey || null } : {}) });
        const sc = r.data && r.data.schedule;
        toast.ok(sc ? `Shift opened: ${sc.name || 'shift'} until ${new Date(sc.end).toLocaleTimeString('en-GH', { hour: '2-digit', minute: '2-digit', hour12: false })}. Happy selling!` : 'Shift opened. Happy selling!');
        onDone(r.data);
      } else {
        const r = await api.post(`/v1/shifts/${shift.id}/close`, { counted_cash: money(toPesewas(amount || '0')), notes: notes || null });
        setResult(r.data);
      }
    } catch (err) {
      setError(err instanceof ApiError && err.status === 0 ? 'Opening and closing a shift needs the internet.' : err.message);
    } finally { setBusy(false); }
  }

  if (result) {
    const diff = result.over_short;
    return (
      <Modal open title="Shift closed" onClose={() => onDone(null)} footer={<Button onClick={() => onDone(null)}>Done</Button>}>
        <div className="space-y-2 text-sm">
          <Row label="Expected cash in drawer" value={cedis(result.expected_cash)} />
          <Row label="You counted" value={cedis(result.counted_cash)} />
          <div className={cx('flex justify-between rounded-lg p-3 text-lg font-bold', diff === 0 ? 'bg-brand-50 text-brand' : 'bg-red-50 text-red-700')}>
            <span>{diff === 0 ? 'Balanced' : diff > 0 ? 'Over' : 'Short'}</span><span>{cedis(Math.abs(diff || 0))}</span>
          </div>
          {result.signoff_required && <Alert tone="gold">The difference is above the limit: a manager must sign off this shift on the Shifts page.</Alert>}
        </div>
      </Modal>
    );
  }
  return (
    <Modal open={Boolean(mode)} title={mode === 'open' ? 'Open shift' : `Close shift #${shift ? shift.id : ''}`} onClose={onClose}
      subtitle={mode === 'open' ? 'Count the cash in the drawer before the first sale.' : 'Count all the cash in the drawer. The expected amount is shown after you submit (blind count).'}>
      <form onSubmit={submit} className="space-y-4">
        {error && <Alert>{error}</Alert>}
        {offline && <Alert tone="gold">You are offline. Shifts open and close online; you can keep selling on the current shift.</Alert>}
        {mode === 'close' && x && (
          <div className="rounded-lg bg-gray-50 p-3 text-sm">
            <Row label="Sales on this shift" value={`${(x.figures && x.figures.sales_count) || 0}`} />
            {x.figures && x.figures.by_method && Object.entries(x.figures.by_method).map(([m, v]) => <Row key={m} small label={m} value={cedis(v)} />)}
          </div>
        )}
        {mode === 'open' && timed && (
          <label className="block text-sm font-medium text-gray-700">
            Shift time
            <select value={tplKey} onChange={(e) => setTplKey(e.target.value)} disabled={locked} required={!allowNone}
              className="mt-1 block w-full rounded-lg border-gray-300 text-sm disabled:bg-gray-100">
              {allowNone && <option value="">No fixed time (manager)</option>}
              {!allowNone && !tplKey && <option value="">Choose your shift…</option>}
              {templates.map((t) => <option key={t.key} value={t.key}>{t.name} · {t.start} – {t.end}{t.key === assigned ? ' (your shift)' : ''}</option>)}
            </select>
            <span className="mt-1 block text-xs font-normal text-gray-500">
              {locked ? 'Your manager gave you this shift. ' : ''}A countdown runs to the closing time; at zero you are signed out of the till.
            </span>
          </label>
        )}
        <Input autoFocus label={mode === 'open' ? 'Opening float (₵)' : 'Cash counted (₵)'} inputMode="decimal" value={amount} onChange={(e) => setAmount(e.target.value.replace(/[^\d.]/g, ''))} required />
        <Input label="Notes (optional)" value={notes} onChange={(e) => setNotes(e.target.value)} />
        <div className="flex justify-end gap-2">
          <Button type="button" variant="outline" onClick={onClose}>Cancel</Button>
          <Button type="submit" loading={busy} disabled={offline}>{mode === 'open' ? 'Open shift' : 'Close shift'}</Button>
        </div>
      </form>
    </Modal>
  );
}
