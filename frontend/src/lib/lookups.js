// Small cached lookups used by many forms (locations, roles, categories).
// Call invalidate('locations') after creating or editing a branch/warehouse.
import { useEffect } from 'react';
import { create } from 'zustand';
import { api } from './api';

const SOURCES = {
  locations: () => api.get('/v1/locations', { active: 'all' }),
  roles: () => api.get('/v1/roles'),
  categories: () => api.get('/v1/categories'),
};

const useLookupStore = create((set, get) => ({
  data: {},
  loading: {},
  async load(name, force = false) {
    if (!force && (get().data[name] || get().loading[name])) return;
    set((s) => ({ loading: { ...s.loading, [name]: true } }));
    try {
      const r = await SOURCES[name]();
      set((s) => ({ data: { ...s.data, [name]: r.data }, loading: { ...s.loading, [name]: false } }));
    } catch {
      set((s) => ({ loading: { ...s.loading, [name]: false } }));
    }
  },
}));

export function useLookup(name) {
  const rows = useLookupStore((s) => s.data[name]);
  const load = useLookupStore((s) => s.load);
  useEffect(() => { load(name); }, [name, load]);
  return rows || [];
}

export function invalidate(name) {
  return useLookupStore.getState().load(name, true);
}

export const LOCATION_TYPES = {
  main_warehouse: 'Main warehouse',
  branch_warehouse: 'Branch warehouse',
  branch: 'Branch',
};

export const locationLabel = (l) => (l ? `${l.name} (${l.code})` : '—');
