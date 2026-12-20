import { useQuery, type QueryKey } from '@tanstack/react-query';
import { useMemo } from 'react';
import { isRejection } from '@/api/rejection';
import { useReadFailure } from '@/connectivity/useReadFailure';
import { throwUnlessRejection } from '@/query/throwUnlessRejection';
import { useSessionState } from '@/session/useSession';
import { drawerKey } from './drawerSource';

/**
 * Co obrazovka šuplíku ví o jednom čtení. `data` je `null`, dokud nepřišla první odpověď; po
 * neúspěchu zůstává, co už přišlo. `failure` je věta, kterou má obrazovka říct, nebo `null`.
 */
export type DrawerRead<T> = {
  readonly data: T | null;
  readonly loading: boolean;
  readonly failure: string | null;
  readonly retry: () => void;
  /**
   * Může opakování čtení neúspěch spravit? Ne u odmítnutí, které se samo nezmění: záznam neexistuje nebo k němu uživatel
   * nemá přístup (404, `records_owner_only`). Chybí-li, platí ano.
   */
  readonly retryable?: boolean | undefined;
};

/** Odmítnutí, které opakování nespraví: záznam není (404) nebo k němu uživatel nesmí (`records_owner_only`). */
export const isFinalRejection = (error: unknown): boolean => isRejection(error) && (error.status === 404 || error.code === 'records_owner_only');

/**
 * Klíč čtení ze šuplíku firmy `companyId` v cache: klíč šuplíku přihlášeného uživatele a za ním
 * `tail`. Co zneplatní šuplík, zneplatní i všechno, co se z něj čte.
 */
export function useDrawerKey(companyId: string, tail: QueryKey): QueryKey {
  const session = useSessionState();

  return [...drawerKey(session.status === 'signedIn' ? session.me.id : null, companyId), ...tail];
}

/** Věta o neúspěchu čtení, nebo `null`; síťová chyba nad daty, která už jsou vidět, mlčí a řekne ji lišta (`useReadFailure`). */
export function useFailureMessage(query: Parameters<typeof useReadFailure>[0]): string | null {
  const failure = useReadFailure(query);

  return isRejection(failure) ? failure.message : null;
}

/** Volby jednoho čtení. */
export type DrawerReadOptions<T> = {
  /** Za kolik ms číst znovu podle toho, co už přišlo; `false`, když se znovu číst nemá (průběh hledání, #849). */
  readonly readAgainIn?: (data: T | undefined) => number | false;
};

/**
 * Jedno čtení ze šuplíku firmy `companyId` v cache TanStack Query pod klíčem šuplíku a `tail`.
 * Bez signálu se chová jako místnost (ADR 0043): poslední data zůstanou, síťová chyba nad nimi
 * mlčí a řekne ji lišta, po připojení se dotaz načte znovu sám. Bez dat chybu řekne obrazovka
 * a jde to zkusit znovu. S `readAgainIn` se čte opakovaně, dokud volající chce.
 */
export function useDrawerRead<T>(companyId: string, tail: QueryKey, read: () => Promise<T>, { readAgainIn }: DrawerReadOptions<T> = {}): DrawerRead<T> {
  const query = useQuery({
    queryKey: useDrawerKey(companyId, tail),
    queryFn: read,
    throwOnError: throwUnlessRejection,
    ...(readAgainIn === undefined ? {} : { refetchInterval: ({ state }: { state: { data: T | undefined } }) => readAgainIn(state.data) }),
  });
  const failure = useFailureMessage(query);
  const { refetch } = query;

  return useMemo(() => ({ data: query.data ?? null, loading: query.isFetching, failure, retry: () => void refetch(), retryable: !isFinalRejection(query.error) }), [failure, query.data, query.error, query.isFetching, refetch]);
}
