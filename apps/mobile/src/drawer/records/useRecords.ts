import { useInfiniteQuery } from '@tanstack/react-query';
import { useMemo, useState } from 'react';
import { isRejection } from '@/api/rejection';
import { useReadFailure } from '@/connectivity/useReadFailure';
import { useServices } from '@/services/ServicesContext';
import { useSessionState } from '@/session/useSession';
import { apiRecordSource, recordsKey, type RecordFilters, type RecordRow } from './recordSource';

/**
 * Co přihrádka ukazuje z výpisu záznamů. `rows` je `null`, dokud nepřišla první odpověď; po
 * neúspěchu zůstává, co už přišlo. `failure` je věta, kterou má obrazovka říct, nebo `null`;
 * neúspěch další stránky do ní nepatří, ten se říká u konce seznamu (`moreFailed`).
 */
export type RecordsState = {
  /** Řádky všech načtených stránek v pořadí ze serveru (od nejnovějšího); aplikace je neřadí. */
  readonly rows: readonly RecordRow[] | null;
  /** Běží jakékoli čtení: první, obnovení i další stránka. */
  readonly loading: boolean;
  readonly failure: string | null;
  /** Načte znovu, co už je vidět (po neúspěchu prvního čtení nebo obnovení). */
  readonly retry: () => void;
  /** Server má další stránku. */
  readonly hasMore: boolean;
  /** Poslední pokus o další stránku spadl; načtené řádky zůstávají a `loadMore` ji zkusí znovu. */
  readonly moreFailed: boolean;
  /** Načte další stránku; po neúspěchu tutéž, načtené stránky znovu nečte. */
  readonly loadMore: () => void;
};

/**
 * Výpis záznamů druhu `kind` firmy `companyId` po stránkách v cache TanStack Query; `filters` jsou
 * součást klíče a porovnávají se obsahem. Bez signálu se chová jako šuplík
 * (`useDrawer`, ADR 0043): poslední data zůstanou a síťovou chybu nad nimi řekne lišta. Chybu
 * v kódu (ne odmítnutí z API) dotaz vyhodí při renderu, ať ji chytí error boundary.
 */
export function useRecords(companyId: string, kind: string, filters: RecordFilters): RecordsState {
  const { api } = useServices();
  const session = useSessionState();
  const userId = session.status === 'signedIn' ? session.me.id : null;
  const query = useInfiniteQuery({
    queryKey: recordsKey(userId, companyId, kind, filters),
    initialPageParam: null as string | null,
    queryFn: ({ pageParam }) => apiRecordSource(api, companyId, kind, filters).page(pageParam),
    getNextPageParam: (page) => page.next_cursor,
    throwOnError: (error) => !isRejection(error),
  });
  const shown = useReadFailure(query);
  const failure = isRejection(shown) ? shown.message : null;
  // Neúspěch další stránky se říká u konce seznamu, ne nad ním; bez signálu ho stejně jako jiné čtení řekne lišta.
  // Odkud chyba je, si hook pamatuje podle jejího času: běžné obnovení (návrat z pozadí, návrat do
  // pohledu) směr čtení v dotazu smaže, ale chybu nad daty nechá, dokud ji nenahradí nový výsledek,
  // a stará chyba další stránky by se během něj ukázala nahoře jako nová. Po návratu do pohledu ji
  // hook pozná v prvním renderu, kdy dotaz směr ještě nese.
  const [moreFailedAt, setMoreFailedAt] = useState(0);
  if (query.isFetchNextPageError && query.errorUpdatedAt !== moreFailedAt) setMoreFailedAt(query.errorUpdatedAt);
  const moreFailed = failure !== null && (query.isFetchNextPageError || query.errorUpdatedAt === moreFailedAt);
  const { refetch, fetchNextPage } = query;
  const rows = useMemo(() => query.data?.pages.flatMap((page) => page.items) ?? null, [query.data]);

  return useMemo(
    () => ({
      rows,
      loading: query.isFetching,
      failure: moreFailed ? null : failure,
      retry: () => void refetch(),
      hasMore: query.hasNextPage,
      moreFailed,
      // Ťuknutí během načítání další stránku nepošle podruhé: výchozí `cancelRefetch` by běžící čtení zrušil a poslal nové.
      loadMore: () => void fetchNextPage({ cancelRefetch: false }),
    }),
    [failure, fetchNextPage, moreFailed, query.hasNextPage, query.isFetching, refetch, rows],
  );
}
