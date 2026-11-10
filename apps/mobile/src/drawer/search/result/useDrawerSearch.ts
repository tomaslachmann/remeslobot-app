import type { components } from '@remeslobot/contracts';
import { useQueryClient, type QueryKey } from '@tanstack/react-query';
import { useCallback, useMemo } from 'react';
import { answer } from '@/api/answer';
import { useOnline } from '@/connectivity/useOnline';
import { useServices } from '@/services/ServicesContext';
import { useDrawerKey, useDrawerRead, type DrawerRead } from '../../source/useDrawerRead';

/** Hledání v šuplíku (CONTEXT: Hledání v šuplíku), jak ho vrací API (#848). */
export type DrawerSearch = components['schemas']['DrawerSearchResource'];

/** Jak často se aplikace ptá, jak je Bára s hledáním daleko. Odpověď přijde za 2 až 6 s. */
const ASK_AGAIN_MS = 1000;

/** Pod čím jsou hledání v klíči šuplíku; hledání vidí jen ten, kdo se ptal, a klíč šuplíku nese uživatele. */
const SEARCHES = ['searches'] as const;

/**
 * Uloží hledání, které server právě vrátil (založené, zrušené), ať ho obrazovka výsledku ukáže
 * hned a nečeká na čtení. Ukládá se okamžitě, než volající otevře obrazovku; čtení, které už běží
 * a mohlo by uložené přepsat, zruší `useDrawerSearchKey` na straně zrušení hledání.
 */
export function useKeepDrawerSearch(companyId: string): (search: DrawerSearch) => void {
  const client = useQueryClient();
  const searches = useDrawerKey(companyId, SEARCHES);

  return useCallback((search) => client.setQueryData([...searches, search.id], search), [client, searches]);
}

/** Klíč čtení hledání `searchId` v cache; podle něj jde zrušit rozběhnuté čtení (`cancelQueries`). */
export function useDrawerSearchKey(companyId: string, searchId: string): QueryKey {
  return useDrawerKey(companyId, [...SEARCHES, searchId]);
}

/** Co obrazovka výsledku ukazuje: `search` je hledání, zbytek stav jeho čtení (`DrawerRead`). */
export type DrawerSearchState = Omit<DrawerRead<DrawerSearch>, 'data'> & { readonly search: DrawerSearch | null };

/**
 * Hledání `searchId` firmy `companyId`, čtené jako všechno ze šuplíku (`useDrawerRead`). Průběh
 * se čte opakovaným `GET` (rozhodnutí manažera v #848, stream nepřibyl): dokud Bára hledá,
 * aplikace se ptá znovu, a jakmile hledání skončí, přestane. Bez signálu se neptá a nic nečeká
 * ve frontě (ADR 0043); po připojení se dotaz načte znovu sám.
 */
export function useDrawerSearch(companyId: string, searchId: string): DrawerSearchState {
  const { api } = useServices();
  const online = useOnline();
  const { data, loading, failure, retry } = useDrawerRead(
    companyId,
    [...SEARCHES, searchId],
    () => answer(api.GET('/companies/{company}/drawer/searches/{search}', { params: { path: { company: companyId, search: searchId } } })),
    { readAgainIn: (search) => (online && search?.state === 'searching' ? ASK_AGAIN_MS : false) },
  );

  return useMemo(() => ({ search: data, loading, failure, retry }), [data, loading, failure, retry]);
}
