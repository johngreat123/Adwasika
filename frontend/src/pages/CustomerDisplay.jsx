// Customer-facing second screen. Open it from the till (monitor icon) and drag the window onto
// the screen facing the customer, then press F11. It shows only what the customer should see:
// items, totals and change. Fed by lib/display.js — no login and no network needed.
import { useEffect, useState } from 'react';
import { lastDisplayState, subscribeDisplay } from '../lib/display';
import { cedis, qty as fmtQty } from '../lib/money';

export default function CustomerDisplay() {
  const [s, setS] = useState(() => lastDisplayState() || { status: 'idle', lines: [] });
  const [clock, setClock] = useState(() => new Date());
  useEffect(() => subscribeDisplay(setS), []);
  useEffect(() => { const t = setInterval(() => setClock(new Date()), 30000); return () => clearInterval(t); }, []);
  useEffect(() => { document.title = 'Customer display'; }, []);

  const lines = s.lines || [];
  const recent = lines.slice(-8);
  return (
    <div className="flex h-screen flex-col bg-gray-50 text-gray-900">
      <header className="flex items-center justify-between bg-brand px-8 py-4 text-white">
        <div>
          <p className="text-2xl font-bold">{s.shop || 'Welcome'}</p>
          {s.branch && <p className="text-sm opacity-80">{s.branch}</p>}
        </div>
        <p className="text-lg font-semibold">{clock.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' })}</p>
      </header>

      {s.status === 'paid' ? (
        <main className="grid flex-1 place-items-center p-8 text-center">
          <div>
            <p className="text-4xl font-bold text-brand">Thank you!</p>
            <div className="mt-8 grid grid-cols-3 gap-6 text-left">
              <Big label="Total" value={cedis(s.total)} />
              <Big label="Paid" value={cedis(s.paid)} />
              <Big label="Your change" value={cedis(s.change)} accent />
            </div>
            <p className="mt-8 text-lg text-gray-500">Please take your receipt.</p>
          </div>
        </main>
      ) : s.status === 'cart' && lines.length ? (
        <main className="flex min-h-0 flex-1 gap-6 p-6">
          <section className="flex-1 overflow-hidden rounded-2xl bg-white shadow-sm">
            <table className="w-full text-xl">
              <thead className="bg-gray-100 text-left text-sm uppercase text-gray-500">
                <tr><th className="px-5 py-3">Item</th><th className="px-3 py-3 text-center">Qty</th><th className="px-3 py-3 text-right">Price</th><th className="px-5 py-3 text-right">Total</th></tr>
              </thead>
              <tbody>
                {lines.length > recent.length && (
                  <tr><td colSpan={4} className="px-5 py-2 text-sm text-gray-400">… {lines.length - recent.length} earlier item(s)</td></tr>
                )}
                {recent.map((l, i) => (
                  <tr key={i} className={i === recent.length - 1 ? 'border-t border-gray-100 bg-brand-50 font-semibold' : 'border-t border-gray-100'}>
                    <td className="px-5 py-3">{l.name}</td>
                    <td className="px-3 py-3 text-center">{fmtQty(l.qty)}</td>
                    <td className="px-3 py-3 text-right">{cedis(l.unit_price)}</td>
                    <td className="px-5 py-3 text-right">{cedis(l.total)}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          </section>
          <aside className="flex w-96 flex-col justify-end gap-3 rounded-2xl bg-white p-6 shadow-sm">
            {s.customer && <p className="text-lg text-gray-600">Hello, <b>{s.customer}</b></p>}
            <div className="flex justify-between text-lg"><span className="text-gray-500">Items</span><span>{lines.length}</span></div>
            <div className="flex justify-between text-lg"><span className="text-gray-500">Subtotal</span><span>{cedis(s.subtotal)}</span></div>
            {s.discount > 0 && <div className="flex justify-between text-lg text-accent"><span>You save</span><span>−{cedis(s.discount)}</span></div>}
            <div className="mt-4 border-t border-gray-200 pt-4">
              <p className="text-sm font-semibold uppercase text-gray-500">To pay</p>
              <p className="text-6xl font-extrabold text-brand">{cedis(s.total)}</p>
            </div>
            <p className="text-sm text-gray-500">We accept cash and Mobile Money.</p>
          </aside>
        </main>
      ) : (
        <main className="grid flex-1 place-items-center p-8 text-center">
          <div>
            <p className="text-5xl font-bold text-brand">Welcome</p>
            <p className="mt-4 text-2xl text-gray-500">Your items will appear here as they are scanned.</p>
          </div>
        </main>
      )}
      <footer className="bg-accent px-8 py-2 text-center text-sm font-semibold text-white">Please check your items and change before leaving the counter.</footer>
    </div>
  );
}

function Big({ label, value, accent }) {
  return (
    <div className={`rounded-2xl p-6 ${accent ? 'bg-brand text-white' : 'bg-white shadow-sm'}`}>
      <p className={`text-sm font-semibold uppercase ${accent ? 'opacity-80' : 'text-gray-500'}`}>{label}</p>
      <p className="mt-2 text-4xl font-extrabold">{value}</p>
    </div>
  );
}
