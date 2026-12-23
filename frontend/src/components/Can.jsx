import { usePermission } from '../stores/auth';

/** <Can perm="cost.view">…</Can> — hides UI the user cannot use. The server still enforces it. */
export default function Can({ perm, children, fallback = null }) {
  return usePermission(perm) ? children : fallback;
}
