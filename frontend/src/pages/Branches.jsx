// Branches: live performance cards plus create / edit / deactivate (spec 4).
import { useMemo, useState } from 'react';
import { Link } from 'react-router-dom';
import { api } from '../lib/api';
import { cedis, qty, timeAgo } from '../lib/money';
import { invalidate } from '../lib/lookups';
import { useAuth, usePermission } from '../stores/auth';
import { withStepUp } from '../components/StepUp';
import { Alert, Badge, Button, Card, Empty, Input, PageHeader, Spinner } from '../components/ui';
import { Checkbox, ConfirmModal, FormModal, Select, Textarea, toast, useApi, useLive } from '../components/kit';
import Icon from '../components/Icon';

export function ManagerSelect({ value, onChange, error }) {
  const users = useApi(() => api.get('/v1/users', { per_page: 100, status: 'active' }), []);
  return (
    <Select label="Manager" value={value || ''} onChange={(e) => onChange(e.target.value)} error={error}>
      <option value="">No manager yet</option>
      {(users.data || []).filter((u) => !u.role.is_owner).map((u) => <option key={u.id} value={u.id}>{u.name} — {u.role.name}</option>)}
    </Select>
  );
}

const EMPTY = { name: '', code: '', city: '', region: '', phone: '', email: '', address: '', manager_user_id: '', opening_time: '08:00', closing_time: '20:00', receipt_header: '', receipt_footer: '', create_warehouse: true };

function BranchForm({ open, onClose, branch, onSaved }) {
  const [f, setF] = useState(EMPTY);
  const [loadedFor, setLoadedFor] = useState(null);
  const key = branch ? branch.id : 'new';
  if (open && loadedFor !== key) {
    setLoadedFor(key);
    setF(branch ? {
      name: branch.name, code: branch.code, city: branch.city || '', region: (branch.branch && branch.branch.region) || '', phone: branch.phone || '',
      email: (branch.branch && branch.branch.email) || '', address: branch.address || '', manager_user_id: branch.manager ? String(branch.manager.id) : '',
      opening_time: (branch.branch && branch.branch.opening_time) || '', closing_time: (branch.branch && branch.branch.closing_time) || '',
      receipt_header: (branch.branch && branch.branch.receipt_header) || '', receipt_footer: (branch.branch && branch.branch.receipt_footer) || '', create_warehouse: false,
    } : EMPTY);
  }
  const set = (k) => (e) => setF({ ...f, [k]: e && e.target ? (e.target.type === 'checkbox' ? e.target.checked : e.target.value) : e });
  const close = () => { setLoadedFor(null); onClose(); };
  return (
    <FormModal open={open} onClose={close} wide title={branch ? `Edit ${branch.name}` : 'Add branch'}
      subtitle={branch ? branch.code : 'A shop location with its own tills, staff and stock.'} submitLabel={branch ? 'Save changes' : 'Create branch'}
      onSubmit={async () => {
        const body = {
          name: f.name, city: f.city || null, region: f.region || null, phone: f.phone || null, email: f.email || null, address: f.address || null,
          manager_user_id: f.manager_user_id ? Number(f.manager_user_id) : null, opening_time: f.opening_time || null, closing_time: f.closing_time || null,
          receipt_header: f.receipt_header || null, receipt_footer: f.receipt_footer || null,
        };
        if (!branch) {
          if (f.code) body.code = f.code.toUpperCase();
          body.create_warehouse = f.create_warehouse;
        } else {
          body.row_version = branch.row_version;
        }
        const r = branch ? await api.patch(`/v1/branches/${branch.id}`, body) : await api.post('/v1/branches', body);
        toast.ok(branch ? 'Branch saved' : `${r.data.name} (${r.data.code}) created`);
        invalidate('locations');
        useAuth.getState().loadMe().catch(() => {});
        setLoadedFor(null);
        onSaved(r.data);
      }}>
      {(e) => (
        <>
          <div className="grid gap-4 sm:grid-cols-2">
            <Input label="Branch name" value={f.name} onChange={set('name')} error={e.name} required placeholder="e.g. Takoradi Market Circle" />
            {branch ? <Input label="Code" value={f.code} disabled hint="Codes never change: they appear on receipts and reports." />
              : <Input label="Code (optional)" value={f.code} onChange={set('code')} error={e.code} placeholder="Auto: BR-TAK-001" />}
            <Input label="City / town" value={f.city} onChange={set('city')} error={e.city} />
            <Input label="Region" value={f.region} onChange={set('region')} error={e.region} placeholder="e.g. Western" />
            <Input label="Phone" value={f.phone} onChange={set('phone')} error={e.phone} />
            <Input label="Email" type="email" value={f.email} onChange={set('email')} error={e.email} />
          </div>
          <Input label="Address" value={f.address} onChange={set('address')} error={e.address} />
          <div className="grid gap-4 sm:grid-cols-3">
            <ManagerSelect value={f.manager_user_id} onChange={set('manager_user_id')} error={e.manager_user_id} />
            <Input label="Opens" type="time" value={f.opening_time} onChange={set('opening_time')} error={e.opening_time} />
            <Input label="Closes" type="time" value={f.closing_time} onChange={set('closing_time')} error={e.closing_time} />
          </div>
          <div className="grid gap-4 sm:grid-cols-2">
            <Textarea label="Receipt header" rows={2} value={f.receipt_header} onChange={set('receipt_header')} error={e.receipt_header} />
            <Textarea label="Receipt footer" rows={2} value={f.receipt_footer} onChange={set('receipt_footer')} error={e.receipt_footer} placeholder="Thank you for shopping with us!" />
          </div>
          {!branch && <Checkbox label="Also create a branch warehouse (store room)" hint="Lets the branch keep back-stock and fetch it instantly at the POS." checked={f.create_warehouse} onChange={set('create_warehouse')} />}
        </>
      )}
    </FormModal>
  );
}

export function useLocationActions(reload) {
  const [confirm, setConfirm] = useState(null);
  const modal = (
    <ConfirmModal open={Boolean(confirm)} onClose={() => setConfirm(null)} danger={confirm && confirm.action === 'deactivate'}
      title={confirm ? (confirm.action === 'deactivate' ? `Deactivate ${confirm.loc.name}?` : `Re-activate ${confirm.loc.name}?`) : ''}
      message={confirm && confirm.action === 'deactivate' ? 'Its tills are signed out and it disappears from selling. Stock must be zero and no transfers may be open.' : 'It will count towards your plan limit again.'}
      confirmLabel={confirm && confirm.action === 'deactivate' ? 'Deactivate' : 'Re-activate'} askReason={confirm && confirm.action === 'deactivate'}
      onConfirm={async (reason) => {
        const path = `/v1/locations/${confirm.loc.id}/${confirm.action}`;
        await (confirm.action === 'deactivate' ? withStepUp(() => api.post(path, { reason })) : api.post(path, {}));
        toast.ok(confirm.action === 'deactivate' ? 'Deactivated' : 'Re-activated');
        invalidate('locations');
        reload();
      }} />
  );
  return [setConfirm, modal];
}

export default function Branches() {
  const canManage = usePermission('location.manage');
  const usage = useAuth((s) => s.me && s.me.usage);
  const list = useApi(() => api.get('/v1/branches', { active: 'all' }), []);
  const live = useApi(() => api.get('/v1/dashboard/branches'), []);
  useLive(live.reload, 30000);
  const [form, setForm] = useState(null);
  const [ask, confirmModal] = useLocationActions(list.reload);
  const liveById = useMemo(() => Object.fromEntries((live.data || []).map((b) => [b.id, b])), [live.data]);
  const atLimit = usage && usage.branches && usage.branches.max !== null && usage.branches.used >= usage.branches.max;

  return (
    <div>
      <PageHeader title="Branches" subtitle="Shops where you sell: sales today, staff, stock and tills"
        actions={canManage && <Button onClick={() => setForm({})} disabled={atLimit}><Icon name="plus" className="h-4 w-4" /> Add branch</Button>} />
      {usage && usage.branches && (
        <p className="-mt-4 mb-4 text-sm text-gray-500">
          Plan usage: {usage.branches.used} of {usage.branches.max ?? '∞'} branches.
          {atLimit && <> You have reached your plan limit — <Link to="/settings" className="font-semibold text-brand-700 underline">upgrade your plan</Link> to add more.</>}
        </p>
      )}
      {list.error && <Alert>{list.error}</Alert>}
      {list.loading && !list.data && <div className="grid h-40 place-items-center text-brand"><Spinner /></div>}
      {list.data && list.data.length === 0 && <Empty title="No branches yet">Add your first branch to start selling.</Empty>}
      <div className="grid gap-4 md:grid-cols-2">
        {list.data && list.data.map((b) => {
          const l = liveById[b.id] || {};
          return (
            <Card key={b.id} className={`p-5 ${b.is_active ? '' : 'opacity-60'}`}>
              <div className="flex items-start gap-4">
                <span className="text-brand"><Icon name="branches" className="h-12 w-12" strokeWidth={1.5} /></span>
                <div className="min-w-0 flex-1">
                  <div className="flex items-center justify-between gap-2">
                    <h2 className="truncate text-lg font-extrabold uppercase text-accent-600">{b.name}</h2>
                    {b.is_active ? <Badge tone={l.online ? 'green' : 'gray'}>{l.online ? 'Online' : 'Offline'}</Badge> : <Badge tone="red">Inactive</Badge>}
                  </div>
                  <p className="text-sm text-gray-500">{b.code}{b.city ? ` · ${b.city}` : ''}{b.manager ? ` · Manager: ${b.manager.name}` : ''}</p>
                  <dl className="mt-3 grid grid-cols-4 gap-3 text-sm">
                    <div><dt className="text-gray-500">Sales today</dt><dd className="font-bold">{cedis(l.sales_today || 0)}</dd></div>
                    <div><dt className="text-gray-500">Transactions</dt><dd className="font-bold">{l.transactions_today || 0}</dd></div>
                    <div><dt className="text-gray-500">Staff</dt><dd className="font-bold">{b.staff_count}</dd></div>
                    <div><dt className="text-gray-500">Stock units</dt><dd className="font-bold">{qty(b.stock.units)}</dd></div>
                  </dl>
                  <p className="mt-3 text-sm text-gray-600">
                    {b.stock.low_stock > 0 ? <span className="font-semibold text-accent-600">{b.stock.low_stock} low-stock lines · </span> : null}
                    {b.warehouse ? `Store room: ${b.warehouse.code}` : 'No store room'}
                    {l.last_heartbeat_at !== undefined ? ` · Till seen ${timeAgo(l.last_heartbeat_at)}` : ''}
                  </p>
                  <div className="mt-4 flex flex-wrap gap-2">
                    <Link to={`/inventory?location_id=${b.id}`}><Button size="sm" variant="outline">View stock</Button></Link>
                    <Link to={`/staff?location_id=${b.id}`}><Button size="sm" variant="outline">Staff</Button></Link>
                    {canManage && b.is_active && <Button size="sm" variant="ghost" onClick={() => setForm(b)}><Icon name="edit" className="h-4 w-4" /> Edit</Button>}
                    {canManage && (b.is_active
                      ? <Button size="sm" variant="ghost" onClick={() => ask({ loc: b, action: 'deactivate' })}>Deactivate</Button>
                      : <Button size="sm" variant="outline" onClick={() => ask({ loc: b, action: 'activate' })}>Re-activate</Button>)}
                  </div>
                </div>
              </div>
            </Card>
          );
        })}
      </div>
      <BranchForm open={Boolean(form)} branch={form && form.id ? form : null} onClose={() => setForm(null)} onSaved={() => { setForm(null); list.reload(); live.reload(); }} />
      {confirmModal}
    </div>
  );
}
