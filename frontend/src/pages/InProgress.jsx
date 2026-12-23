import { Link } from 'react-router-dom';
import { Card } from '../components/ui';
import Icon from '../components/Icon';

/** Shown for modules whose screens are scheduled in a later build phase. */
export default function InProgress({ module, phase }) {
  return (
    <Card className="mx-auto mt-10 max-w-lg p-8 text-center">
      <span className="mx-auto grid h-14 w-14 place-items-center rounded-full bg-accent-50 text-accent-600"><Icon name="inventory" className="h-7 w-7" /></span>
      <h1 className="mt-4 text-xl font-bold text-gray-900">{module}</h1>
      <p className="mt-2 text-sm text-gray-600">This module is being built (phase {phase}). The database tables and access rules are already in place.</p>
      <Link to="/dashboard" className="mt-5 inline-block text-sm font-semibold text-brand hover:underline">← Back to dashboard</Link>
    </Card>
  );
}
