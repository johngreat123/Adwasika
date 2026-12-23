// Printable receipt (80 mm / 58 mm thermal, or A4). The same component renders a server
// receipt (/v1/sales/{id}/receipt) and a provisional OFFLINE receipt built on the till.
import { useEffect, useState } from 'react';
import QRCode from 'qrcode';
import { printThermalReceipt } from './ReceiptPrint';
import { cedis, qty as fmtQty, dateTime } from '../lib/money';

function VerifyQr({ url }) {
  const [src, setSrc] = useState(null);
  useEffect(() => {
    let live = true;
    QRCode.toDataURL(url, { margin: 1, width: 160, errorCorrectionLevel: 'M' }).then((d) => { if (live) setSrc(d); }).catch(() => {});
    return () => { live = false; };
  }, [url]);
  return src ? <img src={src} alt="Scan to verify this receipt" className="mx-auto my-1 h-24 w-24" /> : null;
}

const METHOD = { cash: 'Cash', momo: 'MoMo', card: 'Card', credit: 'Credit (pay later)', bank: 'Bank', loyalty: 'Points' };
const NET = { mtn: 'MTN', telecel: 'Telecel', at: 'AT' };

export default function Receipt({ data }) {
  if (!data) return null;
  const { shop, branch, sale } = data;
  const paper = (data.settings && data.settings.paper) || '80mm';
  const width = paper === '58mm' ? 'w-[58mm]' : paper === 'a4' ? 'w-full max-w-xl' : 'w-[80mm]';
  const typeLabel = sale.sale_type === 'refund' ? 'REFUND' : sale.sale_type === 'void' ? 'VOID' : null;
  return (
    <div id="receipt-print" className={`${width} mx-auto bg-white p-3 font-mono text-[11px] leading-snug text-black`}>
      <div className="text-center">
        <p className="text-sm font-bold uppercase">{shop.name}</p>
        {branch && <p>{branch.name}</p>}
        {(branch && branch.address) || shop.address ? <p>{(branch && branch.address) || shop.address}</p> : null}
        {(branch && branch.phone) || shop.phone ? <p>Tel: {(branch && branch.phone) || shop.phone}</p> : null}
        {shop.tin && <p>TIN: {shop.tin}</p>}
        {data.receipt_header && <p className="mt-1">{data.receipt_header}</p>}
      </div>
      <div className="my-2 border-t border-dashed border-black" />
      {typeLabel && <p className="text-center text-sm font-bold">*** {typeLabel} ***{sale.original_sale_no ? ` of ${sale.original_sale_no}` : ''}</p>}
      {data.provisional && <p className="text-center font-bold">PROVISIONAL — OFFLINE SALE</p>}
      <div className="flex justify-between"><span>Receipt</span><span className="font-bold">{sale.sale_no}</span></div>
      <div className="flex justify-between"><span>Date</span><span>{dateTime(sale.created_at)}</span></div>
      {sale.cashier && <div className="flex justify-between"><span>Cashier</span><span>{sale.cashier.name}</span></div>}
      {sale.customer && <div className="flex justify-between"><span>Customer</span><span>{sale.customer.name}</span></div>}
      <div className="my-2 border-t border-dashed border-black" />
      {sale.items.map((i, k) => (
        <div key={i.id || k} className="mb-1">
          <p className="font-semibold">{i.name}</p>
          <div className="flex justify-between">
            <span>{fmtQty(i.qty)} × {cedis(i.unit_price)}</span>
            <span>{cedis(i.line_total)}</span>
          </div>
          {i.line_discount ? <div className="flex justify-between text-[10px]"><span>  discount</span><span>-{cedis(Math.abs(i.line_discount))}</span></div> : null}
        </div>
      ))}
      <div className="my-2 border-t border-dashed border-black" />
      <div className="flex justify-between"><span>Subtotal</span><span>{cedis(sale.subtotal)}</span></div>
      {sale.discount_total ? <div className="flex justify-between"><span>Discount</span><span>-{cedis(Math.abs(sale.discount_total))}</span></div> : null}
      {(!data.settings || data.settings.show_tax_breakdown !== false) && (sale.taxes || []).map((t) => (
        <div key={t.code} className="flex justify-between text-[10px]"><span>{t.code} {Number(t.rate).toString()}%{sale.prices_include_tax ? ' (incl.)' : ''}</span><span>{cedis(t.tax_amount)}</span></div>
      ))}
      <div className="mt-1 flex justify-between text-sm font-bold"><span>TOTAL</span><span>{cedis(sale.total)}</span></div>
      <div className="my-2 border-t border-dashed border-black" />
      {(sale.payments || []).map((p, k) => (
        <div key={k}>
          <div className="flex justify-between">
            <span>{METHOD[p.method] || p.method}{p.momo_network ? ` (${NET[p.momo_network]})` : ''}</span>
            <span>{cedis(p.tendered != null ? p.tendered : p.amount)}</span>
          </div>
          {p.reference && <div className="flex justify-between text-[10px]"><span>  Ref</span><span>{p.reference}</span></div>}
        </div>
      ))}
      {sale.change_given ? <div className="flex justify-between font-bold"><span>CHANGE</span><span>{cedis(sale.change_given)}</span></div> : null}
      <div className="my-2 border-t border-dashed border-black" />
      {data.verify_url && !data.provisional && (!data.settings || data.settings.show_verify_qr !== false) && <VerifyQr url={data.verify_url} />}
      {data.verify_code && <p className="text-center">Verify: {data.verify_code}</p>}
      {data.provisional && <p className="text-center text-[10px]">This receipt gets its final number when the till reconnects.</p>}
      <p className="mt-1 text-center">{data.receipt_footer || 'Thank you for shopping with us!'}</p>
      <p className="text-center text-[10px]">Goods sold are subject to the shop's returns policy.</p>
    </div>
  );
}

/** Print on the shop's receipt printer (80 mm / 58 mm thermal, or A4). Returns false if pop-ups are blocked. */
export function printReceipt(data, paper) {
  return printThermalReceipt(data, paper);
}
