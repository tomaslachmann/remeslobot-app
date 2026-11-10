import { useMemo } from 'react';
import { useServices } from '@/services/ServicesContext';
import { apiDrawerSource, type Drawer } from './drawerSource';
import { useDrawerRead, type DrawerRead } from './useDrawerRead';

/** Co obrazovky šuplíku ukazují: `drawer` je vstup do šuplíku, zbytek stav jeho čtení (`DrawerRead`). */
export type DrawerState = Omit<DrawerRead<Drawer>, 'data'> & { readonly drawer: Drawer | null };

const ENTRY = [] as const;

/**
 * Vstup do šuplíku firmy `companyId` z API (`useDrawerRead`): vstup i celý šuplík čtou tentýž
 * dotaz pod klíčem šuplíku. Na vstupu síťovou chybu nad daty řekne list sám, lišta je pod ním.
 */
export function useDrawer(companyId: string): DrawerState {
  const { api } = useServices();
  const source = useMemo(() => apiDrawerSource(api, companyId), [api, companyId]);
  const { data, loading, failure, retry } = useDrawerRead(companyId, ENTRY, source.entry);

  return useMemo(() => ({ drawer: data, loading, failure, retry }), [data, loading, failure, retry]);
}
