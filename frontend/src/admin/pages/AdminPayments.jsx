import { useMemo, useState } from 'react';
import { Link } from 'react-router-dom';
import { api } from '../../lib/api';
import { cedis, dateTime } from '../../lib/money';
import { Badge, PageHeader } from '../../components/ui';
import { Pager, SearchBox, Stat, Table, useApi, useDebounced } from '../../components/kit';

const TONE = { paid: 'green', initiated: 'gray', pending: 'gold', failed: 'red', cancelled: 'gray', refunded: 'blue' };

export default function AdminPayments() {
  const [q, setQ] = useState('');
  const [status, setStatus] = useState('');
  const [page, setPage] = useState(1);
  const dq = useDebounced(q);
  const params = useMemo(() => ({ q: dq || undefined, status: status || undefined, page, per_page: 25 }), [dq, status, page]);
  const list = useApi(() => api.get('/v1/admin/payments', params), [params]);
  const sum = list.meta && list.meta.summary;
  return (
    <div>
      <PageHeader title="Subscription payments" subtitle="Mobile Money and card payments from shops (Paystack / Hubtel)" />
      {sum && (
        <div className="mb-4 grid gap-4 sm:grid-cols-2">
          <Stat label="Paid (filtered)" value={cedis(sum.paid)} tone="gold" />
          <Stat label="Open / awaiting confirmation" value={cedis(sum.open)} />
        </div>
      )}
      <div className="mb-3 flex flex-wrap gap-2">
        <SearchBox value={q} onChange={(v) => { setQ(v); setPage(1); }} placeholder="Reference or shop" className="w-full sm:w-72" />
        <select className="h-10 rounded-lg border border-gray-300 bg-white px-3 text-sm" value={status} onChange={(e) => { setStatus(e.target.value); setPage(1); }}>
          <option value="">Any status</option>
          {Object.keys(TONE).map((s) => <option key={s} value={s}>{s}</option>)}
        </select>
      </div>
      <Table loading={list.loading} error={list.error} rows={list.data} empty="No payments."
        columns={[
          { key: 'created_at', label: 'Date', render: (p) => dateTime(p.created_at) },
          { key: 'reference', label: 'Reference', render: (p) => <span className="font-mono text-xs">{p.reference}</span> },
          { key: 'shop', label: 'Shop', render: (p) => <Link to={`/super-admin/shops/${p.shop_id}`} className="font-semibold text-brand-700 hover:underline">{p.shop}</Link> },
          { key: 'plan', label: 'Plan', render: (p) => `${p.plan || '—'} (${p.billing_cycle})` },
          { key: 'channel', label: 'Channel', render: (p) => `${p.gateway}${p.momo_network ? ` · ${p.momo_network}` : ''}` },
          { key: 'amount', label: 'Amount', align: 'right', render: (p) => cedis(p.amount) },
          { key: 'status', label: 'Status', render: (p) => <Badge tone={TONE[p.status]}>{p.status}</Badge> },
          { key: 'failure_reason', label: 'Note', render: (p) => p.failure_reason || (p.paid_at ? `paid ${dateTime(p.paid_at)}` : '—') },
        ]} />
      <Pager meta={list.meta} onPage={setPage} />
    </div>
  );
}
