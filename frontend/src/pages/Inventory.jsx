// Inventory (spec 7–9): products & barcodes, stock by location, low stock, movement ledger,
// stock adjustments with maker–checker approval, and barcode label printing.
import { useMemo, useState } from 'react';
import { useSearchParams } from 'react-router-dom';
import { api } from '../lib/api';
import { cedis, dateTime, qty } from '../lib/money';
import { code128Svg } from '../lib/barcode';
import { invalidate, LOCATION_TYPES, useLookup } from '../lib/lookups';
import { useAuth, usePermission } from '../stores/auth';
import { withStepUp } from '../components/StepUp';
import { Alert, Badge, Button, Input, PageHeader } from '../components/ui';
import { Checkbox, ConfirmModal, FormModal, KV, Modal, Pager, SearchBox, Select, Stat, Table, Tabs, Textarea, toast, useApi, useDebounced } from '../components/kit';
import { addLine, LineEditor, ProductSearch } from '../components/ProductPicker';
import Icon from '../components/Icon';
import { openPrintWindow } from '../lib/printWindow';

// Standard units; the shop's own (strand, yard ...) come from the profile.
const UNITS = ['pcs', 'kg', 'g', 'l', 'ml', 'carton', 'pack', 'box', 'bag', 'dozen', 'crate', 'bottle', 'tin', 'sachet', 'roll', 'pair', 'set', 'm'];
const STOCK_TONE = { in_stock: 'green', low: 'gold', out: 'red', out_of_stock: 'red' };
const STOCK_LABEL = { in_stock: 'In stock', low: 'Low', out: 'Out', out_of_stock: 'Out' };
/** The shop's units and product fields (Settings → Products & units). */
function useShopCatalog() {
  const me = useAuth((s) => s.me);
  const units = (me && me.shop && me.shop.units) || UNITS;
  const fields = (me && me.settings && me.settings.catalog && me.settings.catalog.fields) || [];
  return { units, fields };
}

const toCedis = (p) => (p === null || p === undefined ? '' : (Number(p) / 100).toFixed(2));

function LocationFilter({ value, onChange, includeAll = true, label }) {
  const locations = useLookup('locations').filter((l) => l.is_active);
  return (
    <select aria-label={label || 'Location'} className="h-10 rounded-lg border border-gray-300 bg-white px-3 text-sm" value={value} onChange={(e) => onChange(e.target.value)}>
      {includeAll && <option value="">All locations</option>}
      {locations.map((l) => <option key={l.id} value={l.id}>{l.name} — {LOCATION_TYPES[l.type]}</option>)}
    </select>
  );
}

/* ------------------------------------------------------------ product form */

function ProductForm({ open, onClose, product, onSaved }) {
  const categories = useLookup('categories');
  const locations = useLookup('locations').filter((l) => l.is_active);
  const canCost = usePermission('cost.view');
  const canCustomSku = usePermission('barcode.change');
  const canCategory = usePermission('category.manage');
  const shopCat = useShopCatalog();
  const [f, setF] = useState({});
  const [opening, setOpening] = useState([]);
  const [newCat, setNewCat] = useState('');
  const [loadedFor, setLoadedFor] = useState(null);
  const key = product ? product.id : 'new';
  if (open && loadedFor !== key) {
    setLoadedFor(key);
    setOpening([]);
    setF(product ? {
      name: product.name, category_id: product.category_id ? String(product.category_id) : '', unit: product.unit, is_weighed: product.is_weighed,
      plu_code: product.plu_code || '', buy_price: toCedis(product.buy_price), sell_price: toCedis(product.sell_price), description: product.description || '',
      status: product.status, allow_discount: product.allow_discount, default_reorder_level: product.default_reorder_level || '0', reason: '',
      attributes: { ...(product.attributes || {}) },
    } : { attributes: {}, name: '', category_id: '', unit: 'pcs', is_weighed: false, plu_code: '', buy_price: '', sell_price: '', description: '', status: 'active', allow_discount: true, default_reorder_level: '0', sku: '', barcode: '' });
  }
  const set = (k) => (e) => setF({ ...f, [k]: e && e.target ? (e.target.type === 'checkbox' ? e.target.checked : e.target.value) : e });
  const close = () => { setLoadedFor(null); onClose(); };
  const addCategory = async () => {
    if (newCat.trim().length < 2) return;
    try {
      const r = await api.post('/v1/categories', { name: newCat.trim() });
      await invalidate('categories');
      setF({ ...f, category_id: String(r.data.id) });
      setNewCat('');
      toast.ok('Category added');
    } catch (e) { toast.error(e.message); }
  };
  return (
    <FormModal open={open} onClose={close} wide title={product ? `Edit ${product.name}` : 'Add product'} subtitle={product ? `${product.sku} · barcode ${product.barcode}` : `SKU and barcode are generated automatically (e.g. ${(useAuth.getState().me?.shop?.sku_prefix) || 'SKU'}-0011).`}
      submitLabel={product ? 'Save product' : 'Create product'}
      onSubmit={async () => {
        const body = {
          name: f.name, category_id: f.category_id ? Number(f.category_id) : null, unit: f.unit, is_weighed: f.is_weighed, plu_code: f.plu_code || null,
          sell_price: f.sell_price, description: f.description || null, status: f.status, allow_discount: f.allow_discount, default_reorder_level: f.default_reorder_level || '0',
        };
        if (shopCat.fields.length) {
          const known = new Set(shopCat.fields.map((x) => x.key));
          body.attributes = Object.fromEntries(Object.entries(f.attributes || {}).filter(([k, v]) => known.has(k) && v !== '' && v !== null && v !== undefined));
        }
        if (canCost && f.buy_price !== '') body.buy_price = f.buy_price;
        let r;
        if (product) {
          if (f.reason) body.reason = f.reason;
          body.row_version = product.row_version;
          r = await api.patch(`/v1/products/${product.id}`, body);
        } else {
          if (f.sku) body.sku = f.sku;
          if (f.barcode) body.barcode = f.barcode;
          const os = opening.filter((o) => o.location_id && Number(o.qty) > 0).map((o) => ({ location_id: Number(o.location_id), qty: o.qty }));
          if (os.length) body.opening_stock = os;
          r = await api.post('/v1/products', body);
        }
        toast.ok(product ? 'Product saved' : `${r.data.name} created — ${r.data.sku}`);
        invalidate('categories');
        setLoadedFor(null);
        onSaved(r.data);
      }}>
      {(e) => (
        <>
          <div className="grid gap-4 sm:grid-cols-2">
            <Input label="Product name" value={f.name || ''} onChange={set('name')} error={e.name} required placeholder="e.g. Milo 400g" />
            <div>
              <Select label="Category" value={f.category_id || ''} onChange={set('category_id')} error={e.category_id}>
                <option value="">Uncategorised</option>
                {categories.map((c) => <option key={c.id} value={c.id}>{c.name}</option>)}
              </Select>
              {canCategory && (
                <div className="mt-1 flex gap-1">
                  <input value={newCat} onChange={(ev) => setNewCat(ev.target.value)} placeholder="New category" className="h-8 flex-1 rounded-md border border-gray-300 px-2 text-xs" />
                  <Button type="button" size="sm" variant="outline" onClick={addCategory}>Add</Button>
                </div>
              )}
            </div>
          </div>
          <div className="grid gap-4 sm:grid-cols-4">
            <Input label="Selling price (₵)" inputMode="decimal" value={f.sell_price || ''} onChange={set('sell_price')} error={e.sell_price} required placeholder="45.00" />
            {canCost && <Input label="Buying price (₵)" inputMode="decimal" value={f.buy_price || ''} onChange={set('buy_price')} error={e.buy_price} placeholder="31.00" />}
            <Select label="Unit" value={f.unit || 'pcs'} onChange={set('unit')} error={e.unit}>
              {[...new Set([...shopCat.units, f.unit || 'pcs'])].map((u) => <option key={u} value={u}>{u}</option>)}
            </Select>
            <Input label="Reorder level" inputMode="decimal" value={f.default_reorder_level || ''} onChange={set('default_reorder_level')} error={e.default_reorder_level} hint="Alert when stock falls to this" />
          </div>
          {!product && canCustomSku && (
            <div className="grid gap-4 sm:grid-cols-2">
              <Input label="Custom SKU (optional)" value={f.sku || ''} onChange={set('sku')} error={e.sku} hint="Leave empty to auto-generate" />
              <Input label="Manufacturer barcode (optional)" value={f.barcode || ''} onChange={set('barcode')} error={e.barcode} hint="e.g. the EAN printed on the pack" />
            </div>
          )}
          <div className="grid gap-4 sm:grid-cols-3">
            <Input label="Scale PLU (optional)" inputMode="numeric" value={f.plu_code || ''} onChange={set('plu_code')} error={e.plu_code} />
            <Select label="Status" value={f.status || 'active'} onChange={set('status')} error={e.status}>
              <option value="active">Active</option>
              <option value="inactive">Inactive (hidden from POS)</option>
            </Select>
            <div className="space-y-2 pt-6">
              <Checkbox label="Sold in part units (weight, length)" checked={Boolean(f.is_weighed)} onChange={set('is_weighed')} />
              <Checkbox label="Discounts allowed" checked={Boolean(f.allow_discount)} onChange={set('allow_discount')} />
            </div>
          </div>
          {shopCat.fields.length > 0 && (
            <div className="grid gap-4 rounded-lg bg-gray-50 p-3 sm:grid-cols-3">
              {shopCat.fields.map((fd) => {
                const val = (f.attributes || {})[fd.key] ?? '';
                const put = (ev) => setF({ ...f, attributes: { ...(f.attributes || {}), [fd.key]: ev.target.value } });
                const err = e[`attributes`];
                return fd.type === 'select'
                  ? <Select key={fd.key} label={fd.label} value={val} onChange={put}><option value="">—</option>{fd.options.map((o) => <option key={o} value={o}>{o}</option>)}</Select>
                  : <Input key={fd.key} label={fd.label} value={val} onChange={put} inputMode={fd.type === 'number' ? 'decimal' : undefined} error={err && err.includes(fd.label) ? err : undefined} />;
              })}
              {e.attributes && <p className="text-xs text-red-600 sm:col-span-3">{e.attributes}</p>}
            </div>
          )}
          <Textarea label="Description" rows={2} value={f.description || ''} onChange={set('description')} error={e.description} />
          {product && <Input label="Reason for price change (optional)" value={f.reason || ''} onChange={set('reason')} error={e.reason} />}
          {!product && (
            <div>
              <div className="mb-1 flex items-center justify-between">
                <span className="text-sm font-medium text-gray-700">Opening stock (optional)</span>
                <Button type="button" size="sm" variant="ghost" onClick={() => setOpening([...opening, { location_id: '', qty: '' }])}><Icon name="plus" className="h-4 w-4" /> Add location</Button>
              </div>
              {opening.map((o, i) => (
                <div key={i} className="mb-2 flex gap-2">
                  <select className="h-10 flex-1 rounded-lg border border-gray-300 px-2 text-sm" value={o.location_id} onChange={(ev) => setOpening(opening.map((x, j) => (j === i ? { ...x, location_id: ev.target.value } : x)))}>
                    <option value="">Location…</option>
                    {locations.map((l) => <option key={l.id} value={l.id}>{l.name}</option>)}
                  </select>
                  <input className="h-10 w-28 rounded-lg border border-gray-300 px-2 text-right text-sm" placeholder="Qty" inputMode="decimal" value={o.qty} onChange={(ev) => setOpening(opening.map((x, j) => (j === i ? { ...x, qty: ev.target.value } : x)))} />
                  <button type="button" onClick={() => setOpening(opening.filter((_, j) => j !== i))} className="px-2 text-gray-400 hover:text-red-600" aria-label="Remove"><Icon name="x" className="h-4 w-4" /></button>
                </div>
              ))}
              {e['opening_stock'] && <p className="text-xs text-red-600">{e.opening_stock}</p>}
            </div>
          )}
        </>
      )}
    </FormModal>
  );
}

/* ------------------------------------------------------------ product detail */

function ProductDetail({ productId, onClose, onEdit, onChanged }) {
  const canCost = usePermission('cost.view');
  const canBarcode = usePermission('barcode.change');
  const canDelete = usePermission('product.delete');
  const canPrice = usePermission('cost.view|price.edit');
  const d = useApi(() => api.get(`/v1/stock/product/${productId}`), [productId]);
  const prices = useApi(() => (canPrice ? api.get(`/v1/products/${productId}/price-history`) : Promise.resolve({ data: [] })), [productId]);
  const barcodes = useApi(() => api.get(`/v1/products/${productId}/barcode-history`), [productId]);
  const [modal, setModal] = useState(null);
  const [bc, setBc] = useState({ barcode: '', reason: '' });
  const canCreate = usePermission('product.create');
  const shopCat = useShopCatalog();
  const variantFields = shopCat.fields.filter((fd) => fd.type === 'select');
  const full = useApi(() => api.get(`/v1/products/${productId}`), [productId]);
  const [picks, setPicks] = useState({});
  const [vPrice, setVPrice] = useState('');
  const toggle = (k, o) => setPicks((x) => { const cur = new Set(x[k] || []); if (cur.has(o)) cur.delete(o); else cur.add(o); return { ...x, [k]: [...cur] }; });
  const combos = Object.values(picks).filter((v) => v.length).reduce((n, v) => n * v.length, Object.values(picks).some((v) => v.length) ? 1 : 0);
  const p = d.data;
  return (
    <Modal open onClose={onClose} wide title={p ? p.name : 'Loading…'} subtitle={p ? `${p.sku} · barcode ${p.barcode}` : ''}>
      {d.error && <Alert>{d.error}</Alert>}
      {p && (
        <>
          <div className="flex flex-col gap-4 sm:flex-row">
            <div className="w-full sm:w-56" dangerouslySetInnerHTML={{ __html: code128Svg(p.barcode, { height: 40 }) }} />
            <dl className="grid flex-1 grid-cols-2 gap-3 sm:grid-cols-3">
              <KV label="Selling price">{cedis(p.sell_price)}</KV>
              {canCost && <KV label="Buying price">{cedis(p.buy_price)}</KV>}
              {canCost && p.buy_price > 0 && <KV label="Margin">{(((p.sell_price - p.buy_price) / p.sell_price) * 100).toFixed(1)}%</KV>}
              <KV label="Category">{p.category}</KV>
              <KV label="Unit">{p.unit}</KV>
              <KV label="Status"><Badge tone={p.status === 'active' ? 'green' : 'gray'}>{p.status}</Badge></KV>
              {shopCat.fields.filter((fd) => p.attributes && p.attributes[fd.key] !== undefined).map((fd) => (
                <KV key={fd.key} label={fd.label}>{String(p.attributes[fd.key])}</KV>
              ))}
              {p.variant_label && <KV label="Variant">{p.variant_label}</KV>}
            </dl>
          </div>
          {full.data && !full.data.parent_id && (full.data.variants.length > 0 || (canCreate && variantFields.length > 0)) && (
            <>
              <div className="mt-5 flex items-center justify-between">
                <h3 className="text-sm font-bold">Variants {full.data.variants.length > 0 && <span className="font-normal text-gray-500">({full.data.variants.length})</span>}</h3>
                {canCreate && variantFields.length > 0 && <Button size="sm" variant="outline" onClick={() => { setPicks({}); setModal('variants'); }}><Icon name="plus" className="h-4 w-4" /> Make variants</Button>}
              </div>
              {full.data.variants.length > 0 ? (
                <div className="mt-2 overflow-hidden rounded-lg border border-gray-200">
                  <table className="min-w-full text-sm">
                    <tbody className="divide-y divide-gray-100">
                      {full.data.variants.map((v) => (
                        <tr key={v.id}>
                          <td className="px-3 py-2 font-medium">{v.variant_label}</td>
                          <td className="px-3 py-2 font-mono text-xs text-gray-500">{v.sku}</td>
                          <td className="px-3 py-2 text-right tabular-nums">{cedis(v.sell_price)}</td>
                          <td className="px-3 py-2 text-right tabular-nums text-gray-600">{qty(v.stock)} {p.unit}</td>
                        </tr>
                      ))}
                    </tbody>
                  </table>
                </div>
              ) : <p className="mt-1 text-sm text-gray-500">One product in several colours, sizes or types? Make each one a variant with its own barcode and stock.</p>}
            </>
          )}
          <h3 className="mt-5 text-sm font-bold">Stock by location</h3>
          <div className="mt-2 overflow-hidden rounded-lg border border-gray-200">
            <table className="min-w-full text-sm">
              <tbody className="divide-y divide-gray-100">
                {p.locations.map((l) => (
                  <tr key={l.location_id}>
                    <td className="px-3 py-2">{l.name} <span className="text-xs text-gray-400">{l.code}</span></td>
                    <td className="px-3 py-2 text-right tabular-nums font-semibold">{qty(l.qty)}</td>
                    <td className="px-3 py-2 text-right text-xs text-gray-500">reorder at {qty(l.reorder_level)}</td>
                    <td className="px-3 py-2 text-right"><Badge tone={STOCK_TONE[l.status]}>{STOCK_LABEL[l.status] || l.status}</Badge></td>
                  </tr>
                ))}
                {p.locations.length === 0 && <tr><td className="px-3 py-3 text-gray-500">No stock anywhere yet.</td></tr>}
              </tbody>
            </table>
          </div>
          {canPrice && prices.data && prices.data.length > 0 && (
            <>
              <h3 className="mt-5 text-sm font-bold">Price history</h3>
              <ul className="mt-1 space-y-0.5 text-sm text-gray-700">
                {prices.data.slice(0, 8).map((h) => (
                  <li key={h.id}>{dateTime(h.changed_at)} — sell {h.old_sell !== null ? `${cedis(h.old_sell)} → ` : ''}{cedis(h.new_sell)}{h.new_buy !== null && h.new_buy !== undefined ? ` · buy ${cedis(h.new_buy)}` : ''}{h.changed_by ? ` · ${h.changed_by}` : ''}{h.reason ? ` (${h.reason})` : ''}</li>
                ))}
              </ul>
            </>
          )}
          {barcodes.data && barcodes.data.length > 0 && (
            <>
              <h3 className="mt-5 text-sm font-bold">Barcode history</h3>
              <ul className="mt-1 space-y-0.5 text-sm text-gray-700">
                {barcodes.data.map((h) => <li key={h.id}>{dateTime(h.changed_at)} — {h.old_barcode} → <b>{h.new_barcode}</b>{h.changed_by ? ` by ${h.changed_by}` : ''}{h.reason ? ` (${h.reason})` : ''}</li>)}
              </ul>
            </>
          )}
          <div className="mt-6 flex flex-wrap gap-2 border-t border-gray-100 pt-4">
            <Button size="sm" variant="outline" onClick={() => onEdit(p)}><Icon name="edit" className="h-4 w-4" /> Edit</Button>
            {canBarcode && <Button size="sm" variant="outline" onClick={() => setModal('barcode')}>Change barcode</Button>}
            {canDelete && <Button size="sm" variant="ghost" onClick={() => setModal('delete')}>Delete</Button>}
          </div>
          <FormModal open={modal === 'barcode'} onClose={() => setModal(null)} title="Change barcode" subtitle="The old barcode stops scanning. Print new labels for the shelf."
            onSubmit={async () => {
              await withStepUp(() => api.post(`/v1/products/${p.id}/barcode`, { barcode: bc.barcode || null, reason: bc.reason }));
              toast.ok('Barcode changed'); setModal(null); setBc({ barcode: '', reason: '' }); d.reload(); barcodes.reload(); onChanged();
            }}>
            {(e) => (
              <>
                <Input label="New barcode" value={bc.barcode} onChange={(ev) => setBc({ ...bc, barcode: ev.target.value })} error={e.barcode} hint="Leave empty to generate a new one" />
                <Input label="Reason" value={bc.reason} onChange={(ev) => setBc({ ...bc, reason: ev.target.value })} error={e.reason} required minLength={3} />
              </>
            )}
          </FormModal>
          <FormModal open={modal === 'variants'} onClose={() => setModal(null)} wide title={`Make variants of ${p.name}`}
            subtitle="Tick the values you sell. Every combination becomes its own product with its own SKU, barcode and stock. Ones that already exist are skipped."
            submitLabel={combos ? `Make ${combos} variant${combos === 1 ? '' : 's'}` : 'Make variants'}
            onSubmit={async () => {
              const options = Object.fromEntries(Object.entries(picks).filter(([, v]) => v.length));
              const r = await api.post(`/v1/products/${p.id}/variants`, { options, ...(vPrice ? { sell_price: vPrice } : {}) });
              toast.ok(r.message + (r.data.skipped.length ? ` · ${r.data.skipped.length} already existed` : ''));
              setModal(null); setVPrice(''); full.reload(); onChanged();
            }}>
            {(e) => (
              <>
                {variantFields.map((fd) => (
                  <div key={fd.key}>
                    <p className="mb-1 text-sm font-semibold text-gray-700">{fd.label}</p>
                    <div className="flex flex-wrap gap-1.5">
                      {fd.options.map((o) => {
                        const on = (picks[fd.key] || []).includes(o);
                        return (
                          <button key={o} type="button" aria-pressed={on} onClick={() => toggle(fd.key, o)}
                            className={`rounded-full px-3 py-1 text-sm font-medium ring-1 transition ${on ? 'bg-brand text-white ring-brand' : 'bg-white text-gray-700 ring-gray-300 hover:ring-brand'}`}>{o}</button>
                        );
                      })}
                    </div>
                  </div>
                ))}
                <Input label="Selling price for these variants (₵, optional)" inputMode="decimal" value={vPrice} onChange={(ev) => setVPrice(ev.target.value)}
                  hint={`Leave empty to use ${cedis(p.sell_price)}`} error={e.sell_price} />
                {e.options && <Alert>{e.options}</Alert>}
                {combos > 100 && <Alert tone="gold">Up to 100 variants at a time.</Alert>}
              </>
            )}
          </FormModal>
          <ConfirmModal open={modal === 'delete'} onClose={() => setModal(null)} danger title={`Delete ${p.name}?`} confirmLabel="Delete"
            message="Only products with no stock anywhere can be deleted. Sales history is kept."
            onConfirm={async () => { await api.del(`/v1/products/${p.id}`); toast.ok('Product deleted'); onChanged(); onClose(); }} />
        </>
      )}
    </Modal>
  );
}

/* ------------------------------------------------------------ labels */

function LabelsModal({ open, onClose, products }) {
  const [copies, setCopies] = useState({});
  const [size, setSize] = useState('50x30');
  const [labels, setLabels] = useState(null);
  const close = () => { setLabels(null); onClose(); };
  const print = () => {
    const cells = labels.labels.flatMap((l) => Array.from({ length: l.copies }, () => `
      <div class="l"><div class="n">${String(l.name).replace(/[<&>"]/g, '')}</div><div class="p">${cedis(l.price)}</div>${code128Svg(l.barcode, { height: 34, fontSize: 11 })}</div>`)).join('');
    const ok = openPrintWindow({ title: 'Labels', stylesheet: '/print/labels.css', bodyClass: `s-${labels.size}${labels.size.startsWith('a4') ? ' a4' : ''}`, html: `<div class="wrap">${cells}</div>`, width: 800, height: 900 });
    if (!ok) toast.error('Allow pop-ups to print labels.');
  };
  if (labels) {
    return (
      <Modal open={open} onClose={close} title={`${labels.total} labels ready`} footer={<><Button variant="outline" onClick={() => setLabels(null)}>Back</Button><Button onClick={print}>Print</Button></>}>
        <div className="grid max-h-80 grid-cols-2 gap-2 overflow-y-auto">
          {labels.labels.map((l) => (
            <div key={l.product_id} className="rounded border border-gray-200 p-2 text-center text-xs">
              <p className="truncate font-bold">{l.name}</p><p className="font-bold">{cedis(l.price)}</p>
              <div dangerouslySetInnerHTML={{ __html: code128Svg(l.barcode, { height: 30 }) }} />
              <p className="text-gray-500">× {l.copies}</p>
            </div>
          ))}
        </div>
      </Modal>
    );
  }
  return (
    <FormModal open={open} onClose={close} title="Print barcode labels" submitLabel="Prepare labels"
      onSubmit={async () => {
        const items = products.map((p) => ({ product_id: p.id, copies: Number(copies[p.id] || 1) })).filter((i) => i.copies > 0);
        const r = await api.post('/v1/labels', { items, size });
        setLabels(r.data);
      }}>
      <Select label="Label size" value={size} onChange={(e) => setSize(e.target.value)}>
        <option value="50x30">50 × 30 mm roll</option>
        <option value="40x25">40 × 25 mm roll</option>
        <option value="a4_3x8">A4 sheet, 3 × 8</option>
        <option value="a4_4x10">A4 sheet, 4 × 10</option>
      </Select>
      <div className="max-h-64 space-y-1 overflow-y-auto">
        {products.map((p) => (
          <div key={p.id} className="flex items-center justify-between gap-2 text-sm">
            <span className="truncate">{p.name} <span className="text-xs text-gray-500">{p.barcode}</span></span>
            <input type="number" min={0} max={500} value={copies[p.id] ?? 1} onChange={(e) => setCopies({ ...copies, [p.id]: e.target.value })} className="h-8 w-20 rounded border border-gray-300 px-2 text-right" />
          </div>
        ))}
      </div>
    </FormModal>
  );
}

/* ------------------------------------------------------------ tabs */

function ProductsTab({ locationId }) {
  const canCreate = usePermission('product.create');
  const canCost = usePermission('cost.view');
  const canLabels = usePermission('barcode.print');
  const categories = useLookup('categories');
  const [q, setQ] = useState('');
  const [cat, setCat] = useState('');
  const [stock, setStock] = useState('');
  const [status, setStatus] = useState('active');
  const [page, setPage] = useState(1);
  const [form, setForm] = useState(null);
  const [detail, setDetail] = useState(null);
  const [picked, setPicked] = useState({});
  const [labels, setLabels] = useState(false);
  const dq = useDebounced(q);
  const params = useMemo(() => ({ q: dq || undefined, category_id: cat || undefined, stock: stock || undefined, status, location_id: locationId || undefined, page, per_page: 25 }), [dq, cat, stock, status, locationId, page]);
  const list = useApi(() => api.get('/v1/products', params), [params]);
  const pickedRows = Object.values(picked);
  return (
    <>
      <div className="mb-3 flex flex-wrap items-center gap-2">
        <SearchBox value={q} onChange={(v) => { setQ(v); setPage(1); }} placeholder="Search name, SKU or barcode" className="w-full sm:w-72" />
        <select className="h-10 rounded-lg border border-gray-300 bg-white px-3 text-sm" value={cat} onChange={(e) => { setCat(e.target.value); setPage(1); }}>
          <option value="">All categories</option>
          {categories.map((c) => <option key={c.id} value={c.id}>{c.name}</option>)}
        </select>
        <select className="h-10 rounded-lg border border-gray-300 bg-white px-3 text-sm" value={stock} onChange={(e) => { setStock(e.target.value); setPage(1); }}>
          <option value="">Any stock</option><option value="in">In stock</option><option value="low">Low stock</option><option value="out">Out of stock</option>
        </select>
        <select className="h-10 rounded-lg border border-gray-300 bg-white px-3 text-sm" value={status} onChange={(e) => { setStatus(e.target.value); setPage(1); }}>
          <option value="active">Active</option><option value="inactive">Inactive</option>
        </select>
        <div className="flex-1" />
        {canLabels && pickedRows.length > 0 && <Button variant="outline" onClick={() => setLabels(true)}><Icon name="tag" className="h-4 w-4" /> Labels ({pickedRows.length})</Button>}
        {canCreate && <Button onClick={() => setForm({})}><Icon name="plus" className="h-4 w-4" /> Add product</Button>}
      </div>
      <Table loading={list.loading} error={list.error} rows={list.data} onRowClick={(p) => setDetail(p.id)} empty="No products match."
        columns={[
          ...(canLabels ? [{ key: 'pick', label: '', render: (p) => (
            <input type="checkbox" className="h-4 w-4 rounded border-gray-300 text-brand" checked={Boolean(picked[p.id])} onClick={(e) => e.stopPropagation()}
              onChange={(e) => { const n = { ...picked }; if (e.target.checked) n[p.id] = p; else delete n[p.id]; setPicked(n); }} />
          ) }] : []),
          { key: 'name', label: 'Product', render: (p) => <div><p className="font-semibold">{p.name}</p><p className="text-xs text-gray-500">{p.sku}{p.barcode !== p.sku ? ` · ${p.barcode}` : ''}</p></div> },
          { key: 'category', label: 'Category' },
          { key: 'sell_price', label: 'Price', align: 'right', render: (p) => cedis(p.sell_price) },
          ...(canCost ? [{ key: 'buy_price', label: 'Cost', align: 'right', render: (p) => (p.buy_price !== undefined ? cedis(p.buy_price) : '—') }] : []),
          { key: 'stock', label: locationId ? 'Stock here' : 'Total stock', align: 'right', render: (p) => `${qty(p.stock ?? 0)} ${p.unit}` },
          { key: 'stock_status', label: 'Status', render: (p) => <Badge tone={STOCK_TONE[p.stock_status]}>{STOCK_LABEL[p.stock_status] || p.stock_status}</Badge> },
        ]} />
      <Pager meta={list.meta} onPage={setPage} />
      <ProductForm open={Boolean(form)} product={form && form.id ? form : null} onClose={() => setForm(null)} onSaved={() => { setForm(null); list.reload(); }} />
      {detail && <ProductDetail productId={detail} onClose={() => setDetail(null)} onEdit={(p) => { setDetail(null); setForm(p); }} onChanged={list.reload} />}
      <LabelsModal open={labels} onClose={() => setLabels(false)} products={pickedRows} />
    </>
  );
}

function StockTab({ locationId }) {
  const canCost = usePermission('cost.view');
  const canAdjust = usePermission('stock.adjust');
  const [q, setQ] = useState('');
  const [filter, setFilter] = useState('');
  const [page, setPage] = useState(1);
  const [reorder, setReorder] = useState(null);
  const dq = useDebounced(q);
  const params = useMemo(() => ({ q: dq || undefined, stock: filter || undefined, location_id: locationId || undefined, page, per_page: 50 }), [dq, filter, locationId, page]);
  const list = useApi(() => api.get('/v1/stock', params), [params]);
  const s = list.meta && list.meta.summary;
  return (
    <>
      {s && (
        <div className="mb-4 grid gap-3 sm:grid-cols-4">
          <Stat label="Units on hand" value={qty(s.units)} />
          {canCost && <Stat label="Value at cost" value={cedis(s.value_at_cost)} tone="gold" />}
          <Stat label="Low stock lines" value={s.low_stock} tone={s.low_stock ? 'gold' : undefined} />
          <Stat label="Out of stock" value={s.out_of_stock} tone={s.out_of_stock ? 'red' : undefined} />
        </div>
      )}
      <div className="mb-3 flex flex-wrap gap-2">
        <SearchBox value={q} onChange={(v) => { setQ(v); setPage(1); }} placeholder="Search product" className="w-full sm:w-72" />
        <select className="h-10 rounded-lg border border-gray-300 bg-white px-3 text-sm" value={filter} onChange={(e) => { setFilter(e.target.value); setPage(1); }}>
          <option value="">All lines</option><option value="attention">Needs attention</option><option value="low">Low</option><option value="out">Out</option>
        </select>
      </div>
      <Table loading={list.loading} error={list.error} rows={list.data && list.data.map((r) => ({ ...r, key: `${r.product_id}-${r.location_id}` }))} rowKey="key" empty="No stock lines."
        columns={[
          { key: 'name', label: 'Product', render: (r) => <div><p className="font-semibold">{r.name}</p><p className="text-xs text-gray-500">{r.sku}</p></div> },
          { key: 'location', label: 'Location', render: (r) => <div><p>{r.location}</p><p className="text-xs text-gray-500">{r.location_code}</p></div> },
          { key: 'qty', label: 'On hand', align: 'right', render: (r) => `${qty(r.qty)} ${r.unit}` },
          { key: 'reorder_level', label: 'Reorder at', align: 'right', render: (r) => (
            canAdjust ? <button type="button" className="text-brand-700 underline decoration-dotted" onClick={() => setReorder({ ...r, value: r.reorder_level })}>{qty(r.reorder_level)}</button> : qty(r.reorder_level)
          ) },
          ...(canCost ? [{ key: 'value_at_cost', label: 'Value', align: 'right', render: (r) => cedis(r.value_at_cost) }] : []),
          { key: 'status', label: 'Status', render: (r) => <Badge tone={STOCK_TONE[r.status]}>{STOCK_LABEL[r.status] || r.status}</Badge> },
        ]}
      />
      <Pager meta={list.meta} onPage={setPage} />
      <FormModal open={Boolean(reorder)} onClose={() => setReorder(null)} title="Reorder level" subtitle={reorder ? `${reorder.name} at ${reorder.location}` : ''}
        onSubmit={async () => {
          await api.patch('/v1/stock/reorder-levels', { location_id: reorder.location_id, items: [{ product_id: reorder.product_id, reorder_level: reorder.value }] });
          toast.ok('Reorder level saved'); setReorder(null); list.reload();
        }}>
        {(e) => reorder && <Input label="Alert when stock falls to" inputMode="decimal" value={reorder.value} onChange={(ev) => setReorder({ ...reorder, value: ev.target.value })} error={e['items.0.reorder_level']} />}
      </FormModal>
    </>
  );
}

function LowTab({ locationId }) {
  const list = useApi(() => api.get('/v1/stock/low', { location_id: locationId || undefined }), [locationId]);
  return (
    <Table loading={list.loading} error={list.error} rows={list.data && list.data.map((r) => ({ ...r, key: `${r.product_id}-${r.location_id}` }))} rowKey="key" empty="Nothing is running low. 🎉"
      columns={[
        { key: 'name', label: 'Product', render: (r) => <div><p className="font-semibold">{r.name}</p><p className="text-xs text-gray-500">{r.sku}</p></div> },
        { key: 'location', label: 'Location' },
        { key: 'qty', label: 'On hand', align: 'right', render: (r) => `${qty(r.qty)} ${r.unit}` },
        { key: 'reorder_level', label: 'Reorder at', align: 'right', render: (r) => qty(r.reorder_level) },
        { key: 'suggested_order', label: 'Suggested order', align: 'right', render: (r) => <b>{qty(r.suggested_order)}</b> },
        { key: 'status', label: '', render: (r) => <Badge tone={STOCK_TONE[r.status]}>{STOCK_LABEL[r.status] || r.status}</Badge> },
      ]} />
  );
}

const MOVE_TYPES = ['sale', 'refund', 'transfer_out', 'transfer_in', 'adjustment', 'damage', 'opening', 'purchase', 'return_to_supplier', 'audit'];

function MovementsTab({ locationId }) {
  const can = usePermission('stock.movements');
  const [type, setType] = useState('');
  const [page, setPage] = useState(1);
  const list = useApi(() => (can ? api.get('/v1/stock/movements', { location_id: locationId || undefined, type: type || undefined, page, per_page: 50 }) : Promise.resolve({ data: [] })), [locationId, type, page, can]);
  if (!can) return <Alert tone="gold">You do not have permission to see the stock ledger.</Alert>;
  return (
    <>
      <div className="mb-3">
        <select className="h-10 rounded-lg border border-gray-300 bg-white px-3 text-sm" value={type} onChange={(e) => { setType(e.target.value); setPage(1); }}>
          <option value="">All movement types</option>
          {MOVE_TYPES.map((t) => <option key={t} value={t}>{t.replace(/_/g, ' ')}</option>)}
        </select>
      </div>
      <Table loading={list.loading} error={list.error} rows={list.data} empty="No movements."
        columns={[
          { key: 'created_at', label: 'When', render: (m) => dateTime(m.created_at) },
          { key: 'product', label: 'Product', render: (m) => <div><p className="font-medium">{m.product}</p><p className="text-xs text-gray-500">{m.sku}</p></div> },
          { key: 'location', label: 'Location' },
          { key: 'type', label: 'Type', render: (m) => <Badge tone={Number(m.qty_change) < 0 ? 'gold' : 'green'}>{m.type.replace(/_/g, ' ')}</Badge> },
          { key: 'qty_change', label: 'Change', align: 'right', render: (m) => <span className={Number(m.qty_change) < 0 ? 'text-red-600' : 'text-brand-700'}>{Number(m.qty_change) > 0 ? '+' : ''}{qty(m.qty_change)}</span> },
          { key: 'qty_after', label: 'Balance', align: 'right', render: (m) => qty(m.qty_after) },
          { key: 'reason', label: 'Reference', render: (m) => m.reason || `${m.reference_type || ''} ${m.reference_id || ''}` },
          { key: 'user', label: 'By' },
        ]} />
      <Pager meta={list.meta} onPage={setPage} />
    </>
  );
}

function AdjustmentForm({ open, onClose, onSaved, defaultLocation }) {
  const locations = useLookup('locations').filter((l) => l.is_active);
  const me = useAuth((s) => s.me);
  const [locationId, setLocationId] = useState(defaultLocation || '');
  const [type, setType] = useState('adjustment');
  const [reason, setReason] = useState('');
  const [lines, setLines] = useState([]);
  const myLocs = me && me.all_locations ? locations : locations.filter((l) => me && me.locations.some((m) => m.id === l.id));
  return (
    <FormModal open={open} onClose={onClose} wide title="New stock adjustment" subtitle="Use negative numbers to remove stock (e.g. -3). A second person approves it before stock changes."
      submitLabel="Submit adjustment"
      onSubmit={async () => {
        if (lines.length === 0) throw new Error('Add at least one product.');
        const r = await api.post('/v1/stock/adjustments', { location_id: Number(locationId), type, reason, items: lines.map((l) => ({ product_id: l.product_id, qty_change: l.qty })) });
        toast.ok(r.data.status === 'approved' ? `${r.data.adjustment_no} posted` : `${r.data.adjustment_no} submitted for approval`);
        setLines([]); setReason('');
        onSaved(r.data);
      }}>
      {(e) => (
        <>
          <div className="grid gap-4 sm:grid-cols-2">
            <Select label="Location" value={locationId} onChange={(ev) => { setLocationId(ev.target.value); setLines([]); }} error={e.location_id} required>
              <option value="">Choose…</option>
              {myLocs.map((l) => <option key={l.id} value={l.id}>{l.name}</option>)}
            </Select>
            <Select label="Type" value={type} onChange={(ev) => setType(ev.target.value)} error={e.type}>
              <option value="adjustment">Count correction (+ or −)</option>
              <option value="damage">Damaged / expired (−)</option>
              <option value="return_to_supplier">Returned to supplier (−)</option>
            </Select>
          </div>
          <Input label="Reason" value={reason} onChange={(ev) => setReason(ev.target.value)} error={e.reason} required minLength={3} placeholder="e.g. Shelf count on 17 Dec" />
          {locationId ? <ProductSearch locationId={locationId} onPick={(p) => setLines(addLine(lines, p, type === 'adjustment' ? '' : '-1'))} /> : <p className="text-sm text-gray-500">Choose a location first.</p>}
          <LineEditor lines={lines} onChange={setLines} qtyLabel="Change (+/−)" signed errors={e} />
          {e.items && <p className="text-xs text-red-600">{e.items}</p>}
        </>
      )}
    </FormModal>
  );
}

function AdjustmentsTab({ locationId }) {
  const me = useAuth((s) => s.me);
  const canAdjust = usePermission('stock.adjust');
  const canApprove = usePermission('stock.adjust_approve');
  const canCost = usePermission('cost.view');
  const [status, setStatus] = useState('');
  const [page, setPage] = useState(1);
  const [form, setForm] = useState(false);
  const [detail, setDetail] = useState(null);
  const [reject, setReject] = useState(null);
  const list = useApi(() => api.get('/v1/stock/adjustments', { location_id: locationId || undefined, status: status || undefined, page, per_page: 25 }), [locationId, status, page]);
  const d = useApi(() => (detail ? api.get(`/v1/stock/adjustments/${detail}`) : Promise.resolve({ data: null })), [detail]);
  const act = async (fn, msg) => { try { await fn(); toast.ok(msg); list.reload(); d.reload(); } catch (e) { toast.error(e.message); } };
  const a = d.data;
  return (
    <>
      <div className="mb-3 flex flex-wrap items-center gap-2">
        <select className="h-10 rounded-lg border border-gray-300 bg-white px-3 text-sm" value={status} onChange={(e) => { setStatus(e.target.value); setPage(1); }}>
          <option value="">Any status</option><option value="pending">Waiting for approval</option><option value="approved">Approved</option><option value="rejected">Rejected</option><option value="cancelled">Cancelled</option>
        </select>
        <div className="flex-1" />
        {canAdjust && <Button onClick={() => setForm(true)}><Icon name="plus" className="h-4 w-4" /> New adjustment</Button>}
      </div>
      <Table loading={list.loading} error={list.error} rows={list.data} onRowClick={(r) => setDetail(r.id)} empty="No adjustments."
        columns={[
          { key: 'adjustment_no', label: 'No.', render: (r) => <span className="font-semibold">{r.adjustment_no}</span> },
          { key: 'created_at', label: 'Date', render: (r) => dateTime(r.created_at) },
          { key: 'location', label: 'Location' },
          { key: 'type', label: 'Type', render: (r) => r.type.replace(/_/g, ' ') },
          { key: 'reason', label: 'Reason' },
          { key: 'line_count', label: 'Lines', align: 'right' },
          ...(canCost ? [{ key: 'value_at_cost', label: 'Value', align: 'right', render: (r) => cedis(r.value_at_cost) }] : []),
          { key: 'created_by', label: 'By', render: (r) => r.created_by.name },
          { key: 'status', label: 'Status', render: (r) => <Badge tone={{ pending: 'gold', approved: 'green', rejected: 'red', cancelled: 'gray' }[r.status]}>{r.status}</Badge> },
        ]} />
      <Pager meta={list.meta} onPage={setPage} />
      <AdjustmentForm open={form} onClose={() => setForm(false)} defaultLocation={locationId} onSaved={() => { setForm(false); list.reload(); }} />
      {detail && (
        <Modal open onClose={() => setDetail(null)} wide title={a ? a.adjustment_no : 'Loading…'} subtitle={a ? `${a.location} · ${a.type.replace(/_/g, ' ')} · ${a.reason}` : ''}>
          {a && (
            <>
              <div className="mb-3 flex flex-wrap gap-2 text-sm">
                <Badge tone={{ pending: 'gold', approved: 'green', rejected: 'red', cancelled: 'gray' }[a.status]}>{a.status}</Badge>
                <span className="text-gray-600">by {a.created_by.name} on {dateTime(a.created_at)}</span>
                {a.approved_by && <span className="text-gray-600">· approved by {a.approved_by.name}</span>}
                {a.rejected_reason && <span className="text-red-600">· {a.rejected_reason}</span>}
              </div>
              <Table rows={a.items} rowKey="product_id" columns={[
                { key: 'name', label: 'Product', render: (i) => <div><p className="font-medium">{i.name}</p><p className="text-xs text-gray-500">{i.sku}</p></div> },
                { key: 'on_hand', label: 'On hand now', align: 'right', render: (i) => qty(i.on_hand) },
                { key: 'qty_change', label: 'Change', align: 'right', render: (i) => <span className={Number(i.qty_change) < 0 ? 'text-red-600' : 'text-brand-700'}>{Number(i.qty_change) > 0 ? '+' : ''}{qty(i.qty_change)}</span> },
                ...(canCost ? [{ key: 'unit_cost', label: 'Unit cost', align: 'right', render: (i) => cedis(i.unit_cost) }] : []),
              ]} />
              {a.status === 'pending' && (
                <div className="mt-4 flex flex-wrap gap-2">
                  {canApprove && me && a.created_by.id !== me.user.id && <Button onClick={() => act(() => api.post(`/v1/stock/adjustments/${a.id}/approve`, {}), 'Approved — stock updated')}>Approve</Button>}
                  {canApprove && me && a.created_by.id !== me.user.id && <Button variant="danger" onClick={() => setReject(a)}>Reject</Button>}
                  {me && a.created_by.id === me.user.id && <Button variant="outline" onClick={() => act(() => api.post(`/v1/stock/adjustments/${a.id}/cancel`, {}), 'Cancelled')}>Cancel</Button>}
                  {me && a.created_by.id === me.user.id && <p className="self-center text-sm text-gray-500">Another manager must approve your own adjustment.</p>}
                </div>
              )}
            </>
          )}
        </Modal>
      )}
      <ConfirmModal open={Boolean(reject)} onClose={() => setReject(null)} danger title="Reject adjustment" confirmLabel="Reject" askReason
        onConfirm={async (reason) => { await api.post(`/v1/stock/adjustments/${reject.id}/reject`, { reason }); toast.ok('Rejected'); list.reload(); d.reload(); }} />
    </>
  );
}

export default function Inventory() {
  const [sp, setSp] = useSearchParams();
  const tab = sp.get('tab') || 'products';
  const locationId = sp.get('location_id') || '';
  const update = (k, v) => { const n = new URLSearchParams(sp); if (v) n.set(k, v); else n.delete(k); setSp(n, { replace: true }); };
  return (
    <div>
      <PageHeader title="Inventory" subtitle="Products, barcodes, stock levels and adjustments"
        actions={<LocationFilter value={locationId} onChange={(v) => update('location_id', v)} />} />
      <Tabs value={tab} onChange={(v) => update('tab', v === 'products' ? '' : v)} tabs={[
        { value: 'products', label: 'Products' },
        { value: 'stock', label: 'Stock by location' },
        { value: 'low', label: 'Low stock' },
        { value: 'movements', label: 'Stock ledger' },
        { value: 'adjustments', label: 'Adjustments' },
      ]} />
      {tab === 'products' && <ProductsTab locationId={locationId} />}
      {tab === 'stock' && <StockTab locationId={locationId} />}
      {tab === 'low' && <LowTab locationId={locationId} />}
      {tab === 'movements' && <MovementsTab locationId={locationId} />}
      {tab === 'adjustments' && <AdjustmentsTab locationId={locationId} />}
    </div>
  );
}
