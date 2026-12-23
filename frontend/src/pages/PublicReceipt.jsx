// Public, no-login pages:
//   /r/:token  — the customer's digital receipt (link from SMS / the QR on the paper receipt)
//   /verify    — anyone can check that a paper receipt is genuine (shop + receipt no. + verify code)
import { useEffect, useState } from 'react';
import { useParams, useSearchParams, Link } from 'react-router-dom';
import { api } from '../lib/api';
import Receipt, { printReceipt } from '../components/Receipt';
import { Button, Input, Card, Alert, Spinner } from '../components/ui';
import { cedis, dateTime } from '../lib/money';

function Shell({ children }) {
  return (
    <div className="min-h-screen bg-gray-50 px-4 py-8">
      <div className="mx-auto max-w-md">
        <div className="mb-6 flex items-center justify-center gap-2 print:hidden">
          <div className="grid h-9 w-9 place-items-center rounded-lg bg-brand font-bold text-white">P</div>
          <span className="text-lg font-bold text-gray-900">Receipt check</span>
        </div>
        {children}
      </div>
    </div>
  );
}

export default function PublicReceipt() {
  const { token } = useParams();
  return token ? <ReceiptView token={token} /> : <VerifyForm />;
}

function ReceiptView({ token }) {
  const [state, setState] = useState({ loading: true, data: null, error: null });
  useEffect(() => {
    let live = true;
    api.anon('GET', `/v1/public/receipts/${encodeURIComponent(token)}`)
      .then((r) => { if (live) setState({ loading: false, data: r.data, error: null }); })
      .catch((e) => { if (live) setState({ loading: false, data: null, error: e.status === 404 || e.status === 410 ? 'This receipt link has expired or does not exist.' : (e.message || 'Could not load the receipt.') }); });
    return () => { live = false; };
  }, [token]);

  return (
    <Shell>
      {state.loading && <div className="grid place-items-center p-10 text-brand"><Spinner className="h-7 w-7" /></div>}
      {state.error && (
        <Card className="p-6 text-center">
          <Alert>{state.error}</Alert>
          <p className="mt-4 text-sm text-gray-600">You can still check a paper receipt with its verify code.</p>
          <Link to="/verify" className="mt-2 inline-block font-semibold text-brand">Verify a receipt</Link>
        </Card>
      )}
      {state.data && (
        <>
          <Card className="overflow-hidden p-2"><Receipt data={state.data} /></Card>
          <div className="mt-4 flex justify-center gap-2 print:hidden">
            <Button onClick={() => printReceipt(state.data)}>Print / save PDF</Button>
            <Link to={`/verify?shop=${encodeURIComponent(state.data.shop.slug)}&no=${encodeURIComponent(state.data.sale.sale_no)}&code=${encodeURIComponent(state.data.verify_code || '')}`}>
              <Button variant="outline">Verify</Button>
            </Link>
          </div>
        </>
      )}
    </Shell>
  );
}

function VerifyForm() {
  const [sp] = useSearchParams();
  const [f, setF] = useState({ shop: sp.get('shop') || '', no: sp.get('no') || '', code: sp.get('code') || '' });
  const [busy, setBusy] = useState(false);
  const [result, setResult] = useState(null);
  const [error, setError] = useState(null);

  const check = async (e) => {
    if (e) e.preventDefault();
    if (!f.shop.trim() || !f.no.trim()) { setError('Enter the shop ID and the receipt number.'); return; }
    setBusy(true); setError(null); setResult(null);
    try {
      const r = await api.anon('GET', `/v1/public/verify/${encodeURIComponent(f.shop.trim().toLowerCase())}/${encodeURIComponent(f.no.trim().toUpperCase())}`,
        undefined, { params: f.code.trim() ? { code: f.code.trim().toUpperCase() } : undefined });
      if (r.data && r.data.reason === 'not_found') setError('No receipt with that number was found for this shop.'); else setResult(r.data);
    } catch (err) {
      setError(err.status === 404 ? 'No receipt with that number was found for this shop.' : err.status === 429 ? 'Too many checks. Wait a minute and try again.' : (err.message || 'Could not check the receipt.'));
    } finally {
      setBusy(false);
    }
  };

  useEffect(() => { if (sp.get('shop') && sp.get('no')) check(); }, []); // eslint-disable-line react-hooks/exhaustive-deps

  const set = (k) => (e) => setF((x) => ({ ...x, [k]: e.target.value }));
  return (
    <Shell>
      <Card className="p-6">
        <h1 className="text-xl font-bold text-gray-900">Verify a receipt</h1>
        <p className="mt-1 text-sm text-gray-600">Type the details printed on the receipt. The verify code is at the bottom.</p>
        <form onSubmit={check} className="mt-5 space-y-4">
          <Input label="Shop ID" placeholder="e.g. melcom-demo" value={f.shop} onChange={set('shop')} autoCapitalize="none" />
          <Input label="Receipt number" placeholder="e.g. ACC-20261222-0001" value={f.no} onChange={set('no')} />
          <Input label="Verify code (optional)" placeholder="e.g. 7K3Q-92XD" value={f.code} onChange={set('code')} hint="Without the code we can only confirm the receipt number exists." />
          {error && <Alert>{error}</Alert>}
          <Button type="submit" loading={busy} className="w-full">Check receipt</Button>
        </form>
      </Card>
      {result && (
        <Card className={`mt-4 p-5 ${result.valid ? 'border-brand' : 'border-red-400'}`}>
          <p className={`text-lg font-bold ${result.valid ? 'text-brand' : 'text-red-600'}`}>
            {result.valid ? 'Genuine receipt' : result.reason === 'code_required' ? 'Receipt number found' : 'Code does not match'}
          </p>
          <p className="mt-1 text-sm text-gray-600">
            {result.valid ? 'This receipt was issued by the shop below and has not been altered.'
              : result.reason === 'code_required' ? 'Add the verify code to confirm the amount has not been altered.'
                : 'The verify code does not match this receipt. The receipt may have been altered — ask the shop.'}
          </p>
          {result.valid && <dl className="mt-4 grid grid-cols-2 gap-y-2 text-sm">
            <dt className="text-gray-500">Shop</dt><dd className="text-right font-medium">{result.shop}</dd>
            {result.branch && <><dt className="text-gray-500">Branch</dt><dd className="text-right font-medium">{result.branch}</dd></>}
            <dt className="text-gray-500">Receipt</dt><dd className="text-right font-medium">{result.sale_no}</dd>
            {result.sale_type && result.sale_type !== 'sale' && <><dt className="text-gray-500">Type</dt><dd className="text-right font-medium uppercase">{result.sale_type}</dd></>}
            {result.total != null && <><dt className="text-gray-500">Total</dt><dd className="text-right font-bold">{cedis(result.total)}</dd></>}
            {result.created_at && <><dt className="text-gray-500">Date</dt><dd className="text-right font-medium">{dateTime(result.created_at)}</dd></>}
          </dl>}
        </Card>
      )}
    </Shell>
  );
}
