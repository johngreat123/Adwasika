// Print a sale receipt on a thermal POS printer (Epson TM series, Xprinter, Sunmi, 58 mm mobile
// printers) from its own window with a dedicated stylesheet (public/print/receipt.css).
// Same payload as the on-screen receipt (/v1/sales/{id}/receipt or the provisional offline one).
// Paper: data.settings.paper — '80mm' (default) | '58mm' | 'a4' (A4 goes to the tax-invoice layout).
import QRCode from 'qrcode';
import { cedis, qty as fmtQty, dateTime } from '../lib/money';
import { openPrintWindow, reservePrintWindow } from '../lib/printWindow';
import { printA4Invoice } from './InvoiceA4';

const esc = (v) => String(v ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
const METHOD = { cash: 'Cash', momo: 'Mobile Money', card: 'Card', credit: 'Credit (pay later)', bank: 'Bank transfer', loyalty: 'Points' };
const NET = { mtn: 'MTN', telecel: 'Telecel', at: 'AT' };

function kv(k, v, cls = '') {
  return `<tr class="${cls}"><td class="k">${esc(k)}</td><td class="v">${v}</td></tr>`;
}

export function receiptHtml(data, qr, paper) {
  const { shop, branch, sale } = data;
  const s = data.settings || {};
  const type = sale.sale_type === 'refund' ? 'REFUND' : sale.sale_type === 'void' ? 'VOID' : null;
  const credit = (sale.payments || []).some((p) => p.method === 'credit');
  const addr = (branch && branch.address) || shop.address;
  const phone = (branch && branch.phone) || shop.phone;

  const items = sale.items.map((i) => {
    const disc = i.line_discount ? Math.abs(i.line_discount) : 0;
    return `<tr class="name"><td colspan="2">${esc(i.name)}${i.sku ? ` <span class="sku">${esc(i.sku)}</span>` : ''}</td></tr>
      <tr class="calc"><td class="q">${esc(fmtQty(i.qty))}${i.unit && i.unit !== 'pcs' ? ` ${esc(i.unit)}` : ''} × ${esc(cedis(i.unit_price))}</td><td class="r">${esc(cedis(i.line_total))}</td></tr>
      ${disc ? `<tr class="disc"><td>&nbsp;&nbsp;Discount</td><td class="r">-${esc(cedis(disc))}</td></tr>` : ''}`;
  }).join('');

  const taxes = s.show_tax_breakdown === false ? '' : (sale.taxes || []).map((t) =>
    kv(`${t.code} ${Number(t.rate).toString()}%${sale.prices_include_tax ? ' (incl.)' : ''}`, esc(cedis(t.tax_amount)), 'tax')).join('');

  const pays = (sale.payments || []).map((p) => {
    const label = `${METHOD[p.method] || p.method}${p.momo_network ? ` (${NET[p.momo_network] || p.momo_network})` : ''}`;
    return kv(label, esc(cedis(p.tendered != null ? p.tendered : p.amount)))
      + (p.reference ? kv('  Ref', `<span class="small">${esc(p.reference)}</span>`, 'tax') : '');
  }).join('');

  const count = sale.items.reduce((n, i) => n + Number(i.qty || 0), 0);
  return `<div class="rc">
  <div class="hdr c">
    ${s.show_logo !== false && shop.logo_url ? `<img class="logo" src="${esc(shop.logo_url)}" alt="">` : ''}
    <p class="shop">${esc(shop.name)}</p>
    ${branch ? `<p class="b">${esc(branch.name)}</p>` : ''}
    ${addr ? `<p>${esc(addr)}</p>` : ''}
    ${phone ? `<p>Tel: ${esc(phone)}</p>` : ''}
    ${shop.tin ? `<p>TIN: ${esc(shop.tin)}</p>` : ''}
    ${data.receipt_header ? `<p class="b">${esc(data.receipt_header)}</p>` : ''}
  </div>
  <div class="title">${type ? `*** ${type} ***` : credit ? 'CREDIT SALE' : 'SALES RECEIPT'}</div>
  ${data.provisional ? '<div class="flag">PROVISIONAL — SAVED OFFLINE</div>' : ''}
  <table>
    ${kv('Receipt', `<span class="b">${esc(sale.sale_no)}</span>`)}
    ${sale.original_sale_no ? kv('Original', esc(sale.original_sale_no)) : ''}
    ${kv('Date', esc(dateTime(sale.created_at)))}
    ${sale.cashier ? kv('Cashier', esc(sale.cashier.name)) : ''}
    ${sale.customer ? kv('Customer', esc(sale.customer.name)) : ''}
  </table>
  <hr class="hr2">
  <table class="items">
    <tr class="head"><td>Item / Qty × Price</td><td class="r">Amount</td></tr>
    ${items}
  </table>
  <hr class="hr">
  <table class="tot">
    ${kv(`Subtotal (${esc(fmtQty(count))} items)`, esc(cedis(sale.subtotal)))}
    ${sale.discount_total ? kv('Discount', `-${esc(cedis(Math.abs(sale.discount_total)))}`) : ''}
    ${taxes}
    <tr class="grand"><td>TOTAL</td><td class="r">${esc(cedis(sale.total))}</td></tr>
    ${pays}
    ${sale.change_given ? `<tr class="change"><td>CHANGE</td><td class="r">${esc(cedis(sale.change_given))}</td></tr>` : ''}
  </table>
  ${credit ? `<hr class="hr"><p class="c b">Balance on account${sale.due_date ? ` — due ${esc(sale.due_date)}` : ''}</p>` : ''}
  <hr class="hr">
  <div class="c foot">
    ${qr ? `<img class="qr" src="${qr}" alt="">` : ''}
    ${data.verify_code ? `<p>Verify code: <span class="code">${esc(data.verify_code)}</span></p>` : ''}
    ${qr ? '<p class="small">Scan to view or verify this receipt</p>' : ''}
    ${data.provisional ? '<p class="small">The final receipt number is issued when the till reconnects.</p>' : ''}
    <p class="b">${esc(data.receipt_footer || 'Thank you for shopping with us!')}</p>
    <p class="small">Goods sold are subject to the shop's returns policy.</p>
    <p class="small">${esc(paper === '58mm' ? '' : 'Keep this receipt for returns and warranty.')}</p>
  </div>
  <div class="cut"></div>
</div>`;
}

/** Print the receipt. Returns false if the browser blocked the print window. */
export async function printThermalReceipt(data, paperOverride) {
  if (!data) return false;
  const paper = paperOverride || (data.settings && data.settings.paper) || '80mm';
  if (paper === 'a4') return printA4Invoice(data);
  const win = reservePrintWindow(420, 760); // open now, inside the click, so pop-up blockers allow it
  if (!win) return false;
  let qr = '';
  const showQr = !(data.settings && data.settings.show_verify_qr === false);
  if (showQr && data.verify_url && !data.provisional) {
    try { qr = await QRCode.toDataURL(data.verify_url, { margin: 0, width: 240, errorCorrectionLevel: 'M' }); } catch { qr = ''; }
  }
  return openPrintWindow({
    win,
    title: `Receipt ${data.sale.sale_no}`,
    stylesheet: '/print/receipt.css',
    bodyClass: paper === '58mm' ? 'p58' : 'p80',
    html: receiptHtml(data, qr, paper),
  });
}
