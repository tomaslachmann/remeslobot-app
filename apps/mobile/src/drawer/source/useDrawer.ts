import { useQuery } from '@tanstack/react-query';
import { useMemo } from 'react';
import { isRejection } from '@/api/rejection';
import { useReadFailure } from '@/connectivity/useReadFailure';
import { useServices } from '@/services/ServicesContext';
import { useSessionState } from '@/session/useSession';
import { apiDrawerSource, drawerKey, type Drawer } from './drawerSource';

/**
 * Co obrazovky šuplíku ukazují. `drawer` je `null`, dokud nepřišla první odpověď; po neúspěchu
 * zůstává, co už přišlo. `failure` je věta, kterou má obrazovka říct, nebo `null`.
 */
export type DrawerState = {
  readonly drawer: Drawer | null;
  readonly loading: boolean;
  readonly failure: string | null;
  readonly retry: () => void;
};

/**
 * Vstup do šuplíku firmy `companyId` z API v cache TanStack Query: vstup i celý šuplík čtou tentýž
 * dotaz. Bez signálu se chová jako místnost (ADR 0043): poslední data zůstanou, síťová chyba nad
 * nimi mlčí a řekne ji lišta (na vstupu list sám, lišta je pod ním), po připojení se dotaz načte znovu sám. Bez dat chybu řekne obrazovka
 * a jde to zkusit znovu. Chybu v kódu (ne odmítnutí z API) dotaz vyhodí při renderu, ať ji chytí
 * error boundary.
 */
export function useDrawer(companyId: string): DrawerState {
  const { api } = useServices();
  const session = useSessionState();
  const userId = session.status === 'signedIn' ? session.me.id : null;
  const source = useMemo(() => apiDrawerSource(api, companyId), [api, companyId]);
  const query = useQuery({ queryKey: drawerKey(userId, companyId), queryFn: source.entry, throwOnError: (error) => !isRejection(error) });
  const failure = useReadFailure(query);
  const { refetch } = query;

  return useMemo(
    () => ({ drawer: query.data ?? null, loading: query.isFetching, failure: isRejection(failure) ? failure.message : null, retry: () => void refetch() }),
    [failure, query.data, query.isFetching, refetch],
  );
}
