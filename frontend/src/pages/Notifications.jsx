import { useEffect, useState } from 'react';
import { Link } from 'react-router-dom';
import { api } from '../lib/api';
import { timeAgo } from '../lib/money';
import { Alert, Button, Card, Empty, PageHeader, Spinner } from '../components/ui';

export default function Notifications() {
  const [rows, setRows] = useState(null);
  const [error, setError] = useState(null);
  const load = () => api.get('/v1/notifications', { per_page: 50 }).then((r) => setRows(r.data)).catch((e) => setError(e.message));
  useEffect(() => { load(); }, []);
  const readAll = async () => { await api.post('/v1/notifications/read-all', {}, { idem: false }); load(); };
  const open = async (n) => { if (!n.read) { await api.post(`/v1/notifications/${n.id}/read`, {}, { idem: false }); load(); } };
  return (
    <div>
      <PageHeader title="Notifications" actions={<Button variant="outline" onClick={readAll}>Mark all as read</Button>} />
      {error && <Alert>{error}</Alert>}
      {!rows && !error && <div className="grid h-40 place-items-center text-brand"><Spinner /></div>}
      {rows && rows.length === 0 && <Empty title="You're all caught up" />}
      {rows && rows.length > 0 && (
        <Card className="divide-y divide-gray-100">
          {rows.map((n) => (
            <div key={n.id} className={`flex items-start gap-3 p-4 ${n.read ? '' : 'bg-brand-50/40'}`} onClick={() => open(n)}>
              <span className={`mt-1.5 h-2 w-2 shrink-0 rounded-full ${n.read ? 'bg-transparent' : 'bg-brand'}`} />
              <div className="flex-1">
                <p className="font-semibold text-gray-900">{n.title}</p>
                {n.body && <p className="text-sm text-gray-600">{n.body}</p>}
                <p className="mt-1 text-xs text-gray-400">{timeAgo(n.created_at)}</p>
              </div>
              {n.link && <Link to={n.link} className="text-sm font-medium text-brand hover:underline">Open</Link>}
            </div>
          ))}
        </Card>
      )}
    </div>
  );
}
