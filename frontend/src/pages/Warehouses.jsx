// Warehouses: the main warehouse plus one store room per branch. Create / edit / deactivate.
import { useState } from 'react';
import { Link } from 'react-router-dom';
import { api } from '../lib/api';
import { qty } from '../lib/money';
import { invalidate, LOCATION_TYPES, useLookup } from '../lib/lookups';
import { useAuth, usePermission } from '../stores/auth';
import { Alert, Badge, Button, Card, Empty, Input, PageHeader, Spinner } from '../components/ui';
import { FormModal, Select, toast, useApi } from '../components/kit';
import Icon from '../components/Icon';
import { ManagerSelect, useLocationActions } from './Branches';

function WarehouseForm({ open, onClose, warehouse, onSaved, takenBranchIds }) {
  const branches = useLookup('locations').filter((l) => l.type === 'branch' && l.is_active);
  const [f, setF] = useState({});
  const [loadedFor, setLoadedFor] = useState(null);
  const key = warehouse ? warehouse.id : 'new';
  if (open && loadedFor !== key) {
    setLoadedFor(key);
    setF(warehouse
      ? { name: warehouse.name, city: warehouse.city || '', phone: warehouse.phone || '', address: warehouse.address || '', manager_user_id: warehouse.manager ? String(warehouse.manager.id) : '' }
      : { name: '', code: '', branch_location_id: '', city: '', phone: '', address: '', manager_user_id: '' });
  }
  const set = (k) => (e) => setF({ ...f, [k]: e && e.target ? e.target.value : e });
  const close = () => { setLoadedFor(null); onClose(); };
  const free = branches.filter((b) => !takenBranchIds.includes(b.id));
  return (
    <FormModal open={open} onClose={close} title={warehouse ? `Edit ${warehouse.name}` : 'Add branch warehouse'}
      subtitle={warehouse ? warehouse.code : 'A store room that belongs to one branch. Each branch can have one.'} submitLabel={warehouse ? 'Save changes' : 'Create warehouse'}
      onSubmit={async () => {
        const body = { name: f.name, city: f.city || null, phone: f.phone || null, address: f.address || null, manager_user_id: f.manager_user_id ? Number(f.manager_user_id) : null };
        if (!warehouse) {
          body.branch_location_id = Number(f.branch_location_id);
          if (f.code) body.code = f.code.toUpperCase();
        } else {
          body.row_version = warehouse.row_version;
        }
        const r = warehouse ? await api.patch(`/v1/warehouses/${warehouse.id}`, body) : await api.post('/v1/warehouses', body);
        toast.ok(warehouse ? 'Warehouse saved' : `${r.data.name} (${r.data.code}) created`);
        invalidate('locations');
        useAuth.getState().loadMe().catch(() => {});
        setLoadedFor(null);
        onSaved(r.data);
      }}>
      {(e) => (
        <>
          {!warehouse && (
            <Select label="Belongs to branch" value={f.branch_location_id} onChange={set('branch_location_id')} error={e.branch_location_id} required
              hint={free.length === 0 ? 'Every branch already has a store room.' : undefined}>
              <option value="">Choose a branch…</option>
              {free.map((b) => <option key={b.id} value={b.id}>{b.name} ({b.code})</option>)}
            </Select>
          )}
          <div className="grid gap-4 sm:grid-cols-2">
            <Input label="Name" value={f.name || ''} onChange={set('name')} error={e.name} required placeholder="e.g. Takoradi Store Room" />
            {!warehouse && <Input label="Code (optional)" value={f.code || ''} onChange={set('code')} error={e.code} placeholder="Auto: WH-TAK-001" />}
            <Input label="City" value={f.city || ''} onChange={set('city')} error={e.city} />
            <Input label="Phone" value={f.phone || ''} onChange={set('phone')} error={e.phone} />
          </div>
          <Input label="Address" value={f.address || ''} onChange={set('address')} error={e.address} />
          <ManagerSelect value={f.manager_user_id} onChange={set('manager_user_id')} error={e.manager_user_id} />
        </>
      )}
    </FormModal>
  );
}

export default function Warehouses() {
  const canManage = usePermission('location.manage');
  const me = useAuth((s) => s.me);
  const usage = me && me.usage;
  const multi = me && me.features && me.features.multi_warehouse;
  const list = useApi(() => api.get('/v1/warehouses', { active: 'all' }), []);
  const [form, setForm] = useState(null);
  const [ask, confirmModal] = useLocationActions(list.reload);
  const atLimit = usage && usage.warehouses && usage.warehouses.max !== null && usage.warehouses.used >= usage.warehouses.max;
  const taken = (list.data || []).filter((w) => w.is_active && w.branch_id).map((w) => (w.parent_branch ? w.parent_branch.location_id : null)).filter(Boolean);

  return (
    <div>
      <PageHeader title="Warehouses" subtitle="Stock on hand, inbound transfers and low-stock lines"
        actions={canManage && multi && <Button onClick={() => setForm({})} disabled={atLimit}><Icon name="plus" className="h-4 w-4" /> Add warehouse</Button>} />
      {usage && usage.warehouses && (
        <p className="-mt-4 mb-4 text-sm text-gray-500">
          Plan usage: {usage.warehouses.used} of {usage.warehouses.max ?? '∞'} warehouses.{atLimit && ' Upgrade your plan to add more.'}
          {!multi && ' Branch warehouses need a plan with multi-warehouse.'}
        </p>
      )}
      {list.error && <Alert>{list.error}</Alert>}
      {list.loading && !list.data && <div className="grid h-40 place-items-center text-brand"><Spinner /></div>}
      {list.data && list.data.length === 0 && <Empty title="No warehouses you can see" />}
      <div className="grid gap-4 md:grid-cols-2 xl:grid-cols-3">
        {list.data && list.data.map((w) => (
          <Card key={w.id} className={`p-5 ${w.is_active ? '' : 'opacity-60'}`}>
            <div className="flex items-center justify-between">
              <span className="text-brand"><Icon name="warehouses" className="h-10 w-10" strokeWidth={1.5} /></span>
              <div className="flex gap-1">
                <Badge tone={w.type === 'main_warehouse' ? 'solidGreen' : 'gray'}>{LOCATION_TYPES[w.type]}</Badge>
                {!w.is_active && <Badge tone="red">Inactive</Badge>}
              </div>
            </div>
            <h2 className="mt-3 text-lg font-extrabold uppercase text-accent-600">{w.code}</h2>
            <p className="text-sm text-gray-600">{w.name}{w.parent_branch ? ` · serves ${w.parent_branch.name}` : ''}</p>
            {w.manager && <p className="text-xs text-gray-500">Manager: {w.manager.name}</p>}
            <dl className="mt-4 grid grid-cols-3 gap-3 text-sm">
              <div><dt className="text-gray-500">Units</dt><dd className="font-bold">{qty(w.stock.units)}</dd></div>
              <div><dt className="text-gray-500">Products</dt><dd className="font-bold">{w.stock.products}</dd></div>
              <div><dt className="text-gray-500">Low</dt><dd className={`font-bold ${w.stock.low_stock ? 'text-accent-600' : ''}`}>{w.stock.low_stock}</dd></div>
            </dl>
            {Number(w.inbound) > 0 && <p className="mt-2 text-sm text-blue-700">{qty(w.inbound)} units on the way in</p>}
            <div className="mt-4 flex flex-wrap gap-2">
              <Link to={`/inventory?location_id=${w.id}`}><Button size="sm" variant="outline">View stock</Button></Link>
              {canManage && w.is_active && <Button size="sm" variant="ghost" onClick={() => setForm(w)}><Icon name="edit" className="h-4 w-4" /> Edit</Button>}
              {canManage && w.type !== 'main_warehouse' && (w.is_active
                ? <Button size="sm" variant="ghost" onClick={() => ask({ loc: w, action: 'deactivate' })}>Deactivate</Button>
                : <Button size="sm" variant="outline" onClick={() => ask({ loc: w, action: 'activate' })}>Re-activate</Button>)}
            </div>
          </Card>
        ))}
      </div>
      <WarehouseForm open={Boolean(form)} warehouse={form && form.id ? form : null} takenBranchIds={taken}
        onClose={() => setForm(null)} onSaved={() => { setForm(null); list.reload(); }} />
      {confirmModal}
    </div>
  );
}
