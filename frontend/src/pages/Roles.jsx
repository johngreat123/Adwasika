// Roles & permissions (spec 6): built-in roles are read-only by name/scope; owners can build
// custom roles from the permission catalogue. Nobody can grant what they do not have.
import { useState } from 'react';
import { api } from '../lib/api';
import { invalidate } from '../lib/lookups';
import { usePermission } from '../stores/auth';
import { withStepUp } from '../components/StepUp';
import { Alert, Badge, Button, Card, Input, PageHeader } from '../components/ui';
import { ConfirmModal, FormModal, Select, toast, useApi } from '../components/kit';
import Icon from '../components/Icon';

function RoleForm({ open, onClose, role, catalogue, onSaved }) {
  const [f, setF] = useState(null);
  const [loadedFor, setLoadedFor] = useState(null);
  const key = role ? role.id : 'new';
  if (open && loadedFor !== key) {
    setLoadedFor(key);
    setF(role
      ? { name: role.name, description: role.description || '', location_scope: role.location_scope, permissions: [...role.permissions] }
      : { name: '', description: '', location_scope: 'assigned', permissions: ['notification.view'] });
  }
  if (!f) return null;
  const toggle = (k) => setF({ ...f, permissions: f.permissions.includes(k) ? f.permissions.filter((p) => p !== k) : [...f.permissions, k] });
  const toggleGroup = (keys, on) => setF({ ...f, permissions: on ? [...new Set([...f.permissions, ...keys])] : f.permissions.filter((p) => !keys.includes(p)) });
  const system = role && role.is_system;
  return (
    <FormModal open={open} onClose={() => { setLoadedFor(null); onClose(); }} wide title={role ? `Edit ${role.name}` : 'New role'} submitLabel="Save role"
      subtitle={system ? 'Built-in role: you can change its permissions but not its name or scope.' : 'Staff with this role get exactly the permissions ticked below.'}
      onSubmit={async () => {
        if (role) {
          if (!system) await withStepUp(() => api.patch(`/v1/roles/${role.id}`, { name: f.name, description: f.description || null, location_scope: f.location_scope }));
          await withStepUp(() => api.put(`/v1/roles/${role.id}/permissions`, { permissions: f.permissions }));
        } else {
          await withStepUp(() => api.post('/v1/roles', { name: f.name, description: f.description || null, location_scope: f.location_scope, permissions: f.permissions }));
        }
        toast.ok('Role saved');
        invalidate('roles');
        setLoadedFor(null);
        onSaved();
      }}>
      {(e) => (
        <>
          <div className="grid gap-4 sm:grid-cols-3">
            <Input label="Role name" value={f.name} onChange={(ev) => setF({ ...f, name: ev.target.value })} error={e.name} disabled={system} required />
            <Input label="Description" value={f.description} onChange={(ev) => setF({ ...f, description: ev.target.value })} error={e.description} disabled={system} />
            <Select label="Location access" value={f.location_scope} onChange={(ev) => setF({ ...f, location_scope: ev.target.value })} error={e.location_scope} disabled={system}>
              <option value="assigned">Only assigned locations</option>
              <option value="all">All locations</option>
            </Select>
          </div>
          {e.permissions && <Alert>{e.permissions}</Alert>}
          <div className="grid max-h-[50vh] gap-3 overflow-y-auto sm:grid-cols-2">
            {Object.entries(catalogue).map(([group, perms]) => {
              const keys = perms.map((p) => p.key);
              const all = keys.every((k) => f.permissions.includes(k));
              return (
                <div key={group} className="rounded-lg border border-gray-200 p-3">
                  <label className="mb-1 flex items-center gap-2 text-sm font-bold capitalize">
                    <input type="checkbox" className="h-4 w-4 rounded border-gray-300 text-brand" checked={all} onChange={(ev) => toggleGroup(keys, ev.target.checked)} /> {group}
                  </label>
                  {perms.map((p) => (
                    <label key={p.key} className="flex items-start gap-2 py-0.5 pl-6 text-sm">
                      <input type="checkbox" className="mt-0.5 h-4 w-4 rounded border-gray-300 text-brand" checked={f.permissions.includes(p.key)} onChange={() => toggle(p.key)} />
                      <span>{p.description} <span className="text-xs text-gray-400">{p.key}</span></span>
                    </label>
                  ))}
                </div>
              );
            })}
          </div>
        </>
      )}
    </FormModal>
  );
}

export default function Roles() {
  const canManage = usePermission('role.manage');
  const roles = useApi(() => api.get('/v1/roles'), []);
  const catalogue = useApi(() => api.get('/v1/permissions'), []);
  const [form, setForm] = useState(null);
  const [del, setDel] = useState(null);
  return (
    <div>
      <PageHeader title="Roles & permissions" subtitle="What each kind of staff member is allowed to do"
        actions={canManage && <Button onClick={() => setForm({})}><Icon name="plus" className="h-4 w-4" /> New role</Button>} />
      {roles.error && <Alert>{roles.error}</Alert>}
      <div className="grid gap-4 md:grid-cols-2 xl:grid-cols-3">
        {roles.data && roles.data.map((r) => (
          <Card key={r.id} className="flex flex-col p-5">
            <div className="flex items-center justify-between gap-2">
              <h2 className="text-lg font-bold">{r.name}</h2>
              <div className="flex gap-1">
                {r.is_system && <Badge>built-in</Badge>}
                <Badge tone={r.location_scope === 'all' ? 'gold' : 'blue'}>{r.location_scope === 'all' ? 'all locations' : 'assigned locations'}</Badge>
              </div>
            </div>
            <p className="mt-1 text-sm text-gray-500">{r.description}</p>
            <p className="mt-3 text-sm"><b>{r.permissions.length}</b> permissions · <b>{r.user_count}</b> staff</p>
            <div className="mt-3 flex flex-wrap gap-1">
              {r.permissions.slice(0, 12).map((p) => <span key={p} className="rounded bg-gray-100 px-1.5 py-0.5 text-[11px] text-gray-600">{p}</span>)}
              {r.permissions.length > 12 && <span className="text-xs text-gray-500">+{r.permissions.length - 12} more</span>}
            </div>
            {canManage && !r.is_owner && (
              <div className="mt-auto flex gap-2 pt-4">
                <Button size="sm" variant="outline" onClick={() => setForm(r)}><Icon name="edit" className="h-4 w-4" /> Edit</Button>
                {!r.is_system && r.user_count === 0 && <Button size="sm" variant="ghost" onClick={() => setDel(r)}>Delete</Button>}
              </div>
            )}
          </Card>
        ))}
      </div>
      {catalogue.data && <RoleForm open={Boolean(form)} role={form && form.id ? form : null} catalogue={catalogue.data} onClose={() => setForm(null)} onSaved={() => { setForm(null); roles.reload(); }} />}
      <ConfirmModal open={Boolean(del)} onClose={() => setDel(null)} danger title={del ? `Delete role ${del.name}?` : ''} confirmLabel="Delete"
        onConfirm={async () => { await withStepUp(() => api.del(`/v1/roles/${del.id}`)); toast.ok('Role deleted'); invalidate('roles'); roles.reload(); }} />
    </div>
  );
}
