// A4 tax invoice for warehouse / wholesale and credit customers. Built from the same receipt
// payload as the thermal receipt (/v1/sales/{id}/receipt) and printed from its own window so the
// thermal print styles of the app do not interfere. Works offline (no external assets).
import QRCode from 'qrcode';
import { openPrintWindow, reservePrintWindow } from '../lib/printWindow';
import { cedis, qty as fmtQty, dateTime } from '../lib/money';

const esc = (v) => String(v ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
const METHOD = { cash: 'Cash', momo: 'Mobile Money', card: 'Card', credit: 'Credit (pay later)', bank: 'Bank transfer', loyalty: 'Points' };

export async function printA4Invoice(data) {
  if (!data) return false;
  const win = reservePrintWindow();
  if (!win) return false;
  const { shop, branch, sale } = data;
  let qr = '';
  if (data.verify_url && !data.provisional) {
    try { qr = await QRCode.toDataURL(data.verify_url, { margin: 1, width: 180 }); } catch { qr = ''; }
  }
  const title = sale.sale_type === 'refund' ? 'CREDIT NOTE' : sale.sale_type === 'void' ? 'VOIDED INVOICE' : 'TAX INVOICE';
  const credit = (sale.payments || []).some((p) => p.method === 'credit');
  const rows = sale.items.map((i, k) => `
    <tr><td>${k + 1}</td><td>${esc(i.name)}${i.sku ? `<div class="muted">${esc(i.sku)}</div>` : ''}</td>
      <td class="r">${esc(fmtQty(i.qty))}</td><td class="r">${esc(cedis(i.unit_price))}</td>
      <td class="r">${i.line_discount ? esc(`-${cedis(Math.abs(i.line_discount))}`) : ''}</td><td class="r">${esc(cedis(i.line_total))}</td></tr>`).join('');
  const taxes = (sale.taxes || []).map((t) => `<tr><td>${esc(t.code)} ${esc(Number(t.rate).toString())}%${sale.prices_include_tax ? ' (incl.)' : ''}</td><td class="r">${esc(cedis(t.tax_amount))}</td></tr>`).join('');
  const pays = (sale.payments || []).map((p) => `<tr><td>${esc(METHOD[p.method] || p.method)}${p.reference ? ` · ${esc(p.reference)}` : ''}</td><td class="r">${esc(cedis(p.tendered != null ? p.tendered : p.amount))}</td></tr>`).join('');
  const addr = (branch && branch.address) || shop.address;
  const phone = (branch && branch.phone) || shop.phone;
  return openPrintWindow({ title: `${title} ${sale.sale_no}`, stylesheet: '/print/a4-invoice.css', win, html: `
  <div class="top">
    <div><h1>${esc(shop.name)}</h1>${branch ? `<div>${esc(branch.name)}</div>` : ''}${addr ? `<div class="muted">${esc(addr)}</div>` : ''}
      ${phone ? `<div class="muted">Tel: ${esc(phone)}</div>` : ''}${shop.email ? `<div class="muted">${esc(shop.email)}</div>` : ''}${shop.tin ? `<div class="muted">TIN: ${esc(shop.tin)}</div>` : ''}</div>
    <div class="r"><h2>${esc(title)}</h2><div><b>${esc(sale.sale_no)}</b></div><div class="muted">${esc(dateTime(sale.created_at))}</div>
      ${data.provisional ? '<div class="stamp">PROVISIONAL — OFFLINE</div>' : ''}${sale.original_sale_no ? `<div class="muted">Of ${esc(sale.original_sale_no)}</div>` : ''}</div>
  </div>
  <div class="meta">
    <div class="box"><div class="muted">BILL TO</div><b>${esc(sale.customer ? sale.customer.name : 'Walk-in customer')}</b>
      ${sale.customer && sale.customer.phone ? `<div>${esc(sale.customer.phone)}</div>` : ''}</div>
    <div class="box"><div class="muted">SERVED BY</div><b>${esc(sale.cashier ? sale.cashier.name : '')}</b>
      ${credit ? `<div class="stamp">ON CREDIT${sale.due_date ? ` · due ${esc(sale.due_date)}` : ''}</div>` : ''}</div>
  </div>
  <table class="items"><thead><tr><th>#</th><th>Description</th><th class="r">Qty</th><th class="r">Unit price</th><th class="r">Discount</th><th class="r">Amount</th></tr></thead><tbody>${rows}</tbody></table>
  <div class="sum">
    <div>${qr ? `<img class="qr" src="${qr}" alt=""><div class="muted">Scan to verify</div>` : ''}${data.verify_code ? `<div>Verify code: <b>${esc(data.verify_code)}</b></div>` : ''}</div>
    <table>
      <tr><td>Subtotal</td><td class="r">${esc(cedis(sale.subtotal))}</td></tr>
      ${sale.discount_total ? `<tr><td>Discount</td><td class="r">-${esc(cedis(Math.abs(sale.discount_total)))}</td></tr>` : ''}
      ${taxes}
      <tr class="total"><td>TOTAL (GHS)</td><td class="r">${esc(cedis(sale.total))}</td></tr>
      ${pays}
      ${sale.change_given ? `<tr><td>Change</td><td class="r">${esc(cedis(sale.change_given))}</td></tr>` : ''}
    </table>
  </div>
  <div class="sign"><div>Received by (customer)</div><div>For ${esc(shop.name)}</div></div>
  <div class="foot muted">${esc(data.receipt_footer || 'Thank you for your business.')} Goods sold are subject to the shop's returns policy.</div>
` });
}
