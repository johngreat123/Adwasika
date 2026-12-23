// Shop registration (public). Register → free trial (or pay first, if the platform turns
// trials off) → sign in → add branches, warehouses, products and staff within the plan limits.
import { useEffect, useState } from 'react';
import { Link } from 'react-router-dom';
import { api, ApiError } from '../lib/api';
import { cedis } from '../lib/money';
import { Alert, Button, Card, Input } from '../components/ui';
import { Checkbox, Select } from '../components/kit';

const REGIONS = ['Greater Accra', 'Ashanti', 'Western', 'Western North', 'Central', 'Eastern', 'Volta', 'Oti', 'Northern', 'Savannah', 'North East', 'Upper East', 'Upper West', 'Bono', 'Bono East', 'Ahafo'];
const slugify = (s) => s.toLowerCase().normalize('NFKD').replace(/[^\w\s-]/g, '').trim().replace(/[\s_]+/g, '-').replace(/-+/g, '-').slice(0, 50);
const limit = (n) => (n === null || n === undefined ? 'Unlimited' : n);

export default function Register() {
  const [plans, setPlans] = useState(null);
  const [types, setTypes] = useState([]);
  const [f, setF] = useState({ business_type: 'general', plan: 'starter', billing_cycle: 'monthly', region: 'Greater Accra', accept_terms: false });
  const [slugTouched, setSlugTouched] = useState(false);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState(null);
  const [errors, setErrors] = useState({});
  const [done, setDone] = useState(null);

  useEffect(() => {
    api.anon('GET', '/v1/public/plans').then((r) => {
      setPlans(r.data || []);
      if (r.data && r.data.length && !r.data.some((p) => p.code === 'starter')) setF((x) => ({ ...x, plan: r.data[0].code }));
    }).catch((e) => setError(e.message));
    api.anon('GET', '/v1/public/business-types').then((r) => setTypes(r.data || [])).catch(() => {});
  }, []);
  const type = types.find((t) => t.key === f.business_type);

  const set = (k) => (e) => {
    const v = e.target.type === 'checkbox' ? e.target.checked : e.target.value;
    setF((x) => ({ ...x, [k]: v, ...(k === 'shop_name' && !slugTouched ? { slug: slugify(v) } : {}) }));
  };

  async function submit(e) {
    e.preventDefault();
    setError(null); setErrors({});
    if (f.password !== f.password2) { setErrors({ password2: 'The passwords do not match.' }); return; }
    setBusy(true);
    try {
      const body = {
        shop_name: f.shop_name, slug: f.slug || null, owner_name: f.owner_name, email: f.email, phone: f.phone, password: f.password,
        plan: f.plan, billing_cycle: f.billing_cycle, city: f.city || null, region: f.region || null, branch_name: f.branch_name || null,
        tin: f.tin || null, business_type: f.business_type || 'general', accept_terms: Boolean(f.accept_terms),
      };
      const r = await api.anon('POST', '/v1/public/register', body);
      setDone({ ...r.data, message: r.message });
    } catch (err) {
      setError(err.message);
      if (err instanceof ApiError) setErrors(err.fieldErrors());
    } finally { setBusy(false); }
  }

  if (done) {
    const trial = done.subscription.status === 'trial';
    return (
      <Shell>
        <Card className="mx-auto max-w-lg p-8 text-center">
          <p className="text-2xl font-extrabold text-brand">Your shop is ready</p>
          <p className="mt-2 text-gray-600">{done.message}</p>
          <div className="mt-6 rounded-lg bg-gray-50 p-4 text-left text-sm">
            <p><span className="text-gray-500">Shop ID:</span> <b>{done.shop.slug}</b></p>
            <p><span className="text-gray-500">Your staff number:</span> <b>{done.staff_no}</b></p>
            <p><span className="text-gray-500">Plan:</span> <b>{done.subscription.plan}</b> — {trial ? `free trial until ${new Date(done.subscription.trial_ends_at).toLocaleDateString('en-GB')}` : 'pay after signing in to start selling'}</p>
          </div>
          <p className="mt-4 text-sm text-gray-600">Next: sign in, add your branches and warehouses, products and staff. Give each person only the permissions they need.</p>
          {done.shop.status === 'pending'
            ? <Alert tone="blue" className="mt-4 text-left">The platform team approves new shops. You will get an e-mail when you can sign in.</Alert>
            : <Link to={done.login_url}><Button size="lg" className="mt-6 w-full">Sign in to {done.shop.slug}</Button></Link>}
        </Card>
      </Shell>
    );
  }

  return (
    <Shell>
      <div className="mx-auto grid max-w-6xl gap-8 lg:grid-cols-5">
        <div className="lg:col-span-2">
          <h1 className="text-3xl font-extrabold text-gray-900">Register your shop</h1>
          <p className="mt-2 text-gray-600">Run your branches, warehouses and tills in one place. Tills sell for cash and MoMo — online or offline. Your warehouse handles customer credit.</p>
          <div className="mt-6 space-y-3">
            {!plans && !error && <p className="text-sm text-gray-500">Loading plans…</p>}
            {(plans || []).map((p) => (
              <button key={p.id} type="button" onClick={() => setF({ ...f, plan: p.code })}
                className={`w-full rounded-xl border-2 bg-white p-4 text-left transition ${f.plan === p.code ? 'border-brand shadow-card' : 'border-gray-200 hover:border-gray-300'}`}>
                <div className="flex items-baseline justify-between">
                  <span className="text-lg font-bold">{p.name}</span>
                  <span className="font-extrabold">{cedis(f.billing_cycle === 'annual' ? p.price_annual : p.price_monthly)}<span className="text-xs font-normal text-gray-500">/{f.billing_cycle === 'annual' ? 'year' : 'month'}</span></span>
                </div>
                <p className="text-sm text-gray-500">{p.description}</p>
                <p className="mt-1 text-xs text-gray-600">{limit(p.max_branches)} branches · {limit(p.max_warehouses)} warehouses · {limit(p.max_users)} users</p>
              </button>
            ))}
            <div className="flex gap-2">
              {[['monthly', 'Pay monthly'], ['annual', 'Pay yearly (2 months free)']].map(([k, l]) => (
                <button key={k} type="button" onClick={() => setF({ ...f, billing_cycle: k })} className={`flex-1 rounded-lg border px-3 py-2 text-sm font-semibold ${f.billing_cycle === k ? 'border-brand bg-brand-50 text-brand' : 'border-gray-300 bg-white'}`}>{l}</button>
              ))}
            </div>
            <p className="text-xs text-gray-500">You can change plan at any time from Settings → Subscription.</p>
          </div>
        </div>

        <Card className="p-6 lg:col-span-3">
          <form onSubmit={submit} className="space-y-4" noValidate>
            {error && <Alert>{error}</Alert>}
            <div className="grid gap-4 sm:grid-cols-2">
              <Input label="Shop name" value={f.shop_name || ''} onChange={set('shop_name')} error={errors.shop_name} placeholder="e.g. Adom Supermarket" required />
              <Input label="Shop ID (used to sign in)" value={f.slug || ''} onChange={(e) => { setSlugTouched(true); setF({ ...f, slug: slugify(e.target.value) }); }} error={errors.slug} hint="Letters, numbers and dashes" />
              <Input label="Your full name" value={f.owner_name || ''} onChange={set('owner_name')} error={errors.owner_name} required />
              <Input label="Phone" placeholder="024 000 0000" value={f.phone || ''} onChange={set('phone')} error={errors.phone} required />
              <Input label="Email" type="email" value={f.email || ''} onChange={set('email')} error={errors.email} required />
              <Input label="TIN (optional)" value={f.tin || ''} onChange={set('tin')} error={errors.tin} hint="Shown on receipts" />
              <Input label="First branch name" placeholder="e.g. Madina Branch" value={f.branch_name || ''} onChange={set('branch_name')} error={errors.branch_name} />
              <Input label="Town / city" value={f.city || ''} onChange={set('city')} error={errors.city} />
              <Select label="Region" value={f.region} onChange={set('region')} error={errors.region}>
                {REGIONS.map((r) => <option key={r}>{r}</option>)}
              </Select>
              <Select label="What do you sell?" value={f.business_type} onChange={set('business_type')} error={errors.business_type}
                hint={type ? `Starts you with: ${type.categories.join(', ')}${type.units.length ? ` · units: ${type.units.join(', ')}` : ''}` : 'Any products: you can add your own units and fields later'}>
                {(types.length ? types : [{ key: 'general', label: 'General store / supermarket' }]).map((t) => <option key={t.key} value={t.key}>{t.label}</option>)}
              </Select>
              <Input label="Password" type="password" autoComplete="new-password" value={f.password || ''} onChange={set('password')} error={errors.password} hint="At least 10 characters" required />
              <Input label="Confirm password" type="password" autoComplete="new-password" value={f.password2 || ''} onChange={set('password2')} error={errors.password2} required />
            </div>
            <Checkbox label="I accept the terms of service and the data protection policy" checked={f.accept_terms} onChange={set('accept_terms')} />
            {errors.accept_terms && <p className="text-sm text-red-600">{errors.accept_terms}</p>}
            <Button type="submit" size="lg" className="w-full" loading={busy}>Create my shop</Button>
            <p className="text-center text-sm text-gray-600">Already registered? <Link to="/login" className="font-semibold text-brand hover:underline">Sign in</Link></p>
          </form>
        </Card>
      </div>
    </Shell>
  );
}

function Shell({ children }) {
  return (
    <div className="min-h-screen bg-gray-50">
      <header className="bg-brand px-6 py-4 text-white">
        <Link to="/login" className="text-lg font-bold">SaaS POS Ghana</Link>
      </header>
      <main className="px-4 py-10">{children}</main>
    </div>
  );
}
