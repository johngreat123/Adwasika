// Exact JavaScript twin of backend core/TaxCalculator.php + core/Money.php (ADR §4).
// Integer pesewas and milli-quantities only; BigInt where a product could overflow.
// The till uses it to show totals instantly and to price sales while OFFLINE, so the
// receipt printed at the counter matches what the server records on sync.

export const PPM = 1000000;

export function divRound(a, b) {
  const A = BigInt(a); const B = BigInt(b);
  const abs = A < 0n ? -A : A;
  let q = abs / B; const r = abs % B;
  if (r * 2n >= B) q += 1n;
  return Number(A < 0n ? -q : q);
}

export function mulDiv(a, b, c) {
  if (a === 0 || b === 0) return 0;
  return divRound(BigInt(a) * BigInt(b), c);
}

export const lineAmount = (unitPesewas, qtyMilli) => mulDiv(unitPesewas, qtyMilli, 1000);

export function allocate(total, weights) {
  const n = weights.length;
  if (n === 0) return [];
  let w = weights.map((x) => BigInt(Math.max(0, x)));
  let sum = w.reduce((s, x) => s + x, 0n);
  if (sum <= 0n) { w = w.map(() => 1n); sum = BigInt(n); }
  const neg = total < 0;
  const t = BigInt(Math.abs(total));
  const shares = []; const rems = [];
  let allocated = 0n;
  w.forEach((x, i) => { const p = t * x; shares[i] = p / sum; rems[i] = p % sum; allocated += shares[i]; });
  let left = Number(t - allocated);
  if (left > 0) {
    const order = rems.map((_, i) => i).sort((a, b) => (rems[b] > rems[a] ? 1 : rems[b] < rems[a] ? -1 : a - b));
    for (let k = 0; k < left; k++) shares[order[k % n]] += 1n;
  }
  return shares.map((s) => (neg ? -Number(s) : Number(s)));
}

/** "12.5" → 12500 ppm ; percent strings with up to 4 decimals. */
export function percentToPpm(pct) {
  const m = String(pct ?? '').trim().match(/^(\d+)(?:\.(\d{0,4}))?$/);
  if (!m) return 0;
  return Number(m[1]) * 10000 + Number((m[2] || '').padEnd(4, '0'));
}

/** "2.5" → 2500 milli */
export function qtyToMilli(q) {
  const m = String(q ?? '').trim().match(/^(-?)(\d+)(?:\.(\d{0,3}))?$/);
  if (!m) return 0;
  const v = Number(m[2]) * 1000 + Number((m[3] || '').padEnd(3, '0'));
  return m[1] ? -v : v;
}
export const milliToQty = (m) => `${m < 0 ? '-' : ''}${Math.floor(Math.abs(m) / 1000)}.${String(Math.abs(m) % 1000).padStart(3, '0')}`;

/** "12.50" → 1250 */
export function toPesewas(v) {
  const m = String(v ?? '').trim().match(/^(-?)(\d+)(?:\.(\d{0,2}))?$/);
  if (!m) return 0;
  const p = Number(m[2]) * 100 + Number((m[3] || '').padEnd(2, '0'));
  return m[1] ? -p : p;
}
export const pesewasToString = (p) => `${p < 0 ? '-' : ''}${Math.floor(Math.abs(p) / 100)}.${String(Math.abs(p) % 100).padStart(2, '0')}`;

const sortComponents = (comps) => [...comps].sort((a, b) => (a.sort_order || 0) - (b.sort_order || 0) || a.id - b.id);

function effectivePpm(sorted) {
  const byId = {};
  sorted.forEach((c) => { byId[c.id] = c.rate_ppm; });
  return sorted.map((c) => {
    let r = c.rate_ppm;
    if (c.calc_base === 'compound' && c.compound_on_id != null && byId[c.compound_on_id] !== undefined) r += mulDiv(r, byId[c.compound_on_id], PPM);
    return r;
  });
}

/**
 * lines: [{ unit_price, qty_milli, line_discount: null|{type:'amount',value}|{type:'percent',ppm}, allow_discount, treatment, components }]
 * cartDiscount: same shape or null
 */
export function calculate(lines, cartDiscount, pricesIncludeTax) {
  const out = []; const afters = [];
  lines.forEach((l, i) => {
    const gross = lineAmount(l.unit_price, l.qty_milli);
    let disc = 0;
    const ld = l.line_discount;
    if (ld && l.allow_discount !== false && gross > 0) {
      disc = ld.type === 'percent' ? mulDiv(gross, ld.ppm, PPM) : ld.value;
      disc = Math.max(0, Math.min(disc, gross));
    }
    out[i] = { gross, line_discount: disc };
    afters[i] = gross - disc;
  });
  let cartTotal = 0;
  const sumAfter = afters.reduce((s, x) => s + x, 0);
  if (cartDiscount && sumAfter > 0) {
    const eligible = afters.reduce((s, a, i) => s + (lines[i].allow_discount !== false ? a : 0), 0);
    cartTotal = cartDiscount.type === 'percent' ? mulDiv(eligible, cartDiscount.ppm, PPM) : cartDiscount.value;
    cartTotal = Math.max(0, Math.min(cartTotal, eligible));
  }
  const weights = afters.map((a, i) => (lines[i].allow_discount !== false ? a : 0));
  const allocs = cartTotal > 0 ? allocate(cartTotal, weights) : afters.map(() => 0);
  const totals = { subtotal: 0, line_discount_total: 0, cart_discount_total: 0, discount_total: 0, net_total: 0, tax_total: 0, total: 0 };
  const taxes = {};
  lines.forEach((l, i) => {
    const A = afters[i] - allocs[i];
    const comps = (l.treatment || 'taxable') === 'taxable' ? sortComponents(l.components || []) : [];
    let net; let tax; let total; const lineTaxes = {};
    if (!comps.length || A === 0) {
      net = A; tax = 0; total = A;
      comps.forEach((c) => { lineTaxes[c.id] = 0; });
    } else if (pricesIncludeTax) {
      const eff = effectivePpm(comps);
      const R = eff.reduce((s, x) => s + x, 0);
      net = mulDiv(A, PPM, PPM + R);
      tax = A - net;
      const split = allocate(tax, eff);
      comps.forEach((c, k) => { lineTaxes[c.id] = split[k]; });
      total = A;
    } else {
      net = A;
      comps.forEach((c) => {
        let base = net;
        if (c.calc_base === 'compound' && c.compound_on_id != null && lineTaxes[c.compound_on_id] !== undefined) base += lineTaxes[c.compound_on_id];
        lineTaxes[c.id] = mulDiv(base, c.rate_ppm, PPM);
      });
      tax = Object.values(lineTaxes).reduce((s, x) => s + x, 0);
      total = A + tax;
    }
    Object.assign(out[i], { cart_discount_alloc: allocs[i], taxable: A, net, tax, total, taxes: lineTaxes });
    totals.subtotal += out[i].gross;
    totals.line_discount_total += out[i].line_discount;
    totals.cart_discount_total += allocs[i];
    totals.net_total += net; totals.tax_total += tax; totals.total += total;
    comps.forEach((c) => {
      if (!taxes[c.id]) taxes[c.id] = { component_id: c.id, code: c.code, name: c.name || c.code, rate_ppm: c.rate_ppm, sort_order: c.sort_order || 0, taxable: 0, tax: 0 };
      taxes[c.id].taxable += net;
      taxes[c.id].tax += lineTaxes[c.id] || 0;
    });
  });
  totals.discount_total = totals.line_discount_total + totals.cart_discount_total;
  return { lines: out, totals, taxes: Object.values(taxes).sort((a, b) => a.sort_order - b.sort_order || a.component_id - b.component_id) };
}

/** Build calculator input from cart lines + the catalogue tax config. */
export function priceCart(cart, tax, cartDiscount) {
  const comps = {};
  (tax?.components || []).forEach((c) => { comps[c.id] = { ...c, rate_ppm: percentToPpm(c.rate) }; });
  const classes = {};
  (tax?.classes || []).forEach((c) => { classes[c.id] = c; });
  const lines = cart.map((l) => {
    const cl = classes[l.tax_class_id] || { treatment: 'exempt', component_ids: [] };
    let ld = null;
    if (l.discount && l.discount.value) {
      ld = l.discount.type === 'percent' ? { type: 'percent', ppm: percentToPpm(l.discount.value) } : { type: 'amount', value: toPesewas(l.discount.value) };
    }
    return {
      unit_price: l.unit_price, qty_milli: qtyToMilli(l.qty), line_discount: ld, allow_discount: l.allow_discount !== false,
      treatment: cl.treatment, components: (cl.component_ids || []).map((id) => comps[id]).filter(Boolean),
    };
  });
  let cd = null;
  if (cartDiscount && cartDiscount.value) {
    cd = cartDiscount.type === 'percent' ? { type: 'percent', ppm: percentToPpm(cartDiscount.value) } : { type: 'amount', value: toPesewas(cartDiscount.value) };
  }
  return calculate(lines, cd, tax ? tax.prices_include_tax !== false : true);
}
