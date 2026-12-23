// "Something changed" signal. Every successful write through the API client calls
// emitChange(); dashboards and lists subscribe with onChange() and refetch. Uses a
// BroadcastChannel so other tabs on this computer (e.g. the dashboard on a second screen)
// refresh too. Changes made on OTHER devices are picked up by the polling in useLive().
const CHANNEL = 'saas-pos-changes';
const bc = typeof BroadcastChannel !== 'undefined' ? new BroadcastChannel(CHANNEL) : null;
const listeners = new Set();

const QUIET = [/^\/v1\/auth\//, /^\/v1\/admin\/auth\//, /^\/v1\/client-errors/, /^\/v1\/labels/, /^\/v1\/devices\/heartbeat/];

function fire(detail) {
  listeners.forEach((fn) => {
    try { fn(detail); } catch { /* a broken listener must not stop the others */ }
  });
}

export function emitChange(path) {
  if (QUIET.some((r) => r.test(path))) return;
  const detail = { path, at: Date.now() };
  // Let the response settle (and the server commit) before everyone refetches.
  setTimeout(() => fire(detail), 150);
  if (bc) bc.postMessage(detail);
}

if (bc) bc.onmessage = (e) => fire(e.data);

export function onChange(fn) {
  listeners.add(fn);
  return () => listeners.delete(fn);
}

// ---------------------------------------------------------------- server-sent events
// lib/sse.js streams changes made on OTHER devices (tills, other managers) from the server.
// While that stream is up, useLive() skips its polling; when it drops, polling takes over again.
let streamUp = false;
export const isStreamConnected = () => streamUp;
export function setStreamConnected(up) { streamUp = Boolean(up); }

/** A change reported by the server stream: refresh screens in this tab only. */
export function emitRemoteChange(detail) {
  fire({ ...detail, remote: true, at: Date.now() });
}
