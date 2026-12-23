// Shop settings: business details and receipt text, receipt/loyalty/SMS options, till and
// stock rules, Ghana tax (VAT, NHIL, GETFund …) and the full data export.
import { useEffect, useState } from 'react';
import { useSearchParams } from 'react-router-dom';
import { api } from '../lib/api';
import { useAuth, usePermission } from '../stores/auth';
import { dateTime } from '../lib/money';
import { Checkbox, ConfirmModal, FormModal, Select, Table, Tabs, Textarea, copyText, toast, useApi } from '../components/kit';
import { powerQueryFile, saveText } from '../lib/powerbi';
import { Alert, Badge, Button, Card, Input, PageHeader, Spinner } from '../components/ui';
import { withStepUp } from '../components/StepUp';
import Icon from '../components/Icon';

function useSettings() {
  const s = useApi(() => api.get('/v1/settings'), []);
  const save = async (patch) => {
    await api.patch('/v1/settings', { settings: patch });
    toast.ok('Settings saved');
    s.reload();
  };
  return { ...s, values: (s.data && s.data.settings) || null, save };
}

function Section({ title, text, children, onSave, busy, canEdit }) {
  return (
    <Card className="p-5">
      <h2 className="font-semibold text-gray-900">{title}</h2>
      {text && <p className="mb-4 text-sm text-gray-500">{text}</p>}
      <div className="space-y-3">{children}</div>
      {canEdit && onSave && <div className="mt-4 flex justify-end"><Button loading={busy} onClick={onSave}>Save</Button></div>}
    </Card>
  );
}

function BusinessTab() {
  const canEdit = usePermission('settings.manage');
  const shop = useApi(() => api.get('/v1/shop'), []);
  const [f, setF] = useState(null);
  const [busy, setBusy] = useState(false);
  useEffect(() => { if (shop.data) setF({ ...shop.data }); }, [shop.data]);
  if (!f) return <Spinner className="h-6 w-6 text-brand" />;
  const set = (k) => (e) => setF({ ...f, [k]: e.target.value });
  const save = async () => {
    setBusy(true);
    try {
      await api.patch('/v1/shop', {
        name: f.name, legal_name: f.legal_name || null, email: f.email || null, phone: f.phone || null, address: f.address || null, city: f.city || null,
        region: f.region || null, tin: f.tin || null, brand_color: f.brand_color || null, receipt_header: f.receipt_header || null, receipt_footer: f.receipt_footer || null,
        row_version: f.row_version,
      });
      toast.ok('Business details saved'); shop.reload(); useAuth.getState().boot && useAuth.getState().boot();
    } catch (e) { toast.error(e.message); } finally { setBusy(false); }
  };
  const uploadLogo = async (file) => {
    if (!file) return;
    try { await api.upload('/v1/shop/logo', file); toast.ok('Logo updated'); shop.reload(); } catch (e) { toast.error(e.message); }
  };
  return (
    <div className="grid gap-4 lg:grid-cols-2">
      <Section title="Business" text="Printed on receipts and invoices." canEdit={canEdit} onSave={save} busy={busy}>
        <div className="grid gap-3 sm:grid-cols-2">
          <Input label="Trading name" value={f.name || ''} onChange={set('name')} disabled={!canEdit} />
          <Input label="Registered name" value={f.legal_name || ''} onChange={set('legal_name')} disabled={!canEdit} />
          <Input label="Phone" value={f.phone || ''} onChange={set('phone')} disabled={!canEdit} />
          <Input label="E-mail" value={f.email || ''} onChange={set('email')} disabled={!canEdit} />
          <Input label="TIN (GRA)" value={f.tin || ''} onChange={(e) => setF({ ...f, tin: e.target.value.toUpperCase() })} disabled={!canEdit} />
          <Input label="Brand colour" type="color" value={f.brand_color || '#1B7A3A'} onChange={set('brand_color')} disabled={!canEdit} />
          <div className="sm:col-span-2"><Input label="Address" value={f.address || ''} onChange={set('address')} disabled={!canEdit} /></div>
          <Input label="City" value={f.city || ''} onChange={set('city')} disabled={!canEdit} />
          <Input label="Region" value={f.region || ''} onChange={set('region')} disabled={!canEdit} />
        </div>
      </Section>
      <Section title="Receipt text and logo" canEdit={canEdit} onSave={save} busy={busy}>
        <div className="flex items-center gap-4">
          {f.logo_url ? <img src={f.logo_url} alt="Shop logo" className="h-16 w-16 rounded-full object-cover ring-1 ring-gray-200" /> : <span className="grid h-16 w-16 place-items-center rounded-full bg-gray-100 text-gray-400"><Icon name="building" /></span>}
          {canEdit && (
            <label className="cursor-pointer rounded-lg border border-gray-300 px-3 py-2 text-sm font-semibold hover:bg-gray-50">
              Upload logo<input type="file" accept="image/png,image/jpeg,image/webp" className="hidden" onChange={(e) => uploadLogo(e.target.files[0])} />
            </label>
          )}
          {canEdit && f.logo_url && <Button size="sm" variant="ghost" onClick={() => api.del('/v1/shop/logo').then(shop.reload)}>Remove</Button>}
        </div>
        <Textarea label="Receipt header" rows={2} value={f.receipt_header || ''} onChange={set('receipt_header')} disabled={!canEdit} placeholder="e.g. Open Mon–Sat 7am–9pm" />
        <Textarea label="Receipt footer" rows={3} value={f.receipt_footer || ''} onChange={set('receipt_footer')} disabled={!canEdit} placeholder="e.g. Goods sold in good condition are not returnable after 7 days." />
      </Section>
    </div>
  );
}

function OptionsTab() {
  const canEdit = usePermission('settings.manage');
  const s = useSettings();
  const [v, setV] = useState(null);
  const [busy, setBusy] = useState('');
  useEffect(() => { if (s.values) setV(JSON.parse(JSON.stringify(s.values))); }, [s.values]);
  if (s.error) return <Alert>{s.error}</Alert>;
  if (!v) return <Spinner className="h-6 w-6 text-brand" />;
  const sub = (group, k) => (e) => setV({ ...v, [group]: { ...v[group], [k]: e.target.type === 'checkbox' ? e.target.checked : e.target.value } });
  const top = (k, num) => (e) => setV({ ...v, [k]: e.target.type === 'checkbox' ? e.target.checked : num ? Number(e.target.value) : e.target.value });
  const save = (keys, tag) => async () => {
    setBusy(tag);
    try {
      const patch = Object.fromEntries(keys.map((k) => [k, v[k]]));
      if (patch.loyalty) patch.loyalty = { ...patch.loyalty, points_per_earn: Number(patch.loyalty.points_per_earn) };
      if (patch.shift_timer) patch.shift_timer = { ...patch.shift_timer, warn_minutes: Number(patch.shift_timer.warn_minutes), grace_minutes: Number(patch.shift_timer.grace_minutes), early_minutes: Number(patch.shift_timer.early_minutes) };
      if (patch.debt_reminders) patch.debt_reminders = { ...patch.debt_reminders, days_before: Number(patch.debt_reminders.days_before), every_n_days_overdue: Number(patch.debt_reminders.every_n_days_overdue), max_reminders: Number(patch.debt_reminders.max_reminders) };
      await s.save(patch);
    } catch (e) { toast.error(e.message); } finally { setBusy(''); }
  };
  const dis = !canEdit;
  return (
    <div className="grid gap-4 lg:grid-cols-2">
      <Section title="Receipts" canEdit={canEdit} busy={busy === 'r'} onSave={save(['receipt', 'label_size'], 'r')}>
        <Select label="Paper" value={v.receipt.paper} onChange={sub('receipt', 'paper')} disabled={dis}>
          <option value="80mm">80 mm thermal</option><option value="58mm">58 mm thermal</option><option value="a4">A4 invoice</option>
        </Select>
        <Checkbox label="Print the shop logo" checked={Boolean(v.receipt.show_logo)} onChange={sub('receipt', 'show_logo')} disabled={dis} />
        <Checkbox label="Show VAT / NHIL / GETFund breakdown" checked={Boolean(v.receipt.show_tax_breakdown)} onChange={sub('receipt', 'show_tax_breakdown')} disabled={dis} />
        <Checkbox label="Print a QR code customers can scan to verify the receipt" checked={Boolean(v.receipt.show_verify_qr)} onChange={sub('receipt', 'show_verify_qr')} disabled={dis} />
        <Select label="Shelf / barcode label size" value={v.label_size} onChange={top('label_size')} disabled={dis}>
          <option value="50x30">50 × 30 mm</option><option value="38x25">38 × 25 mm</option><option value="a4_65">A4 sheet, 65 labels</option>
        </Select>
      </Section>
      <Section title="Loyalty points" text="Customers earn points on purchases and can pay with them." canEdit={canEdit} busy={busy === 'l'} onSave={save(['loyalty'], 'l')}>
        <Checkbox label="Loyalty is on" checked={Boolean(v.loyalty.enabled)} onChange={sub('loyalty', 'enabled')} disabled={dis} />
        <div className="grid gap-3 sm:grid-cols-3">
          <Input label="For every (₵)" value={v.loyalty.earn_per_amount} onChange={sub('loyalty', 'earn_per_amount')} disabled={dis} inputMode="decimal" />
          <Input label="Earn points" value={v.loyalty.points_per_earn} onChange={sub('loyalty', 'points_per_earn')} disabled={dis} inputMode="numeric" />
          <Input label="1 point is worth (₵)" value={v.loyalty.redeem_point_value} onChange={sub('loyalty', 'redeem_point_value')} disabled={dis} inputMode="decimal" />
        </div>
      </Section>
      <Section title="SMS" text="Digital receipts and debt reminders by SMS." canEdit={canEdit} busy={busy === 's'} onSave={save(['sms', 'debt_reminders'], 's')}>
        <Checkbox label="SMS is on" checked={Boolean(v.sms.enabled)} onChange={sub('sms', 'enabled')} disabled={dis} />
        <Checkbox label="Offer an SMS receipt at the till" checked={Boolean(v.sms.receipt_sms)} onChange={sub('sms', 'receipt_sms')} disabled={dis} />
        <div className="grid gap-3 sm:grid-cols-2">
          <Select label="Provider" value={v.sms.provider} onChange={sub('sms', 'provider')} disabled={dis}>
            <option value="mock">Test mode (no real SMS)</option><option value="smsonlinegh">SMSOnlineGH</option>
          </Select>
          <Input label="Sender ID (max 11)" maxLength={11} value={v.sms.sender_id} onChange={sub('sms', 'sender_id')} disabled={dis} />
        </div>
        <Checkbox label="Remind warehouse credit customers before and after the due date" checked={Boolean(v.debt_reminders.enabled)} onChange={sub('debt_reminders', 'enabled')} disabled={dis} />
        <div className="grid gap-3 sm:grid-cols-3">
          <Input label="Days before due" value={v.debt_reminders.days_before} onChange={sub('debt_reminders', 'days_before')} disabled={dis} inputMode="numeric" />
          <Input label="Repeat every (days overdue)" value={v.debt_reminders.every_n_days_overdue} onChange={sub('debt_reminders', 'every_n_days_overdue')} disabled={dis} inputMode="numeric" />
          <Input label="Max reminders" value={v.debt_reminders.max_reminders} onChange={sub('debt_reminders', 'max_reminders')} disabled={dis} inputMode="numeric" />
        </div>
      </Section>
      <Section title="Till and stock rules" canEdit={canEdit} busy={busy === 'o'}
        onSave={save(['prices_include_tax', 'allow_negative_stock', 'transfer_mode', 'costing_method', 'discount_threshold_pct', 'refund_override_limit', 'auto_lock_minutes', 'offline_max_hours', 'shift_over_short_threshold', 'credit_default_due_days', 'dead_stock_days'], 'o')}>
        <Checkbox label="Shelf prices include tax" checked={Boolean(v.prices_include_tax)} onChange={top('prices_include_tax')} disabled={dis} />
        <Checkbox label="Allow selling below zero stock" hint="Not recommended: stock goes negative until counted." checked={Boolean(v.allow_negative_stock)} onChange={top('allow_negative_stock')} disabled={dis} />
        <div className="grid gap-3 sm:grid-cols-2">
          <Select label="Transfers" value={v.transfer_mode} onChange={top('transfer_mode')} disabled={dis}>
            <option value="two_step">Two steps (dispatch, then receive)</option><option value="one_step">One step (instant)</option>
          </Select>
          <Select label="Stock costing" value={v.costing_method} onChange={top('costing_method')} disabled={dis}>
            <option value="last_cost">Last purchase cost</option><option value="weighted_average">Weighted average</option>
          </Select>
          <Input label="Discount needs manager above (%)" value={v.discount_threshold_pct} onChange={top('discount_threshold_pct', true)} disabled={dis} inputMode="numeric" />
          <Input label="Refund needs manager above (₵)" value={v.refund_override_limit} onChange={top('refund_override_limit')} disabled={dis} inputMode="decimal" />
          <Input label="Lock idle till after (minutes)" value={v.auto_lock_minutes} onChange={top('auto_lock_minutes', true)} disabled={dis} inputMode="numeric" />
          <Input label="Offline selling allowed for (hours)" value={v.offline_max_hours} onChange={top('offline_max_hours', true)} disabled={dis} inputMode="numeric" />
          <Input label="Flag cash over/short above (₵)" value={v.shift_over_short_threshold} onChange={top('shift_over_short_threshold')} disabled={dis} inputMode="decimal" />
          <Input label="Warehouse credit due after (days)" value={v.credit_default_due_days} onChange={top('credit_default_due_days', true)} disabled={dis} inputMode="numeric" />
          <Input label="Dead stock after (days unsold)" value={v.dead_stock_days} onChange={top('dead_stock_days', true)} disabled={dis} inputMode="numeric" />
        </div>
      </Section>
      <Section title="Cashier PIN lock" text="After this many wrong PINs the cashier's PIN locks. Waiting does not unlock it: they ask for a reset on the till and a manager approves it under Staff → PIN resets. Then they choose their new PIN."
        canEdit={canEdit} busy={busy === 'pin'} onSave={save(['pin_policy'], 'pin')}>
        <div className="grid gap-3 sm:grid-cols-2">
          <Select label="Wrong PINs before lock" value={String((v.pin_policy || {}).max_attempts ?? 3)}
            onChange={(e) => setV({ ...v, pin_policy: { ...(v.pin_policy || {}), max_attempts: Number(e.target.value) } })} disabled={dis}>
            <option value="3">3 tries</option><option value="4">4 tries</option><option value="5">5 tries</option>
          </Select>
          <Select label="Time to set the new PIN after approval" value={String((v.pin_policy || {}).approval_minutes ?? 30)}
            onChange={(e) => setV({ ...v, pin_policy: { ...(v.pin_policy || {}), approval_minutes: Number(e.target.value) } })} disabled={dis}>
            <option value="15">15 minutes</option><option value="30">30 minutes</option><option value="60">1 hour</option><option value="120">2 hours</option>
          </Select>
        </div>
      </Section>
      <Section title="Shift times" text="Give each cashier a shift on the Staff page. When they open a shift the till counts down from the start to the closing time and signs them out at zero."
        canEdit={canEdit} busy={busy === 'sh'} onSave={save(['shift_templates', 'shift_timer'], 'sh')}>
        <Checkbox label="Count down shift time on the till" checked={Boolean(v.shift_timer.enabled)} onChange={sub('shift_timer', 'enabled')} disabled={dis} />
        <Checkbox label="Sign the cashier out when the counter reaches zero" hint="A customer being served is finished first." checked={Boolean(v.shift_timer.auto_logout)} onChange={sub('shift_timer', 'auto_logout')} disabled={dis} />
        <Checkbox label="Cashiers must pick a shift time" hint="Managers can always open a shift with no fixed time." checked={Boolean(v.shift_timer.require_shift_time)} onChange={sub('shift_timer', 'require_shift_time')} disabled={dis} />
        <div className="grid gap-3 sm:grid-cols-3">
          <Input label="Warn before end (minutes)" value={v.shift_timer.warn_minutes} onChange={sub('shift_timer', 'warn_minutes')} disabled={dis} inputMode="numeric" />
          <Input label="Grace to finish a sale (minutes)" value={v.shift_timer.grace_minutes} onChange={sub('shift_timer', 'grace_minutes')} disabled={dis} inputMode="numeric" />
          <Input label="Can open early by (minutes)" value={v.shift_timer.early_minutes} onChange={sub('shift_timer', 'early_minutes')} disabled={dis} inputMode="numeric" />
        </div>
        <div className="space-y-2">
          {v.shift_templates.map((t, i) => {
            const setT = (k) => (e) => setV({ ...v, shift_templates: v.shift_templates.map((x, j) => (j === i ? { ...x, [k]: e.target.value } : x)) });
            return (
              <div key={t.key || i} className="grid grid-cols-[1fr_6.5rem_6.5rem_auto] items-end gap-2">
                <Input label={i === 0 ? 'Shift name' : undefined} value={t.name} onChange={setT('name')} disabled={dis} placeholder="e.g. Morning" />
                <Input label={i === 0 ? 'Starts' : undefined} type="time" value={t.start} onChange={setT('start')} disabled={dis} />
                <Input label={i === 0 ? 'Ends' : undefined} type="time" value={t.end} onChange={setT('end')} disabled={dis} />
                <Button type="button" variant="outline" size="sm" disabled={dis} title="Remove this shift" aria-label={`Remove ${t.name}`}
                  onClick={() => setV({ ...v, shift_templates: v.shift_templates.filter((_, j) => j !== i) })}><Icon name="x" className="h-4 w-4" /></Button>
              </div>
            );
          })}
          {!v.shift_templates.length && <p className="text-sm text-gray-500">No shift times: shifts run until the cashier closes them.</p>}
          <Button type="button" size="sm" variant="outline" disabled={dis || v.shift_templates.length >= 12}
            onClick={() => setV({ ...v, shift_templates: [...v.shift_templates, { key: '', name: '', start: '08:00', end: '16:00' }] })}>
            <Icon name="plus" className="mr-1 h-4 w-4" />Add shift time
          </Button>
          <p className="text-xs text-gray-500">An end time earlier than the start (e.g. 22:00 – 06:00) is an overnight shift.</p>
        </div>
      </Section>
    </div>
  );
}

function TaxTab() {
  const canEdit = usePermission('settings.tax');
  const comps = useApi(() => api.get('/v1/tax-components'), []);
  const classes = useApi(() => api.get('/v1/tax-classes'), []);
  const [edit, setEdit] = useState(null);
  const [f, setF] = useState({});
  const openEdit = (c) => { setF(c ? { name: c.name, rate: String(Number(c.rate)), code: c.code } : { code: '', name: '', rate: '', calc_base: 'net' }); setEdit(c || {}); };
  const save = async () => {
    if (edit.id) await api.patch(`/v1/tax-components/${edit.id}`, { name: f.name, rate: f.rate, row_version: edit.row_version });
    else await api.post('/v1/tax-components', { code: f.code.toUpperCase(), name: f.name, rate: f.rate, calc_base: f.calc_base });
    toast.ok('Tax saved — tills pick it up at their next sync'); setEdit(null); comps.reload(); classes.reload();
  };
  const toggle = async (c) => {
    try { await api.patch(`/v1/tax-components/${c.id}`, { is_active: !c.is_active, row_version: c.row_version }); comps.reload(); } catch (e) { toast.error(e.message); }
  };
  return (
    <div className="space-y-4">
      <Alert tone="blue">Set up VAT, NHIL and the GETFund levy at the rates GRA currently publishes. When GRA changes a rate, change it here — every till updates automatically.</Alert>
      <div className="flex justify-between">
        <h2 className="font-semibold text-gray-900">Tax components</h2>
        {canEdit && <Button size="sm" onClick={() => openEdit(null)}><Icon name="plus" className="h-4 w-4" /> Add tax</Button>}
      </div>
      <Table loading={comps.loading} error={comps.error} rows={comps.data}
        columns={[
          { key: 'code', label: 'Code', render: (r) => <span className="font-mono">{r.code}</span> },
          { key: 'name', label: 'Name' },
          { key: 'rate', label: 'Rate', align: 'right', render: (r) => `${Number(r.rate)}%` },
          { key: 'calc_base', label: 'Applied on' },
          { key: 'is_active', label: 'Status', render: (r) => (r.is_active ? <Badge tone="green">Active</Badge> : <Badge>Off</Badge>) },
          { key: 'a', label: '', render: (r) => canEdit && (
            <span className="flex justify-end gap-1">
              <Button size="sm" variant="ghost" onClick={() => openEdit(r)}>Edit</Button>
              <Button size="sm" variant="ghost" onClick={() => toggle(r)}>{r.is_active ? 'Switch off' : 'Switch on'}</Button>
            </span>
          ) },
        ]} />
      <h2 className="pt-2 font-semibold text-gray-900">Tax classes (assigned to products)</h2>
      <Table loading={classes.loading} error={classes.error} rows={classes.data}
        columns={[
          { key: 'name', label: 'Class', render: (r) => <>{r.name}{r.is_default && <Badge tone="gold" className="ml-2">default</Badge>}</> },
          { key: 'treatment', label: 'Treatment' },
          { key: 'components', label: 'Taxes', render: (r) => ((r.components || []).map((c) => c.code).join(' + ') || '—') },
          { key: 'a', label: '', render: (r) => canEdit && !r.is_default && <Button size="sm" variant="ghost" onClick={() => api.patch(`/v1/tax-classes/${r.id}`, { is_default: true, row_version: r.row_version }).then(classes.reload).catch((e) => toast.error(e.message))}>Make default</Button> },
        ]} />
      <FormModal open={Boolean(edit)} title={edit && edit.id ? `Edit ${edit.code}` : 'New tax'} onClose={() => setEdit(null)} onSubmit={save}>
        {(err) => (
          <div className="grid gap-3 sm:grid-cols-2">
            {!(edit && edit.id) && <Input label="Code" value={f.code} onChange={(e) => setF({ ...f, code: e.target.value.toUpperCase() })} error={err.code} placeholder="e.g. VAT" required />}
            <Input label="Name" value={f.name} onChange={(e) => setF({ ...f, name: e.target.value })} error={err.name} required />
            <Input label="Rate (%)" value={f.rate} onChange={(e) => setF({ ...f, rate: e.target.value })} error={err.rate} inputMode="decimal" required />
            {!(edit && edit.id) && (
              <Select label="Applied on" value={f.calc_base} onChange={(e) => setF({ ...f, calc_base: e.target.value })}>
                <option value="net">Net price</option><option value="compound">Net + other taxes</option>
              </Select>
            )}
          </div>
        )}
      </FormModal>
    </div>
  );
}

function ExportTab() {
  const can = usePermission('data.export');
  const list = useApi(() => (can ? api.get('/v1/exports') : Promise.resolve({ data: [] })), [can]);
  const [busy, setBusy] = useState(false);
  const request = async () => {
    setBusy(true);
    try { await withStepUp(() => api.post('/v1/exports')); toast.ok('Export requested — it is usually ready within a few minutes'); list.reload(); }
    catch (e) { if (e.code !== 'STEP_UP_CANCELLED') toast.error(e.message); } finally { setBusy(false); }
  };
  if (!can) return <Alert>Only the owner (or someone with the data export permission) can download the shop's data.</Alert>;
  return (
    <div className="space-y-4">
      <Card className="p-5">
        <h2 className="font-semibold text-gray-900">Download all your data</h2>
        <p className="mt-1 text-sm text-gray-500">A ZIP of CSV files: products, stock, sales, customers, suppliers, expenses, audit log and more. Passwords and secret keys are never included. You can export even if your subscription has ended.</p>
        <Button className="mt-4" loading={busy} onClick={request}>Request a new export</Button>
      </Card>
      <Table loading={list.loading} error={list.error} rows={list.data} empty="No exports yet."
        columns={[
          { key: 'created_at', label: 'Requested', render: (r) => dateTime(r.created_at) },
          { key: 'requested_by', label: 'By' },
          { key: 'status', label: 'Status', render: (r) => <Badge tone={r.status === 'ready' ? 'green' : r.status === 'failed' ? 'red' : r.status === 'expired' ? 'gray' : 'gold'}>{r.status}</Badge> },
          { key: 'size_bytes', label: 'Size', align: 'right', render: (r) => (r.size_bytes ? `${(r.size_bytes / 1048576).toFixed(1)} MB` : '—') },
          { key: 'expires_at', label: 'Available until', render: (r) => (r.expires_at ? dateTime(r.expires_at) : '—') },
          { key: 'a', label: '', render: (r) => (r.download_url ? <a href={r.download_url} className="font-semibold text-brand underline">Download</a> : r.status === 'ready' ? <span className="text-xs text-gray-500">Requested by someone else</span> : null) },
        ]} />
      <Button size="sm" variant="ghost" onClick={list.reload}><Icon name="refresh" className="h-4 w-4" /> Refresh</Button>
    </div>
  );
}

/* Any kind of shop: business type, own units, own product fields. */
const FIELD_TYPE_LABELS = { text: 'Text', number: 'Number', select: 'Pick from a list' };

function ProductsSetupTab() {
  const canEdit = usePermission('settings.manage');
  const setup = useApi(() => api.get('/v1/catalog-setup'), []);
  const [units, setUnits] = useState(null);
  const [fields, setFields] = useState(null);
  const [type, setType] = useState('general');
  const [newUnit, setNewUnit] = useState('');
  const [busy, setBusy] = useState('');
  useEffect(() => {
    if (!setup.data) return;
    setUnits([...setup.data.units]);
    setFields(setup.data.fields.map((f) => ({ ...f, optionsText: f.options.join(', ') })));
    setType(setup.data.business_type);
  }, [setup.data]);
  if (setup.error) return <Alert>{setup.error}</Alert>;
  if (!units || !fields) return <Spinner className="h-6 w-6 text-brand" />;
  const d = setup.data;
  const current = d.types.find((t) => t.key === d.business_type);
  const chosen = d.types.find((t) => t.key === type);
  const dis = !canEdit;

  const refreshProfile = () => { const a = useAuth.getState(); if (a.loadMe) a.loadMe().catch(() => {}); };
  const applyType = async () => {
    setBusy('t');
    try { await api.post('/v1/catalog-setup/business-type', { business_type: type }); toast.ok('Business type saved'); setup.reload(); refreshProfile(); } catch (e) { toast.error(e.message); } finally { setBusy(''); }
  };
  const addUnit = () => {
    const u = newUnit.trim().toLowerCase();
    if (!u || units.includes(u) || d.standard_units.includes(u)) { setNewUnit(''); return; }
    setUnits([...units, u]); setNewUnit('');
  };
  const setField = (i, k, val) => setFields(fields.map((f, j) => (j === i ? { ...f, [k]: val } : f)));
  const saveCatalog = async () => {
    setBusy('c');
    try {
      const clean = fields.filter((f) => f.label.trim()).map((f) => ({
        key: f.key || undefined, label: f.label.trim(), type: f.type, on_receipt: Boolean(f.on_receipt),
        options: f.type === 'select' ? f.optionsText.split(',').map((o) => o.trim()).filter(Boolean) : [],
      }));
      await api.patch('/v1/settings', { settings: { catalog: { units, fields: clean } } });
      toast.ok('Units and product fields saved'); setup.reload(); refreshProfile();
    } catch (e) { toast.error(e.message); } finally { setBusy(''); }
  };

  return (
    <div className="grid gap-4 lg:grid-cols-2">
      <Section title="What you sell" text="Picking a type adds its usual units, product fields and categories. Nothing you already have is removed, so you can switch at any time."
        canEdit={canEdit && type !== d.business_type} onSave={applyType} busy={busy === 't'}>
        <Select label="Business type" value={type} onChange={(e) => setType(e.target.value)} disabled={dis}>
          {d.types.map((t) => <option key={t.key} value={t.key}>{t.label}</option>)}
        </Select>
        <p className="text-sm text-gray-600">Now: <b>{current ? current.label : d.business_type}</b></p>
        {chosen && chosen.key !== d.business_type && (
          <div className="rounded-lg bg-brand-50 p-3 text-sm text-gray-700">
            <p><b>Adds categories:</b> {chosen.categories.join(', ')}</p>
            {chosen.units.length > 0 && <p><b>Adds units:</b> {chosen.units.join(', ')}</p>}
            {chosen.fields.length > 0 && <p><b>Adds product fields:</b> {chosen.fields.map((f) => f.label).join(', ')}</p>}
          </div>
        )}
      </Section>

      <Section title="Units you sell in" text="Every shop has the standard units. Add your own, for example strand, yard, gross or plate.">
        <div className="flex flex-wrap gap-1.5">
          {d.standard_units.map((u) => <Badge key={u} tone="gray">{u}</Badge>)}
          {units.map((u) => (
            <span key={u} className="inline-flex items-center gap-1 rounded-full bg-brand-50 px-2.5 py-0.5 text-xs font-semibold text-brand-700 ring-1 ring-brand-200">
              {u}
              {canEdit && <button type="button" aria-label={`Remove ${u}`} className="text-brand-700 hover:text-red-600" onClick={() => setUnits(units.filter((x) => x !== u))}>×</button>}
            </span>
          ))}
        </div>
        {canEdit && (
          <div className="flex items-end gap-2">
            <Input label="New unit" value={newUnit} maxLength={16} placeholder="e.g. strand" onChange={(e) => setNewUnit(e.target.value)}
              onKeyDown={(e) => { if (e.key === 'Enter') { e.preventDefault(); addUnit(); } }} />
            <Button variant="outline" onClick={addUnit}>Add</Button>
          </div>
        )}
      </Section>

      <div className="lg:col-span-2">
        <Section title="Your product fields" text="Extra details you record on each product, such as bead size, colour, strength or expiry date. List fields can also be used to make variants (for example every colour in every size)."
          canEdit={canEdit} onSave={saveCatalog} busy={busy === 'c'}>
          {fields.length === 0 && <p className="text-sm text-gray-500">No extra fields yet.</p>}
          {fields.map((f, i) => (
            <div key={f.key || `new${i}`} className="grid items-end gap-2 rounded-lg border border-gray-200 p-3 sm:grid-cols-12">
              <div className="sm:col-span-3"><Input label="Field name" value={f.label} maxLength={40} onChange={(e) => setField(i, 'label', e.target.value)} disabled={dis} /></div>
              <div className="sm:col-span-2">
                <Select label="Type" value={f.type} onChange={(e) => setField(i, 'type', e.target.value)} disabled={dis}>
                  {Object.entries(FIELD_TYPE_LABELS).map(([k, l]) => <option key={k} value={k}>{l}</option>)}
                </Select>
              </div>
              <div className="sm:col-span-4">
                {f.type === 'select'
                  ? <Input label="Choices (comma separated)" value={f.optionsText} onChange={(e) => setField(i, 'optionsText', e.target.value)} disabled={dis} placeholder="Red, Blue, Gold" />
                  : <p className="pb-2 text-xs text-gray-500">{f.type === 'number' ? 'Numbers only' : 'Any text'}</p>}
              </div>
              <div className="sm:col-span-2 pb-2"><Checkbox label="On receipt" checked={Boolean(f.on_receipt)} onChange={(e) => setField(i, 'on_receipt', e.target.checked)} disabled={dis} /></div>
              <div className="sm:col-span-1 pb-1 text-right">
                {canEdit && <Button size="sm" variant="ghost" aria-label={`Remove ${f.label || 'field'}`} onClick={() => setFields(fields.filter((_, j) => j !== i))}>Remove</Button>}
              </div>
            </div>
          ))}
          {canEdit && fields.length < 15 && (
            <Button variant="outline" onClick={() => setFields([...fields, { key: '', label: '', type: 'text', optionsText: '', options: [], on_receipt: false }])}>Add a field</Button>
          )}
        </Section>
      </div>
    </div>
  );
}


const SCOPES = [
  ['analytics', 'Analytics (Power BI / Excel)', 'Every report read-only: sales, stock, profit, P&L, tax'],
  ['reports', 'Sales & stock reports', 'Sales and stock reports only'],
  ['sales', 'Sales', 'Sales list and sales reports'],
  ['stock', 'Stock', 'Stock levels per location'],
  ['catalog', 'Catalogue', 'Products, categories, locations, suppliers'],
  ['customers', 'Customers', 'Customer list'],
];

function ApiKeysTab() {
  const me = useAuth((st) => st.me);
  const can = usePermission('apikey.manage');
  const hasApi = Boolean(me && me.features && me.features.api_access);
  const list = useApi(() => (can && hasApi ? api.get('/v1/api-keys') : Promise.resolve({ data: [] })), [can, hasApi]);
  const [form, setForm] = useState(null);
  const [created, setCreated] = useState(null);
  const [revoke, setRevoke] = useState(null);
  if (!can) return <Alert>Only the shop owner can manage API keys.</Alert>;
  if (!hasApi) return <Alert tone="gold">API keys (Power BI, Excel and other apps) come with the Enterprise plan. You can still download any report as CSV from Reports or Analytics.</Alert>;
  const submit = async () => {
    const body = { name: form.name, scopes: form.scopes, expires_at: form.expires_at || null,
      ip_allowlist: form.ips.split(/[\s,]+/).map((x) => x.trim()).filter(Boolean) };
    const r = await withStepUp(() => api.post('/v1/api-keys', body));
    setForm(null);
    setCreated(r.data);
    list.reload();
  };
  return (
    <div className="space-y-4">
      <Card className="p-5">
        <div className="flex flex-wrap items-start justify-between gap-3">
          <div className="max-w-2xl">
            <h2 className="font-semibold text-gray-900">API keys</h2>
            <p className="mt-1 text-sm text-gray-500">Read-only keys for Power BI, Excel Power Query and your own apps. A key can only read this shop's data, can never change anything, and can be limited to certain IP addresses. It is shown once — store it somewhere safe.</p>
          </div>
          <Button onClick={() => setForm({ name: 'Power BI', scopes: ['analytics'], expires_at: '', ips: '' })}><Icon name="plus" className="h-4 w-4" /> New key</Button>
        </div>
      </Card>
      <Table loading={list.loading} error={list.error} rows={list.data} empty="No API keys yet."
        columns={[
          { key: 'name', label: 'Name', render: (k) => <><p className="font-medium">{k.name}</p><p className="font-mono text-xs text-gray-500">{k.prefix}</p></> },
          { key: 'scopes', label: 'Access', render: (k) => <div className="flex flex-wrap gap-1">{k.scopes.map((x) => <Badge key={x} tone="blue">{x}</Badge>)}</div> },
          { key: 'last_used_at', label: 'Last used', render: (k) => (k.last_used_at ? dateTime(k.last_used_at) : 'Never') },
          { key: 'expires_at', label: 'Expires', render: (k) => (k.expires_at ? dateTime(k.expires_at) : 'Never') },
          { key: 'status', label: 'Status', render: (k) => <Badge tone={k.status === 'active' ? 'green' : 'gray'}>{k.status}</Badge> },
          { key: 'a', label: '', render: (k) => (k.status === 'active' ? <Button size="sm" variant="ghost" className="text-red-600" onClick={() => setRevoke(k)}>Revoke</Button> : null) },
        ]} />
      <FormModal open={Boolean(form)} title="New API key" submitLabel="Create key" onClose={() => setForm(null)} onSubmit={submit}>
        {form && (
          <div className="space-y-3">
            <Input label="Name" value={form.name} onChange={(e) => setForm({ ...form, name: e.target.value })} required />
            <fieldset>
              <legend className="mb-1 text-sm font-medium text-gray-700">What it can read</legend>
              <div className="space-y-1.5">
                {SCOPES.map(([k, label, hint]) => (
                  <Checkbox key={k} label={label} hint={hint} checked={form.scopes.includes(k)}
                    onChange={(e) => setForm({ ...form, scopes: e.target.checked ? [...form.scopes, k] : form.scopes.filter((x) => x !== k) })} />
                ))}
              </div>
            </fieldset>
            <Input label="Expires on (optional)" type="date" value={form.expires_at} onChange={(e) => setForm({ ...form, expires_at: e.target.value })} />
            <Input label="Only from these IP addresses (optional)" hint="Comma separated, e.g. 41.66.12.7, 154.160.0.0/16" value={form.ips} onChange={(e) => setForm({ ...form, ips: e.target.value })} />
          </div>
        )}
      </FormModal>
      {created && (
        <div className="fixed inset-0 z-50 grid place-items-center bg-black/40 p-4" role="dialog" aria-modal="true">
          <div className="w-full max-w-lg space-y-4 rounded-xl bg-white p-6 shadow-xl">
            <h2 className="text-lg font-bold">Copy your new key</h2>
            <Alert tone="gold">This is the only time the key is shown. Anyone with it can read the data it allows.</Alert>
            <p className="break-all rounded-lg bg-gray-50 p-3 font-mono text-sm">{created.token}</p>
            <div className="flex flex-wrap justify-end gap-2">
              <Button variant="outline" onClick={() => saveText('saas-pos-powerbi.pq', powerQueryFile({ shopName: me.shop.name, token: created.token }))}><Icon name="download" className="h-4 w-4" /> Power BI file with this key</Button>
              <Button variant="outline" onClick={() => copyText(created.token).then(() => toast.ok('Key copied'))}><Icon name="copy" className="h-4 w-4" /> Copy</Button>
              <Button onClick={() => setCreated(null)}>Done</Button>
            </div>
          </div>
        </div>
      )}
      <ConfirmModal open={Boolean(revoke)} danger title="Revoke this key?" confirmLabel="Revoke"
        message={revoke ? `${revoke.name} will stop working at once. Power BI refreshes that use it will fail.` : ''}
        onClose={() => setRevoke(null)}
        onConfirm={async () => { await withStepUp(() => api.del(`/v1/api-keys/${revoke.id}`)); toast.ok('Key revoked'); setRevoke(null); list.reload(); }} />
    </div>
  );
}

export default function ShopSettings() {
  const [sp, setSp] = useSearchParams();
  const tab = sp.get('tab') || 'business';
  return (
    <>
      <PageHeader title="Shop settings" subtitle="Business details, receipts, loyalty, SMS, tax and data" />
      <Tabs tabs={[{ value: 'business', label: 'Business' }, { value: 'products', label: 'Products & units' }, { value: 'options', label: 'Receipts, loyalty & rules' }, { value: 'tax', label: 'Tax' }, { value: 'export', label: 'Data export' }, { value: 'api', label: 'API keys & Power BI' }]}
        value={tab} onChange={(t) => setSp({ tab: t })} />
      {tab === 'business' && <BusinessTab />}
      {tab === 'products' && <ProductsSetupTab />}
      {tab === 'options' && <OptionsTab />}
      {tab === 'tax' && <TaxTab />}
      {tab === 'export' && <ExportTab />}
      {tab === 'api' && <ApiKeysTab />}
    </>
  );
}
