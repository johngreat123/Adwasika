// Live updates from the server (server-sent events).
//
// 1. POST /v1/events/ticket (normal sign-in + device proof) → a short-lived signed ticket.
//    EventSource cannot send an Authorization header and the app uses no cookies, so the
//    ticket travels in the URL; it is bound to this sign-in and dies with it.
// 2. new EventSource('/api/v1/events/stream?ticket=…'). Each connection lasts ~25 s on shared
//    hosting, then the browser reconnects by itself with Last-Event-ID, so nothing is missed.
// 3. "change" events (a sale at a till, a transfer received, a product edited …) refresh the
//    open screens through lib/live; "notification" events also pop a toast.
// If the stream fails (offline, old proxy), screens fall back to polling every 30 s.
import { useEffect, useState } from 'react';
import { request } from './api';
import { emitRemoteChange, setStreamConnected } from './live';

let es = null;
let ticket = null;          // { ticket, expires_at }
let lastId = null;          // "auditId:notificationId"
let wanted = false;
let retryTimer = null;
let renewTimer = null;
let failures = 0;
let status = 'off';         // off | connecting | live | down
const statusListeners = new Set();
const notifyListeners = new Set();
let pendingChanges = [];
let flushTimer = null;

function setStatus(s) {
  if (s === status) return;
  status = s;
  setStreamConnected(s === 'live');
  statusListeners.forEach((fn) => { try { fn(s); } catch { /* ignore */ } });
}

function closeSource() {
  if (es) { es.close(); es = null; }
  clearTimeout(renewTimer);
}

function scheduleRetry() {
  clearTimeout(retryTimer);
  if (!wanted) return;
  failures += 1;
  const delay = Math.min(60000, 2000 * 2 ** Math.min(failures - 1, 5)) + Math.floor(Math.random() * 1000);
  retryTimer = setTimeout(connect, delay);
}

// Many audit rows arrive together (a sale writes several): refresh screens once.
function queueChange(data) {
  pendingChanges.push(data);
  clearTimeout(flushTimer);
  flushTimer = setTimeout(() => {
    const batch = pendingChanges;
    pendingChanges = [];
    emitRemoteChange({ path: 'sse', events: batch });
  }, 400);
}

async function connect() {
  clearTimeout(retryTimer);
  if (!wanted) return;
  if (typeof EventSource === 'undefined') { setStatus('down'); return; }
  if (!navigator.onLine) { setStatus('down'); return; }
  setStatus('connecting');
  try {
    const fresh = !ticket || Date.parse(ticket.expires_at) - Date.now() < 120000;
    if (fresh) {
      const r = await request('POST', '/v1/events/ticket', {}, { idem: false });
      ticket = r.data;
      if (!lastId) lastId = r.data.last_id;
    }
  } catch {
    setStatus('down');
    scheduleRetry();
    return;
  }
  if (!wanted) return;
  closeSource();
  const url = `/api/v1/events/stream?ticket=${encodeURIComponent(ticket.ticket)}${lastId ? `&last_id=${encodeURIComponent(lastId)}` : ''}`;
  const src = new EventSource(url);
  es = src;
  src.addEventListener('hello', (e) => {
    failures = 0;
    if (e.lastEventId) lastId = e.lastEventId;
    setStatus('live');
  });
  src.addEventListener('change', (e) => {
    if (e.lastEventId) lastId = e.lastEventId;
    let data = null;
    try { data = JSON.parse(e.data); } catch { return; }
    // My own writes already refreshed this tab (lib/api emits them locally).
    if (!data.mine) queueChange(data);
  });
  src.addEventListener('notification', (e) => {
    if (e.lastEventId) lastId = e.lastEventId;
    let data = null;
    try { data = JSON.parse(e.data); } catch { return; }
    notifyListeners.forEach((fn) => { try { fn(data); } catch { /* ignore */ } });
    queueChange({ entity: 'notification', id: data.id });
  });
  src.addEventListener('bye', (e) => { if (e.lastEventId) lastId = e.lastEventId; });
  src.addEventListener('expired', () => { ticket = null; closeSource(); connect(); });
  src.onerror = () => {
    // CONNECTING: the browser is reconnecting by itself (normal every ~25 s).
    // CLOSED: the server refused (ticket expired / signed out) → new ticket after a pause.
    if (src.readyState === EventSource.CLOSED) {
      if (es === src) es = null;
      ticket = null;
      setStatus('down');
      scheduleRetry();
    }
  };
  // Renew the ticket before it expires so a reconnect never uses a dead one.
  const msLeft = Date.parse(ticket.expires_at) - Date.now() - 90000;
  renewTimer = setTimeout(() => { ticket = null; connect(); }, Math.max(30000, msLeft));
}

function onOnline() { if (wanted) { failures = 0; connect(); } }
function onOffline() { closeSource(); setStatus('down'); }

export function startLiveStream() {
  if (wanted) return;
  wanted = true;
  window.addEventListener('online', onOnline);
  window.addEventListener('offline', onOffline);
  connect();
}

export function stopLiveStream() {
  wanted = false;
  clearTimeout(retryTimer);
  closeSource();
  ticket = null;
  lastId = null;
  failures = 0;
  window.removeEventListener('online', onOnline);
  window.removeEventListener('offline', onOffline);
  setStatus('off');
}

export function useLiveStatus() {
  const [s, setS] = useState(status);
  useEffect(() => { statusListeners.add(setS); setS(status); return () => { statusListeners.delete(setS); }; }, []);
  return s;
}

/** fn({ id, kind, title, link, at }) for each new notification for this user. */
export function onLiveNotification(fn) {
  notifyListeners.add(fn);
  return () => notifyListeners.delete(fn);
}
