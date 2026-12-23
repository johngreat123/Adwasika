// Staff management (spec 6): create staff with a temporary password, invite by link,
// edit, change role, assign locations, worker transfer, suspend/activate, reset PIN / MFA.
import { useEffect, useMemo, useState } from 'react';
import { useSearchParams } from 'react-router-dom';
import { api } from '../lib/api';
import { dateTime, timeAgo } from '../lib/money';
import { useLookup, locationLabel, LOCATION_TYPES } from '../lib/lookups';
import { useAuth, usePermission } from '../stores/auth';
import { withStepUp } from '../components/StepUp';
import { Alert, Badge, Button, Card, Input, PageHeader } from '../components/ui';
import { Checkbox, ConfirmModal, copyText, FormModal, KV, Modal, Pager, SearchBox, Select, Table, Tabs, toast, useApi, useDebounced, useLive } from '../components/kit';
import Icon from '../components/Icon';

const STATUS_TONE = { active: 'green', invited: 'blue', suspended: 'red', disabled: 'gray' };

function LocationPicker({ value, onChange, error }) {
  const locations = useLookup('locations').filter((l) => l.is_active);
  const toggle = (id) => onChange(value.includes(id) ? value.filter((x) => x !== id) : [...value, id]);
  return (
    <div>
      <span className="mb-1 block text-sm font-medium text-gray-700">Locations</span>
      <div className="grid max-h-48 gap-1 overflow-y-auto rounded-lg border border-gray-200 p-2 sm:grid-cols-2">
        {locations.map((l) => (
          <label key={l.id} className="flex items-center gap-2 rounded px-2 py-1 text-sm hover:bg-gray-50">
            <input type="checkbox" className="h-4 w-4 rounded border-gray-300 text-brand" checked={value.includes(l.id)} onChange={() => toggle(l.id)} />
            <span className="truncate">{l.name} <span className="text-xs text-gray-400">{LOCATION_TYPES[l.type]}</span></span>
          </label>
        ))}
      </div>
      {error ? <span className="mt-1 block text-xs text-red-600">{error}</span>
        : <span className="mt-1 block text-xs text-gray-500">Roles limited to "assigned" locations only see these. The first one ticked is the primary location.</span>}
    </div>
  );
}

function RoleSelect({ value, onChange, error }) {
  const roles = useLookup('roles').filter((r) => !r.is_owner);
  return (
    <Select label="Role" value={value} onChange={(e) => onChange(e.target.value)} error={error} required>
      <option value="">Choose a role…</option>
      {roles.map((r) => <option key={r.id} value={r.id}>{r.name}{r.location_scope === 'all' ? ' (all locations)' : ''}</option>)}
    </Select>
  );
}

function CreateUserModal({ open, onClose, onDone }) {
  const [f, setF] = useState({ name: '', email: '', phone: '', role_id: '', password: '', pin: '', location_ids: [] });
  const set = (k) => (e) => setF({ ...f, [k]: e && e.target ? e.target.value : e });
  const genPassword = () => {
    const chars = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghjkmnpqrstuvwxyz23456789';
    const arr = new Uint32Array(12);
    crypto.getRandomValues(arr);
    setF({ ...f, password: `${Array.from(arr, (n) => chars[n % chars.length]).join('')}@1` });
  };
  return (
    <FormModal open={open} onClose={onClose} title="Add staff member" subtitle="They sign in with this temporary password and must change it on first sign-in." submitLabel="Create staff"
      onSubmit={async () => {
        const body = { name: f.name, email: f.email || null, phone: f.phone || null, role_id: Number(f.role_id), password: f.password, pin: f.pin || null, location_ids: f.location_ids };
        const r = await api.post('/v1/users', body);
        toast.ok(`${r.data.name} created (${r.data.staff_no})`);
        onDone(r.data, f.password);
        setF({ name: '', email: '', phone: '', role_id: '', password: '', pin: '', location_ids: [] });
      }}>
      {(e) => (
        <>
          <Input label="Full name" value={f.name} onChange={set('name')} error={e.name} required />
          <div className="grid gap-4 sm:grid-cols-2">
            <Input label="Email" type="email" value={f.email} onChange={set('email')} error={e.email} hint="Used to sign in to the back office" />
            <Input label="Phone" value={f.phone} onChange={set('phone')} error={e.phone} placeholder="0244 000 000" />
          </div>
          <RoleSelect value={f.role_id} onChange={set('role_id')} error={e.role_id} />
          <LocationPicker value={f.location_ids} onChange={(v) => setF({ ...f, location_ids: v })} error={e.location_ids} />
          <div className="grid gap-4 sm:grid-cols-2">
            <div>
              <Input label="Temporary password" value={f.password} onChange={set('password')} error={e.password} required minLength={10} />
              <button type="button" onClick={genPassword} className="mt-1 text-xs font-semibold text-brand-700 hover:underline">Generate a strong password</button>
            </div>
            <Input label="POS PIN (optional)" inputMode="numeric" maxLength={6} value={f.pin} onChange={set('pin')} error={e.pin} hint="4–6 digits, for signing in at the till" />
          </div>
        </>
      )}
    </FormModal>
  );
}

function InviteModal({ open, onClose, onDone }) {
  const [f, setF] = useState({ name: '', email: '', phone: '', role_id: '', location_ids: [] });
  const [link, setLink] = useState(null);
  const set = (k) => (e) => setF({ ...f, [k]: e && e.target ? e.target.value : e });
  const close = () => { setLink(null); onClose(); };
  if (link) {
    return (
      <Modal open={open} onClose={close} title="Invitation created" footer={<Button onClick={close}>Done</Button>}>
        <p className="text-sm text-gray-600">We sent the invitation by email/SMS where possible. You can also share this link directly. It works once and expires in 72 hours.</p>
        <div className="mt-3 flex gap-2">
          <input readOnly value={link} className="h-10 flex-1 rounded-lg border border-gray-300 bg-gray-50 px-3 text-xs" onFocus={(e) => e.target.select()} />
          <Button variant="outline" onClick={() => copyText(link)}><Icon name="copy" className="h-4 w-4" /> Copy</Button>
        </div>
      </Modal>
    );
  }
  return (
    <FormModal open={open} onClose={close} title="Invite staff" subtitle="They set their own password from the link." submitLabel="Send invitation"
      onSubmit={async () => {
        const r = await api.post('/v1/users/invite', { name: f.name || null, email: f.email || null, phone: f.phone || null, role_id: Number(f.role_id), location_ids: f.location_ids });
        setLink(r.data.invite_link);
        onDone();
        setF({ name: '', email: '', phone: '', role_id: '', location_ids: [] });
      }}>
      {(e) => (
        <>
          <Input label="Name" value={f.name} onChange={set('name')} error={e.name} />
          <div className="grid gap-4 sm:grid-cols-2">
            <Input label="Email" type="email" value={f.email} onChange={set('email')} error={e.email} />
            <Input label="Phone" value={f.phone} onChange={set('phone')} error={e.phone} />
          </div>
          <RoleSelect value={f.role_id} onChange={set('role_id')} error={e.role_id} />
          <LocationPicker value={f.location_ids} onChange={(v) => setF({ ...f, location_ids: v })} error={e.location_ids} />
        </>
      )}
    </FormModal>
  );
}

function UserDrawer({ user, onClose, onChanged }) {
  const me = useAuth((s) => s.me);
  const canManage = usePermission('user.manage');
  const canRole = usePermission('role.manage');
  const canTransfer = usePermission('user.transfer');
  const locations = useLookup('locations').filter((l) => l.is_active);
  const history = useApi(() => api.get(`/v1/users/${user.id}/transfer-history`), [user.id]);
  const [modal, setModal] = useState(null);
  const [edit, setEdit] = useState({ name: user.name, email: user.email || '', phone: user.phone || '' });
  const [roleId, setRoleId] = useState(String(user.role.id));
  const [locIds, setLocIds] = useState(user.locations.map((l) => l.id));
  const [transfer, setTransfer] = useState({ to_location_id: '', from_location_id: user.locations[0] ? String(user.locations[0].id) : '', reason: '' });
  const [pin, setPin] = useState('');
  const shiftTemplates = (me && me.settings && Array.isArray(me.settings.shift_templates)) ? me.settings.shift_templates : [];
  const [shiftTpl, setShiftTpl] = useState(user.shift_template || '');
  const userShift = shiftTemplates.find((t) => t.key === user.shift_template);
  const isSelf = me && me.user.id === user.id;
  const protectedUser = user.is_shop_owner || isSelf;
  const done = (msg) => (r) => { toast.ok(msg); setModal(null); onChanged(r && r.data); };

  return (
    <Modal open onClose={onClose} title={user.name} subtitle={`${user.staff_no} · ${user.role.name}`} wide>
      <dl className="grid gap-4 sm:grid-cols-3">
        <KV label="Status"><Badge tone={STATUS_TONE[user.status]}>{user.status}</Badge></KV>
        <KV label="Email">{user.email}</KV>
        <KV label="Phone">{user.phone}</KV>
        <KV label="Locations">{user.locations.length ? user.locations.map((l) => l.name).join(', ') : user.role.location_scope === 'all' ? 'All locations' : 'None'}</KV>
        <KV label="Two-factor">{user.mfa_enabled ? 'On' : 'Off'}</KV>
        <KV label="Shift time">{userShift ? `${userShift.name} · ${userShift.start} – ${userShift.end}` : user.shift_template ? 'Removed shift' : 'Not set (chooses at the till)'}</KV>
        <KV label="POS PIN">{user.has_pin ? (user.pin_locked ? 'Locked' : 'Set') : 'Not set'}</KV>
        <KV label="Last sign-in">{timeAgo(user.last_login_at)}</KV>
        <KV label="Created">{dateTime(user.created_at)}</KV>
        {user.must_change_password && <KV label="Password"><Badge tone="gold">Must change on next sign-in</Badge></KV>}
      </dl>

      {!protectedUser && (
        <div className="mt-6 flex flex-wrap gap-2 border-t border-gray-100 pt-4">
          {canManage && <Button size="sm" variant="outline" onClick={() => setModal('edit')}><Icon name="edit" className="h-4 w-4" /> Edit details</Button>}
          {canRole && <Button size="sm" variant="outline" onClick={() => setModal('role')}>Change role</Button>}
          {canManage && <Button size="sm" variant="outline" onClick={() => setModal('locations')}>Locations</Button>}
          {canTransfer && <Button size="sm" variant="outline" onClick={() => setModal('transfer')}><Icon name="transfers" className="h-4 w-4" /> Transfer to another branch</Button>}
          {canManage && shiftTemplates.length > 0 && <Button size="sm" variant="outline" onClick={() => { setShiftTpl(user.shift_template || ''); setModal('shift'); }}><Icon name="clock" className="h-4 w-4" /> Shift time</Button>}
          {canManage && <Button size="sm" variant="outline" onClick={() => setModal('pin')}>Reset PIN</Button>}
          {canManage && user.mfa_enabled && <Button size="sm" variant="outline" onClick={() => setModal('mfa')}>Reset two-factor</Button>}
          {canManage && user.status === 'active' && <Button size="sm" variant="danger" onClick={() => setModal('suspend')}>Suspend</Button>}
          {canManage && user.status === 'suspended' && <Button size="sm" onClick={() => setModal('activate')}>Re-activate</Button>}
        </div>
      )}
      {protectedUser && <p className="mt-6 text-sm text-gray-500">{user.is_shop_owner ? 'The shop owner account is managed from Settings → Security.' : 'Manage your own account from Settings → Security.'}</p>}

      <h3 className="mt-6 text-sm font-bold text-gray-900">Transfer history</h3>
      {history.data && history.data.length === 0 && <p className="text-sm text-gray-500">Never transferred.</p>}
      <ul className="mt-2 space-y-1 text-sm">
        {history.data && history.data.map((h) => (
          <li key={h.id} className="text-gray-700">{dateTime(h.created_at)} — {h.from || '—'} → <b>{h.to}</b> by {h.by}{h.reason ? ` (${h.reason})` : ''}</li>
        ))}
      </ul>

      <FormModal open={modal === 'edit'} onClose={() => setModal(null)} title="Edit details"
        onSubmit={async () => done('Saved')(await api.patch(`/v1/users/${user.id}`, { name: edit.name, email: edit.email || null, phone: edit.phone || null }))}>
        {(e) => (
          <>
            <Input label="Name" value={edit.name} onChange={(ev) => setEdit({ ...edit, name: ev.target.value })} error={e.name} required />
            <Input label="Email" type="email" value={edit.email} onChange={(ev) => setEdit({ ...edit, email: ev.target.value })} error={e.email} />
            <Input label="Phone" value={edit.phone} onChange={(ev) => setEdit({ ...edit, phone: ev.target.value })} error={e.phone} />
          </>
        )}
      </FormModal>

      <FormModal open={modal === 'shift'} onClose={() => setModal(null)} title="Shift time" subtitle="When they open a shift the till counts down to the closing time and signs them out at zero."
        onSubmit={async () => done('Shift time saved')(await api.patch(`/v1/users/${user.id}`, { shift_template: shiftTpl || null }))}>
        {(e) => (
          <Select label="Shift" value={shiftTpl} onChange={(ev) => setShiftTpl(ev.target.value)} error={e.shift_template}>
            <option value="">Not set — they choose at the till</option>
            {shiftTemplates.map((t) => <option key={t.key} value={t.key}>{t.name} · {t.start} – {t.end}</option>)}
          </Select>
        )}
      </FormModal>

      <FormModal open={modal === 'role'} onClose={() => setModal(null)} title="Change role" subtitle="Their POS sessions are signed out so the new permissions apply immediately."
        onSubmit={async () => done('Role changed')(await withStepUp(() => api.post(`/v1/users/${user.id}/role`, { role_id: Number(roleId) })))}>
        {(e) => <RoleSelect value={roleId} onChange={setRoleId} error={e.role_id} />}
      </FormModal>

      <FormModal open={modal === 'locations'} onClose={() => setModal(null)} title="Assigned locations"
        onSubmit={async () => done('Locations saved')(await api.put(`/v1/users/${user.id}/locations`, { location_ids: locIds, primary_location_id: locIds[0] || null }))}>
        {(e) => <LocationPicker value={locIds} onChange={setLocIds} error={e.location_ids} />}
      </FormModal>

      <FormModal open={modal === 'transfer'} onClose={() => setModal(null)} title="Transfer staff member" subtitle="Moves them to another branch. Sign-ins at the old tills end; history is kept."
        submitLabel="Transfer"
        onSubmit={async () => done('Staff member transferred')(await api.post(`/v1/users/${user.id}/transfer`, {
          to_location_id: Number(transfer.to_location_id), from_location_id: transfer.from_location_id ? Number(transfer.from_location_id) : null, reason: transfer.reason || null,
        }))}>
        {(e) => (
          <>
            <Select label="From" value={transfer.from_location_id} onChange={(ev) => setTransfer({ ...transfer, from_location_id: ev.target.value })} error={e.from_location_id}>
              <option value="">(not assigned)</option>
              {user.locations.map((l) => <option key={l.id} value={l.id}>{l.name}</option>)}
            </Select>
            <Select label="To" value={transfer.to_location_id} onChange={(ev) => setTransfer({ ...transfer, to_location_id: ev.target.value })} error={e.to_location_id} required>
              <option value="">Choose…</option>
              {locations.filter((l) => l.type === 'branch' || l.type === 'main_warehouse' || l.type === 'branch_warehouse').map((l) => <option key={l.id} value={l.id}>{locationLabel(l)}</option>)}
            </Select>
            <Input label="Reason" value={transfer.reason} onChange={(ev) => setTransfer({ ...transfer, reason: ev.target.value })} error={e.reason} />
          </>
        )}
      </FormModal>

      <FormModal open={modal === 'pin'} onClose={() => setModal(null)} title="Reset POS PIN" subtitle="Leave empty to clear the PIN; they will set one at the till."
        onSubmit={async () => { done('PIN reset')(await withStepUp(() => api.post(`/v1/users/${user.id}/reset-pin`, { pin: pin || null }))); setPin(''); }}>
        {(e) => <Input label="New PIN (optional)" inputMode="numeric" maxLength={6} value={pin} onChange={(ev) => setPin(ev.target.value)} error={e.pin} />}
      </FormModal>

      <ConfirmModal open={modal === 'mfa'} onClose={() => setModal(null)} title="Reset two-factor" danger confirmLabel="Reset"
        message="They will be asked to set up their authenticator app again at next sign-in."
        onConfirm={async () => done('Two-factor reset')(await withStepUp(() => api.post(`/v1/users/${user.id}/reset-mfa`, {})))} />
      <ConfirmModal open={modal === 'suspend'} onClose={() => setModal(null)} title={`Suspend ${user.name}?`} danger confirmLabel="Suspend" askReason
        message="They are signed out everywhere immediately and cannot sign in until re-activated."
        onConfirm={async (reason) => done('Suspended')(await withStepUp(() => api.post(`/v1/users/${user.id}/suspend`, { reason })))} />
      <ConfirmModal open={modal === 'activate'} onClose={() => setModal(null)} title={`Re-activate ${user.name}?`} confirmLabel="Re-activate"
        onConfirm={async () => done('Re-activated')(await api.post(`/v1/users/${user.id}/activate`, {}))} />
    </Modal>
  );
}

function Invitations({ reloadKey }) {
  const canManage = usePermission('user.manage');
  const inv = useApi(() => api.get('/v1/invitations'), [reloadKey]);
  const [link, setLink] = useState(null);
  return (
    <>
      {link && <Alert tone="green" className="mb-3">New link: <span className="break-all font-mono text-xs">{link}</span> <button className="ml-2 font-semibold underline" onClick={() => copyText(link)}>Copy</button></Alert>}
      <Table loading={inv.loading} error={inv.error} rows={inv.data} empty="No pending invitations."
        columns={[
          { key: 'name', label: 'Name', render: (i) => i.name || '—' },
          { key: 'contact', label: 'Email / phone', render: (i) => i.email || i.phone },
          { key: 'role', label: 'Role' },
          { key: 'expires_at', label: 'Expires', render: (i) => dateTime(i.expires_at) },
          { key: 'invited_by', label: 'Invited by' },
          { key: 'actions', label: '', align: 'right', render: (i) => canManage && (
            <div className="flex justify-end gap-2">
              <Button size="sm" variant="outline" onClick={async () => { try { const r = await api.post(`/v1/invitations/${i.id}/resend`, {}); setLink(r.data.invite_link); toast.ok('Invitation sent again'); inv.reload(); } catch (e) { toast.error(e.message); } }}>Resend</Button>
              <Button size="sm" variant="ghost" onClick={async () => { try { await api.del(`/v1/invitations/${i.id}`); toast.ok('Invitation revoked'); inv.reload(); } catch (e) { toast.error(e.message); } }}>Revoke</Button>
            </div>
          ) },
        ]} />
    </>
  );
}

const RESET_TONE = { pending: 'gold', approved: 'green', rejected: 'red', completed: 'gray', expired: 'gray', cancelled: 'gray' };

function PinResets({ onCount }) {
  const me = useAuth((s) => s.me);
  const [status, setStatus] = useState('open');
  const [refuse, setRefuse] = useState(null);
  const list = useApi(() => api.get('/v1/pin-resets', { status }).then((r) => { onCount(r.meta ? r.meta.pending : 0); return r; }), [status]);
  useLive(list.reload, 15000);
  const myId = me && me.user ? me.user.id : null;
  const approve = async (r) => {
    try { await api.post(`/v1/pin-resets/${r.id}/approve`, {}); toast.ok(`Approved. ${r.user_name} can now choose a new PIN at ${r.device_name || 'the till'}.`); list.reload(); } catch (e) { toast.error(e.message); }
  };
  const attempts = (me && me.settings && me.settings.pin_policy && me.settings.pin_policy.max_attempts) || 3;
  return (
    <>
      <p className="mb-3 text-sm text-gray-600">
        A cashier's PIN locks after {attempts} wrong tries. They ask for a reset on the till; you approve it here, then they choose their new PIN on that till.
      </p>
      <div className="mb-3 flex gap-2">
        <select className="h-10 rounded-lg border border-gray-300 bg-white px-3 text-sm" value={status} onChange={(e) => setStatus(e.target.value)}>
          <option value="open">Waiting / approved</option>
          <option value="completed">Completed</option>
          <option value="rejected">Refused</option>
          <option value="expired">Expired</option>
          <option value="all">All</option>
        </select>
      </div>
      <Table loading={list.loading && !list.data} error={list.error} rows={list.data} empty="No PIN reset requests."
        columns={[
          { key: 'user', label: 'Staff', render: (r) => (
            <div>
              <p className="font-semibold">{r.user_name}</p>
              <p className="text-xs text-gray-500">{r.staff_no}</p>
            </div>
          ) },
          { key: 'reason', label: 'Why', render: (r) => (r.reason === 'locked' ? <Badge tone="red">Locked — wrong PINs</Badge> : 'Forgot PIN') },
          { key: 'where', label: 'Till', render: (r) => [r.device_name, r.location_name].filter(Boolean).join(' · ') || '—' },
          { key: 'requested_at', label: 'Asked', render: (r) => timeAgo(r.requested_at) },
          { key: 'status', label: 'Status', render: (r) => (
            <div>
              <Badge tone={RESET_TONE[r.status]}>{r.status === 'rejected' ? 'refused' : r.status}</Badge>
              {r.decided_by_name && <p className="mt-0.5 text-xs text-gray-500">by {r.decided_by_name}{r.status === 'approved' && r.approved_until ? ` · until ${dateTime(r.approved_until)}` : ''}</p>}
            </div>
          ) },
          { key: 'actions', label: '', align: 'right', render: (r) => (
            (r.status === 'pending' || r.status === 'approved') && r.user_id !== myId && (
              <div className="flex justify-end gap-2">
                {r.status === 'pending' && <Button size="sm" onClick={() => approve(r)}>Approve</Button>}
                <Button size="sm" variant="ghost" onClick={() => setRefuse(r)}>Refuse</Button>
              </div>
            )
          ) },
        ]} />
      <ConfirmModal open={!!refuse} onClose={() => setRefuse(null)} title={refuse ? `Refuse ${refuse.user_name}'s PIN reset?` : ''} danger confirmLabel="Refuse" askReason
        message="Their PIN stays locked. The till shows them your reason."
        onConfirm={async (note) => {
          try { await api.post(`/v1/pin-resets/${refuse.id}/reject`, { note: note || null }); toast.ok('PIN reset refused'); setRefuse(null); list.reload(); } catch (e) { toast.error(e.message); }
        }} />
    </>
  );
}

export default function Users() {
  const me = useAuth((s) => s.me);
  const canManage = usePermission('user.manage');
  const roles = useLookup('roles');
  const locations = useLookup('locations');
  const [sp] = useSearchParams();
  const [tab, setTab] = useState(() => (sp.get('tab') === 'pin-resets' ? 'pin-resets' : 'staff'));
  const [resetCount, setResetCount] = useState(null);
  useEffect(() => { if (sp.get('tab') === 'pin-resets') setTab('pin-resets'); }, [sp]);
  const [q, setQ] = useState('');
  const [filters, setFilters] = useState({ status: '', role_id: '', location_id: sp.get('location_id') || '' });
  const [page, setPage] = useState(1);
  const [modal, setModal] = useState(null);
  const [selected, setSelected] = useState(null);
  const [created, setCreated] = useState(null);
  const [invKey, setInvKey] = useState(0);
  const dq = useDebounced(q);
  const params = useMemo(() => ({ q: dq || undefined, page, per_page: 25, ...Object.fromEntries(Object.entries(filters).filter(([, v]) => v)) }), [dq, page, filters]);
  const list = useApi(() => api.get('/v1/users', params), [params]);
  const usage = useAuth((s) => s.me && s.me.usage);

  return (
    <div>
      <PageHeader title="Staff" subtitle="People who can sign in to your shop and its tills"
        actions={canManage && (
          <>
            <Button variant="outline" onClick={() => setModal('invite')}>Invite by link</Button>
            <Button onClick={() => setModal('create')}><Icon name="plus" className="h-4 w-4" /> Add staff</Button>
          </>
        )} />
      {usage && usage.users && <p className="-mt-4 mb-4 text-sm text-gray-500">Plan usage: {usage.users.used} of {usage.users.max ?? '∞'} staff accounts</p>}
      {created && (
        <Alert tone="green" className="mb-4">
          <b>{created.user.name}</b> can now sign in with shop <b>{useAuth.getState().shopSlug}</b>, email/staff no. <b>{created.user.email || created.user.staff_no}</b> and the temporary password <b className="font-mono">{created.password}</b>.
          <button className="ml-2 font-semibold underline" onClick={() => copyText(`Shop: ${useAuth.getState().shopSlug}\nSign in: ${created.user.email || created.user.staff_no}\nTemporary password: ${created.password}`)}>Copy sign-in details</button>
        </Alert>
      )}
      <Tabs value={tab} onChange={setTab} tabs={[{ value: 'staff', label: 'Staff' }, { value: 'invitations', label: 'Pending invitations' }, ...(canManage ? [{ value: 'pin-resets', label: 'PIN resets', count: resetCount || null }] : [])]} />
      {tab === 'staff' && (
        <>
          <div className="mb-3 flex flex-wrap gap-2">
            <SearchBox value={q} onChange={(v) => { setQ(v); setPage(1); }} placeholder="Search name, staff no., email, phone" className="w-full sm:w-72" />
            <select className="h-10 rounded-lg border border-gray-300 bg-white px-3 text-sm" value={filters.role_id} onChange={(e) => { setFilters({ ...filters, role_id: e.target.value }); setPage(1); }}>
              <option value="">All roles</option>
              {roles.map((r) => <option key={r.id} value={r.id}>{r.name}</option>)}
            </select>
            <select className="h-10 rounded-lg border border-gray-300 bg-white px-3 text-sm" value={filters.location_id} onChange={(e) => { setFilters({ ...filters, location_id: e.target.value }); setPage(1); }}>
              <option value="">All locations</option>
              {locations.map((l) => <option key={l.id} value={l.id}>{l.name}</option>)}
            </select>
            <select className="h-10 rounded-lg border border-gray-300 bg-white px-3 text-sm" value={filters.status} onChange={(e) => { setFilters({ ...filters, status: e.target.value }); setPage(1); }}>
              <option value="">Any status</option>
              <option value="active">Active</option>
              <option value="suspended">Suspended</option>
              <option value="disabled">Disabled</option>
            </select>
          </div>
          <Table loading={list.loading} error={list.error} rows={list.data} onRowClick={setSelected} empty="No staff match these filters."
            columns={[
              { key: 'name', label: 'Name', render: (u) => (
                <div>
                  <p className="font-semibold">{u.name}</p>
                  <p className="text-xs text-gray-500">{u.staff_no}{u.email ? ` · ${u.email}` : ''}</p>
                </div>
              ) },
              { key: 'role', label: 'Role', render: (u) => u.role.name },
              { key: 'locations', label: 'Locations', render: (u) => (u.locations.length ? u.locations.map((l) => l.name).join(', ') : u.role.location_scope === 'all' ? 'All' : '—') },
              { key: 'shift', label: 'Shift time', render: (u) => { const t = ((me && me.settings && me.settings.shift_templates) || []).find((x) => x.key === u.shift_template); return t ? `${t.name} ${t.start}–${t.end}` : '—'; } },
              { key: 'status', label: 'Status', render: (u) => <Badge tone={STATUS_TONE[u.status]}>{u.status}</Badge> },
              { key: 'last_login_at', label: 'Last sign-in', render: (u) => timeAgo(u.last_login_at) },
            ]} />
          <Pager meta={list.meta} onPage={setPage} />
        </>
      )}
      {tab === 'invitations' && <Invitations reloadKey={invKey} />}
      {canManage && <div className={tab === 'pin-resets' ? '' : 'hidden'}><PinResets onCount={setResetCount} /></div>}

      <CreateUserModal open={modal === 'create'} onClose={() => setModal(null)}
        onDone={(user, password) => { setModal(null); setCreated({ user, password }); list.reload(); }} />
      <InviteModal open={modal === 'invite'} onClose={() => setModal(null)} onDone={() => setInvKey((k) => k + 1)} />
      {selected && (
        <UserDrawer key={selected.id} user={selected} onClose={() => setSelected(null)}
          onChanged={(u) => { if (u && u.id) setSelected(u); list.reload(); }} />
      )}
      <Card className="mt-6 p-4 text-sm text-gray-600">
        <b>Tip:</b> Cashiers sign in at the till with their staff number and PIN. If they forget it or it locks, they ask for a reset on the till and you approve it under <b>PIN resets</b>. Managers and owners use the back office with email and password (on a till: Ctrl+Shift+M, or tap the till name five times).
      </Card>
    </div>
  );
}
