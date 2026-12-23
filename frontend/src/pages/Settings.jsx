import { Link } from 'react-router-dom';
import { Card, PageHeader } from '../components/ui';
import Icon from '../components/Icon';
import Can from '../components/Can';

function Tile({ to, icon, title, text }) {
  return (
    <Link to={to}>
      <Card className="flex h-full items-start gap-3 p-5 transition hover:ring-2 hover:ring-brand-200">
        <span className="grid h-10 w-10 place-items-center rounded-lg bg-brand-50 text-brand"><Icon name={icon} /></span>
        <div><p className="font-semibold text-gray-900">{title}</p><p className="text-sm text-gray-500">{text}</p></div>
      </Card>
    </Link>
  );
}

export default function Settings() {
  return (
    <div>
      <PageHeader title="Settings" />
      <div className="grid gap-4 md:grid-cols-2 xl:grid-cols-3">
        <Can perm="settings.view|settings.manage">
          <Tile to="/settings/shop" icon="building" title="Shop, receipts & tax" text="Business details, receipt text, loyalty, SMS, till rules and VAT/NHIL/GETFund." />
        </Can>
        <Can perm="data.export">
          <Tile to="/settings/shop?tab=export" icon="list" title="Data export" text="Download all your shop data as CSV files." />
        </Can>
        <Can perm="apikey.manage">
          <Tile to="/settings/shop?tab=api" icon="key" title="API keys & Power BI" text="Read-only keys for Power BI, Excel Power Query and other apps." />
        </Can>
        <Tile to="/settings/security" icon="shield" title="Security & sign-ins" text="Your devices, two-step verification, password, sign out everywhere." />
        <Can perm="device.manage">
          <Tile to="/settings/devices" icon="device" title="Tills & devices" text="Registered POS tills and browsers that have signed in." />
        </Can>
      </div>
    </div>
  );
}
