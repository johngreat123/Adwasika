// Manager override (maker–checker). The server refused an action with OVERRIDE_REQUIRED and
// told us { action, params }. A DIFFERENT person (manager/owner) types their staff number and
// PIN on this till; the server returns a single-use token bound to exactly that action and
// params, which the caller sends back as X-Override-Token.
import { useEffect, useRef, useState } from 'react';
import { api, ApiError } from '../lib/api';
import { Modal } from './kit';
import { Alert, Button, Input } from './ui';

const LABEL = {
  'pos.discount': 'a discount above your limit',
  'pos.price_override': 'a price change',
  'pos.credit_limit': 'a sale above the customer’s credit limit',
  'sale.refund': 'this refund',
  'sale.void': 'voiding this sale',
  'shift.payout': 'a cash payout',
  'pos.no_sale': 'opening the drawer (no sale)',
};

export function overrideFromError(e) {
  if (e instanceof ApiError && e.code === 'OVERRIDE_REQUIRED' && e.data && e.data.action) {
    return { action: e.data.action, params: e.data.params || {}, needs: e.data.needs || [e.data.action], message: e.message };
  }
  return null;
}

/** request: { action, params, needs, message } | null. onApproved(token) / onClose(). */
export default function ManagerOverride({ request, onApproved, onClose }) {
  const [staffNo, setStaffNo] = useState('');
  const [pin, setPin] = useState('');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState(null);
  const ref = useRef(null);

  useEffect(() => {
    if (request) { setStaffNo(''); setPin(''); setError(null); setTimeout(() => ref.current && ref.current.focus(), 50); }
  }, [request]);

  async function submit(e) {
    e.preventDefault();
    setBusy(true);
    setError(null);
    try {
      const r = await api.post('/v1/auth/override', { staff_no: staffNo.trim().toUpperCase(), pin, action: request.action, params: request.params }, { idem: false });
      onApproved(r.data.override_token);
    } catch (err) {
      setError(err.message);
      setPin('');
    } finally {
      setBusy(false);
    }
  }

  const what = (request && (request.needs || [request.action]).map((n) => LABEL[n] || n).join(', ')) || '';
  return (
    <Modal open={Boolean(request)} title="Manager approval needed" subtitle={`A manager must approve ${what}.`} onClose={onClose}>
      <form onSubmit={submit} className="space-y-4">
        {error && <Alert>{error}</Alert>}
        <Input ref={ref} label="Manager staff number" placeholder="e.g. MEL-S002" value={staffNo} onChange={(e) => setStaffNo(e.target.value)} autoComplete="off" required />
        <Input label="Manager PIN" type="password" inputMode="numeric" pattern="[0-9]*" maxLength={8} value={pin} onChange={(e) => setPin(e.target.value.replace(/\D/g, ''))} autoComplete="off" required />
        <p className="text-xs text-gray-500">The approval works once, for this action only, and is recorded with the manager’s name.</p>
        <div className="flex justify-end gap-2">
          <Button type="button" variant="outline" onClick={onClose}>Cancel</Button>
          <Button type="submit" loading={busy} disabled={!staffNo || pin.length < 4}>Approve</Button>
        </div>
      </form>
    </Modal>
  );
}
