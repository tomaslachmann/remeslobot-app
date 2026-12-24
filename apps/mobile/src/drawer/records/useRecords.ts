import { useInfiniteQuery, type QueryKey } from '@tanstack/react-query';
import { useMemo, useState } from 'react';
import { throwUnlessRejection } from '@/query/throwUnlessRejection';
import { useServices } from '@/services/ServicesContext';
import { isFinalRejection, useDrawerKey, useFailureMessage } from '../source/useDrawerRead';
import { apiRecordSource, recordsKeyTail, type RecordFilters, type RecordRow } from './recordSource';

/**
 * Co přihrádka ukazuje z výpisu záznamů. `rows` je `null`, dokud nepřišla první odpověď; po
 * neúspěchu zůstává, co už přišlo. `failure` je věta, kterou má obrazovka říct, nebo `null`;
 * neúspěch další stránky do ní nepatří, ten se říká u konce seznamu (`moreFailed`).
 */
export type RecordsState<Row = RecordRow> = {
  /** Řádky všech načtených stránek v pořadí ze serveru (od nejnovějšího); aplikace je neřadí. */
  readonly rows: readonly Row[] | null;
  /** Kolik záznamů dotazu odpovídá celkem, i těch na nenačtených stránkách; `null`, dokud nepřišla první odpověď. */
  readonly count: number | null;
  /** Běží jakékoli čtení: první, obnovení i další stránka. */
  readonly loading: boolean;
  /** Čte se znovu po neúspěchu a nic načteného není: oddíl detailu zůstává a říká, že se načítá. */
  readonly retrying?: boolean | undefined;
  readonly failure: string | null;
  /** Načte znovu, co už je vidět (po neúspěchu prvního čtení nebo obnovení). */
  readonly retry: () => void;
  /** Může `retry` neúspěch spravit ({@link isFinalRejection})? Chybí-li, platí ano. */
  readonly retryable?: boolean | undefined;
  /** Server má další stránku. */
  readonly hasMore: boolean;
  /** Poslední pokus o další stránku spadl; načtené řádky zůstávají a `loadMore` ji zkusí znovu. */
  readonly moreFailed: boolean;
  /** Načte další stránku; po neúspěchu tutéž, načtené stránky znovu nečte. */
  readonly loadMore: () => void;
};

/** Výpis, který ještě nic neřekl (první čtení běží), a výpis bez řádků: oddíl detailu z něj nic nekreslí, ani nadpis. */
export const hasNothingToShow = ({ rows, failure, retrying }: RecordsState) => (rows === null ? failure === null && retrying !== true : rows.length === 0);

/** Výpis záznamů druhu `kind` firmy `companyId` po stránkách; `filters` jsou součást klíče a porovnávají se obsahem. */
export function useRecords(companyId: string, kind: string, filters: RecordFilters): RecordsState {
  const { api } = useServices();

  return usePagedRows(companyId, recordsKeyTail(kind, filters), (cursor) => apiRecordSource(api, companyId, kind, filters).page(cursor));
}

/** Stránka řádků, jak ji vrací výpis ze šuplíku: řádky, počet všech a kurzor další stránky (`null` = poslední). */
export type Page<Row> = { readonly items: readonly Row[]; readonly count: number; readonly next_cursor: string | null };

/**
 * Výpis řádků firmy `companyId` po stránkách v cache TanStack Query pod klíčem `tail` (záznamy druhu,
 * dny); `page` načte stránku podle kurzoru, `null` je první. Bez signálu se chová jako šuplík
 * (`useDrawer`, ADR 0043): poslední data zůstanou a síťovou chybu nad nimi řekne lišta. Chybu
 * v kódu (ne odmítnutí z API) dotaz vyhodí při renderu, ať ji chytí error boundary.
 */
export function usePagedRows<Row>(companyId: string, tail: QueryKey, page: (cursor: string | null) => Promise<Page<Row>>): RecordsState<Row> {
  const query = useInfiniteQuery({
    queryKey: useDrawerKey(companyId, tail),
    initialPageParam: null as string | null,
    queryFn: ({ pageParam }) => page(pageParam),
    getNextPageParam: (page) => page.next_cursor,
    throwOnError: throwUnlessRejection,
  });
  const failure = useFailureMessage(query);
  // Neúspěch další stránky se říká u konce seznamu, ne nad ním; bez signálu ho stejně jako jiné čtení řekne lišta.
  // Odkud chyba je, si hook pamatuje podle jejího času: běžné obnovení (návrat z pozadí, návrat do
  // pohledu) směr čtení v dotazu smaže, ale chybu nad daty nechá, dokud ji nenahradí nový výsledek,
  // a stará chyba další stránky by se během něj ukázala nahoře jako nová. Po návratu do pohledu ji
  // hook pozná v prvním renderu, kdy dotaz směr ještě nese.
  const [moreFailedAt, setMoreFailedAt] = useState(0);
  if (query.isFetchNextPageError && query.errorUpdatedAt !== moreFailedAt) setMoreFailedAt(query.errorUpdatedAt);
  const moreFailed = failure !== null && (query.isFetchNextPageError || query.errorUpdatedAt === moreFailedAt);
  const { refetch, fetchNextPage } = query;
  const rows = useMemo(() => query.data?.pages.flatMap(({ items }) => items) ?? null, [query.data]);

  const count = query.data?.pages[0]?.count ?? null;
  // Opakování bez dat dotazu chybu smaže (stav je zase „pending“), čas poslední chyby ale zůstane; bez signálu čtení čeká.
  const retrying = query.isPending && query.errorUpdatedAt > 0;

  return useMemo(
    () => ({
      rows,
      count,
      loading: query.isFetching || retrying,
      retrying,
      failure: moreFailed ? null : failure,
      retry: () => void refetch(),
      retryable: !isFinalRejection(query.error),
      hasMore: query.hasNextPage,
      moreFailed,
      // Ťuknutí během načítání další stránku nepošle podruhé: výchozí `cancelRefetch` by běžící čtení zrušil a poslal nové.
      loadMore: () => void fetchNextPage({ cancelRefetch: false }),
    }),
    [count, failure, fetchNextPage, moreFailed, query.error, query.hasNextPage, query.isFetching, refetch, retrying, rows],
  );
}
