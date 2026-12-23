// Print helper for documents that need their own page layout (A4 invoices, shelf labels).
// The production CSP forbids inline <style> and <script>, and an about:blank pop-up inherits
// that policy, so the layout comes from a static stylesheet in /print/ and print() is called
// from this window once that stylesheet has loaded.
/** Open the pop-up synchronously inside the click handler (pop-up blockers), fill it later. */
export function reservePrintWindow(width = 900, height = 1100) {
  return window.open('', '_blank', `width=${width},height=${height}`);
}

export function openPrintWindow({ title, stylesheet, bodyClass = '', html, width = 900, height = 1100, win = null }) {
  const w = win || reservePrintWindow(width, height);
  if (!w) return false;
  const safeTitle = String(title || 'Print').replace(/[<&>"]/g, '');
  w.document.open();
  w.document.write(`<!DOCTYPE html><html><head><meta charset="utf-8"><title>${safeTitle}</title><link rel="stylesheet" href="${stylesheet}"></head><body class="${bodyClass}">${html}</body></html>`);
  w.document.close();
  let printed = false;
  const go = () => {
    if (printed || w.closed) return;
    printed = true;
    w.focus();
    w.print();
  };
  const link = w.document.querySelector('link[rel="stylesheet"]');
  if (link) {
    link.addEventListener('load', () => setTimeout(go, 100));
    link.addEventListener('error', go);
  }
  setTimeout(go, 1500); // fallback if the load event was missed (cached stylesheet)
  return true;
}
