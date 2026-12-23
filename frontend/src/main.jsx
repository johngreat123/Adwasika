import React from 'react';
import ReactDOM from 'react-dom/client';
import { BrowserRouter, Route, Routes } from 'react-router-dom';
import App from './App';
import AdminApp from './admin/AdminApp';
import { realm } from './lib/api';
import './index.css';
import { api } from './lib/api';

// Report uncaught errors (scrubbed server-side) so problems on tills are visible.
const report = (message, stack) => api.anon('POST', '/v1/client-errors', { message: String(message).slice(0, 500), stack: stack ? String(stack).slice(0, 8000) : undefined, url: location.pathname, app_version: '1.0.0' }).catch(() => {});
window.addEventListener('error', (e) => report(e.message, e.error && e.error.stack));
window.addEventListener('unhandledrejection', (e) => report((e.reason && e.reason.message) || 'Unhandled rejection', e.reason && e.reason.stack));

// Offline support: the service worker caches the app so the till opens with no internet.
// Only in production builds (the dev server's hot reload does not mix with a cache).
if (import.meta.env.PROD && 'serviceWorker' in navigator && realm === 'tenant') {
  window.addEventListener('load', () => navigator.serviceWorker.register('/sw.js').catch(() => {}));
}

ReactDOM.createRoot(document.getElementById('root')).render(
  <React.StrictMode>
    {realm === 'admin' ? (
      <BrowserRouter>
        <Routes>
          <Route path="/super-admin/*" element={<AdminApp />} />
        </Routes>
      </BrowserRouter>
    ) : (
      <BrowserRouter>
        <App />
      </BrowserRouter>
    )}
  </React.StrictMode>,
);
