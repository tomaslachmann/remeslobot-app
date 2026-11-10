import type { components } from '@remeslobot/contracts';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { useCallback, useMemo } from 'react';
import { answer } from '@/api/answer';
import { isRejection } from '@/api/rejection';
import { useOnline } from '@/connectivity/useOnline';
import { useReadFailure } from '@/connectivity/useReadFailure';
import { useServices } from '@/services/ServicesContext';
import { useSessionState } from '@/session/useSession';
import { drawerKey } from '../../source/drawerSource';

/** Hledání v šuplíku (CONTEXT: Hledání v šuplíku), jak ho vrací API (#848). */
export type DrawerSearch = components['schemas']['DrawerSearchResource'];

/** Jak často se aplikace ptá, jak je Bára s hledáním daleko. Odpověď přijde za 2 až 6 s. */
const ASK_AGAIN_MS = 1000;

/** Klíč hledání v cache; hledání vidí jen ten, kdo se ptal, proto nese i uživatele. */
function useSearchKey(companyId: string): (searchId: string) => readonly unknown[] {
  const session = useSessionState();
  const userId = session.status === 'signedIn' ? session.me.id : null;

  return useCallback((searchId) => [...drawerKey(userId, companyId), 'searches', searchId], [userId, companyId]);
}

/**
 * Uloží hledání, které server právě založil, ať ho obrazovka výsledku ukáže hned a nečeká na
 * první čtení.
 */
export function useKeepDrawerSearch(companyId: string): (search: DrawerSearch) => void {
  const client = useQueryClient();
  const key = useSearchKey(companyId);

  return useCallback((search) => client.setQueryData(key(search.id), search), [client, key]);
}

/**
 * Co obrazovka výsledku ukazuje. `search` je `null`, dokud nepřišla první odpověď; po neúspěchu
 * zůstává, co už přišlo. `failure` je věta, kterou má obrazovka říct, nebo `null`.
 */
export type DrawerSearchState = {
  readonly search: DrawerSearch | null;
  readonly loading: boolean;
  readonly failure: string | null;
  readonly retry: () => void;
};

/**
 * Hledání `searchId` firmy `companyId`. Průběh se čte opakovaným `GET` (rozhodnutí manažera
 * v #848, stream nepřibyl): dokud Bára hledá, aplikace se ptá znovu, a jakmile hledání skončí,
 * přestane. Bez signálu se neptá a nic nečeká ve frontě (ADR 0043); po připojení se dotaz načte
 * znovu sám. Síťovou chybu nad tím, co už je vidět, řekne lišta (`useReadFailure`). Chybu v kódu
 * (ne odmítnutí z API) dotaz vyhodí při renderu, ať ji chytí error boundary.
 */
export function useDrawerSearch(companyId: string, searchId: string): DrawerSearchState {
  const { api } = useServices();
  const online = useOnline();
  const key = useSearchKey(companyId);
  const query = useQuery({
    queryKey: key(searchId),
    queryFn: () => answer(api.GET('/companies/{company}/drawer/searches/{search}', { params: { path: { company: companyId, search: searchId } } })),
    refetchInterval: ({ state }) => (online && state.data?.state === 'searching' ? ASK_AGAIN_MS : false),
    throwOnError: (error) => !isRejection(error),
  });
  const failure = useReadFailure(query);
  const { refetch } = query;

  return useMemo(
    () => ({ search: query.data ?? null, loading: query.isFetching, failure: isRejection(failure) ? failure.message : null, retry: () => void refetch() }),
    [failure, query.data, query.isFetching, refetch],
  );
}
