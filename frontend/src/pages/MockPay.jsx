// Built-in TEST payment page (gateway "mock"), used until Paystack keys are configured.
// It stands in for the gateway's hosted checkout: approve or decline, then go back to Billing.
import { useEffect, useState } from 'react';
import { useParams } from 'react-router-dom';
import { api } from '../lib/api';
import { cedis } from '../lib/money';
import { Alert, Badge, Button, Card } from '../components/ui';

export default function MockPay() {
  const { reference } = useParams();
  const [info, setInfo] = useState(null);
  const [error, setError] = useState(null);
  const [busy, setBusy] = useState(null);
  const [result, setResult] = useState(null);

  useEffect(() => {
    api.anon('GET', `/v1/public/mock-checkout/${encodeURIComponent(reference)}`).then((r) => setInfo(r.data)).catch((e) => setError(e.message));
  }, [reference]);

  async function pay(outcome) {
    setBusy(outcome); setError(null);
    try {
      const r = await api.anon('POST', `/v1/public/mock-checkout/${encodeURIComponent(reference)}`, { outcome });
      setResult({ status: r.data.status, message: r.message });
    } catch (e) { setError(e.message); } finally { setBusy(null); }
  }

  const back = () => window.location.assign(`/billing?ref=${encodeURIComponent(reference)}`);
  return (
    <div className="grid min-h-screen place-items-center bg-gray-100 p-4">
      <Card className="w-full max-w-md p-6">
        <div className="mb-4 flex items-center justify-between">
          <p className="text-lg font-bold">Secure checkout</p>
          <Badge tone="gold">TEST MODE</Badge>
        </div>
        {error && <Alert className="mb-4">{error}</Alert>}
        {!info && !error && <p className="text-sm text-gray-500">Loading…</p>}
        {info && (
          <>
            <p className="text-sm text-gray-500">{info.shop}</p>
            <p className="text-4xl font-extrabold">{cedis(info.amount)}</p>
            <p className="text-sm text-gray-600">{info.plan} plan · {info.billing_cycle} · ref {info.reference}</p>
            <p className="mt-4 rounded-lg bg-amber-50 p-3 text-xs text-amber-900">No real money moves on this page. Choose the outcome to test the subscription flow.</p>
            {result ? (
              <div className="mt-5 space-y-3">
                <Alert tone={result.status === 'paid' ? 'green' : 'red'}>{result.message}</Alert>
                <Button className="w-full" onClick={back}>Back to my shop</Button>
              </div>
            ) : info.status !== 'pending' && info.status !== 'initiated' ? (
              <div className="mt-5 space-y-3">
                <Alert tone="blue">This payment is already {info.status}.</Alert>
                <Button className="w-full" onClick={back}>Back to my shop</Button>
              </div>
            ) : (
              <div className="mt-5 grid grid-cols-2 gap-3">
                <Button variant="outline" loading={busy === 'fail'} disabled={Boolean(busy)} onClick={() => pay('fail')}>Decline</Button>
                <Button loading={busy === 'success'} disabled={Boolean(busy)} onClick={() => pay('success')}>Approve payment</Button>
              </div>
            )}
          </>
        )}
      </Card>
    </div>
  );
}
