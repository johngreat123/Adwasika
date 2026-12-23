import { Link } from 'react-router-dom';

export default function NotFound() {
  return (
    <div className="mt-16 text-center">
      <p className="text-6xl font-extrabold text-brand">404</p>
      <p className="mt-2 text-gray-600">This page does not exist.</p>
      <Link to="/dashboard" className="mt-4 inline-block font-semibold text-brand hover:underline">Go to the dashboard</Link>
    </div>
  );
}
