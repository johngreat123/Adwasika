// Till → customer-facing display. The POS publishes the current basket; /display (opened in a
// second window on the customer screen of the same computer) shows it. Works fully offline:
// BroadcastChannel between windows of one browser, with localStorage as the fallback and as the
// last known state when the display window is opened mid-sale.
const NAME = 'saas-pos.customer-display';
const hasBC = typeof window !== 'undefined' && 'BroadcastChannel' in window;
let channel = null;

/** state: { status: 'idle'|'cart'|'paid', shop, branch, lines:[{name,qty,unit_price,total}], subtotal, discount, total, paid, change } */
export function publishDisplay(state) {
  const msg = { ...state, at: Date.now() };
  if (hasBC) {
    if (!channel) channel = new BroadcastChannel(NAME);
    channel.postMessage(msg);
  }
  try { localStorage.setItem(NAME, JSON.stringify(msg)); } catch { /* storage full or blocked */ }
}

export function lastDisplayState() {
  try { return JSON.parse(localStorage.getItem(NAME) || 'null'); } catch { return null; }
}

export function subscribeDisplay(fn) {
  if (hasBC) {
    const c = new BroadcastChannel(NAME);
    c.onmessage = (e) => fn(e.data);
    return () => c.close();
  }
  const onStorage = (e) => {
    if (e.key !== NAME || !e.newValue) return;
    try { fn(JSON.parse(e.newValue)); } catch { /* ignore malformed */ }
  };
  window.addEventListener('storage', onStorage);
  return () => window.removeEventListener('storage', onStorage);
}

export function openCustomerDisplay() {
  const w = window.open('/display', 'saas-pos-display', 'popup,width=1024,height=700');
  if (!w) return false;
  w.focus();
  return true;
}
