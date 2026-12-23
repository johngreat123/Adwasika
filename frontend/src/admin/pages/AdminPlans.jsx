// Plans & pricing: prices (₵), limits and feature flags per plan.
import { useState } from 'react';
import { api } from '../../lib/api';
import { cedis } from '../../lib/money';
import { withStepUp } from '../../components/StepUp';
import { Alert, Badge, Button, Card, Input, PageHeader } from '../../components/ui';
import { Checkbox, ConfirmModal, FormModal, toast, useApi } from '../../components/kit';
import Icon from '../../components/Icon';

const FEATURE_LABEL = {
  offline_pos: 'Offline POS', sms: 'SMS (monthly limit)', multi_warehouse: 'Branch warehouses', transfers: 'Stock transfers', api_access: 'API access',
  audit_log_export: 'Audit log export', loyalty: 'Loyalty points', purchasing: 'Purchasing & suppliers', reconciliation: 'Reconciliation', customer_display: 'Customer display',
};
const toCedis = (p) => (p === null || p === undefined ? '' : (Number(p) / 100).toFixed(2));

function PlanForm({ open, onClose, plan, featureKeys, onSaved }) {
  const [f, setF] = useState(null);
  const [loadedFor, setLoadedFor] = useState(null);
  const key = plan ? plan.id : 'new';
  if (open && loadedFor !== key) {
    setLoadedFor(key);
    setF(plan ? {
      code: plan.code, name: plan.name, description: plan.description || '', price_monthly: toCedis(plan.price_monthly), annual_free_months: String(plan.annual_free_months),
      max_branches: plan.max_branches ?? '', max_warehouses: plan.max_warehouses ?? '', max_users: plan.max_users ?? '', is_public: plan.is_public, sort_order: String(plan.sort_order),
      features: Object.fromEntries(featureKeys.map((k) => [k, { enabled: Boolean(plan.features[k] && plan.features[k].enabled), limit: plan.features[k] && plan.features[k].limit !== null ? String(plan.features[k].limit) : '' }])),
    } : {
      code: '', name: '', description: '', price_monthly: '', annual_free_months: '2', max_branches: '1', max_warehouses: '1', max_users: '3', is_public: true, sort_order: '10',
      features: Object.fromEntries(featureKeys.map((k) => [k, { enabled: k === 'offline_pos', limit: '' }])),
    });
  }
  if (!f) return null;
  const set = (k) => (e) => setF({ ...f, [k]: e.target.type === 'checkbox' ? e.target.checked : e.target.value });
  const num = (v) => (v === '' || v === null ? null : Number(v));
  return (
    <FormModal open={open} onClose={() => { setLoadedFor(null); onClose(); }} wide title={plan ? `Edit ${plan.name}` : 'New plan'} submitLabel="Save plan"
      onSubmit={async () => {
        const body = {
          name: f.name, description: f.description || null, price_monthly: f.price_monthly, annual_free_months: Number(f.annual_free_months),
          max_branches: num(f.max_branches), max_warehouses: num(f.max_warehouses), max_users: num(f.max_users), is_public: f.is_public, sort_order: Number(f.sort_order),
          features: Object.fromEntries(Object.entries(f.features).map(([k, v]) => [k, { enabled: v.enabled, limit: v.limit === '' ? null : Number(v.limit) }])),
        };
        if (!plan) body.code = f.code;
        else body.row_version = plan.row_version;
        await withStepUp(() => (plan ? api.patch(`/v1/admin/plans/${plan.id}`, body) : api.post('/v1/admin/plans', body)));
        toast.ok('Plan saved');
        setLoadedFor(null);
        onSaved();
      }}>
      {(e) => (
        <>
          <div className="grid gap-4 sm:grid-cols-3">
            <Input label="Code" value={f.code} onChange={set('code')} error={e.code} disabled={Boolean(plan)} required placeholder="business" />
            <Input label="Name" value={f.name} onChange={set('name')} error={e.name} required />
            <Input label="Price per month (₵)" inputMode="decimal" value={f.price_monthly} onChange={set('price_monthly')} error={e.price_monthly} required />
          </div>
          <Input label="Description" value={f.description} onChange={set('description')} error={e.description} />
          <div className="grid gap-4 sm:grid-cols-5">
            <Input label="Free months on annual" type="number" value={f.annual_free_months} onChange={set('annual_free_months')} error={e.annual_free_months} />
            <Input label="Max branches" type="number" value={f.max_branches} onChange={set('max_branches')} error={e.max_branches} hint="Empty = unlimited" />
            <Input label="Max warehouses" type="number" value={f.max_warehouses} onChange={set('max_warehouses')} error={e.max_warehouses} hint="Empty = unlimited" />
            <Input label="Max staff" type="number" value={f.max_users} onChange={set('max_users')} error={e.max_users} hint="Empty = unlimited" />
            <Input label="Sort order" type="number" value={f.sort_order} onChange={set('sort_order')} error={e.sort_order} />
          </div>
          <Checkbox label="Public (shown on the pricing page)" checked={f.is_public} onChange={set('is_public')} />
          <div>
            <p className="mb-2 text-sm font-medium text-gray-700">Features</p>
            <div className="grid gap-2 sm:grid-cols-2">
              {featureKeys.map((k) => (
                <div key={k} className="flex items-center gap-2 rounded-lg border border-gray-200 px-3 py-2">
                  <input type="checkbox" className="h-4 w-4 rounded border-gray-300 text-brand" checked={f.features[k].enabled}
                    onChange={(ev) => setF({ ...f, features: { ...f.features, [k]: { ...f.features[k], enabled: ev.target.checked } } })} />
                  <span className="flex-1 text-sm">{FEATURE_LABEL[k] || k}</span>
                  {k === 'sms' && <input className="h-8 w-20 rounded border border-gray-300 px-2 text-right text-sm" placeholder="∞" value={f.features[k].limit}
                    onChange={(ev) => setF({ ...f, features: { ...f.features, [k]: { ...f.features[k], limit: ev.target.value } } })} />}
                </div>
              ))}
            </div>
          </div>
        </>
      )}
    </FormModal>
  );
}

export default function AdminPlans() {
  const d = useApi(() => api.get('/v1/admin/plans'), []);
  const [form, setForm] = useState(null);
  const [del, setDel] = useState(null);
  const keys = (d.data && d.data.feature_keys) || [];
  return (
    <div>
      <PageHeader title="Plans & pricing" subtitle="What shops pay and what each plan unlocks"
        actions={<Button onClick={() => setForm({})}><Icon name="plus" className="h-4 w-4" /> New plan</Button>} />
      {d.error && <Alert>{d.error}</Alert>}
      <div className="grid gap-4 lg:grid-cols-3">
        {d.data && d.data.plans.map((p) => (
          <Card key={p.id} className="flex flex-col p-6">
            <div className="flex items-center justify-between">
              <h2 className="text-xl font-extrabold">{p.name}</h2>
              {!p.is_public && <Badge>hidden</Badge>}
            </div>
            <p className="mt-1 text-sm text-gray-500">{p.description}</p>
            <p className="mt-4 text-3xl font-extrabold text-brand-700">{cedis(p.price_monthly)}<span className="text-sm font-medium text-gray-500">/month</span></p>
            <p className="text-xs text-gray-500">{cedis(p.price_annual)}/year ({p.annual_free_months} months free)</p>
            <ul className="mt-4 space-y-1 text-sm">
              <li>{p.max_branches ?? 'Unlimited'} branch{p.max_branches === 1 ? '' : 'es'}</li>
              <li>{p.max_warehouses ?? 'Unlimited'} warehouse{p.max_warehouses === 1 ? '' : 's'}</li>
              <li>{p.max_users ?? 'Unlimited'} staff accounts</li>
              {keys.map((k) => (
                <li key={k} className={p.features[k] && p.features[k].enabled ? 'text-gray-900' : 'text-gray-400 line-through'}>
                  {FEATURE_LABEL[k] || k}{k === 'sms' && p.features[k] && p.features[k].enabled ? ` (${p.features[k].limit ?? 'unlimited'})` : ''}
                </li>
              ))}
            </ul>
            <div className="mt-auto flex items-center justify-between pt-5">
              <span className="text-sm text-gray-500">{p.shops} shop{p.shops === 1 ? '' : 's'}</span>
              <div className="flex gap-2">
                <Button size="sm" variant="outline" onClick={() => setForm(p)}>Edit</Button>
                {p.shops === 0 && <Button size="sm" variant="ghost" onClick={() => setDel(p)}>Delete</Button>}
              </div>
            </div>
          </Card>
        ))}
      </div>
      <PlanForm open={Boolean(form)} plan={form && form.id ? form : null} featureKeys={keys} onClose={() => setForm(null)} onSaved={() => { setForm(null); d.reload(); }} />
      <ConfirmModal open={Boolean(del)} onClose={() => setDel(null)} danger title={del ? `Delete ${del.name}?` : ''} confirmLabel="Delete"
        onConfirm={async () => { await withStepUp(() => api.del(`/v1/admin/plans/${del.id}`)); toast.ok('Plan deleted'); d.reload(); }} />
    </div>
  );
}
