// Money is integer pesewas everywhere; format only for display.
const fmt = new Intl.NumberFormat('en-GH', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
const fmt0 = new Intl.NumberFormat('en-GH', { maximumFractionDigits: 0 });

export const cedis = (pesewas) => `₵${fmt.format((Number(pesewas) || 0) / 100)}`;
export const cedisShort = (pesewas) => `₵${fmt0.format(Math.round((Number(pesewas) || 0) / 100))}`;
export const qty = (q) => {
  const n = Number(q);
  return Number.isFinite(n) ? new Intl.NumberFormat('en-GH', { maximumFractionDigits: 3 }).format(n) : q;
};
export const number = (n) => new Intl.NumberFormat('en-GH').format(Number(n) || 0);
export const dateTime = (iso) => (iso ? new Date(iso).toLocaleString('en-GB', { dateStyle: 'medium', timeStyle: 'short' }) : '—');
export const timeAgo = (iso) => {
  if (!iso) return 'never';
  const s = Math.round((Date.now() - new Date(iso).getTime()) / 1000);
  if (s < 60) return 'just now';
  if (s < 3600) return `${Math.floor(s / 60)} min ago`;
  if (s < 86400) return `${Math.floor(s / 3600)} h ago`;
  return `${Math.floor(s / 86400)} d ago`;
};
