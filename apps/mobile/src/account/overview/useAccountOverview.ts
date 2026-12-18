import { useQuery } from '@tanstack/react-query';
import type { ApiClient, components } from '@remeslobot/contracts';
import { useMemo } from 'react';
import { answer } from '@/api/answer';
import { useFailureMessage } from '@/drawer/source/useDrawerRead';
import { throwUnlessRejection } from '@/query/throwUnlessRejection';
import { useServices } from '@/services/ServicesContext';
import { useSessionState } from '@/session/useSession';

/** Přehled účtu firmy z API (#1630): tarif, minuty, strop doplatku, útrata modelu, stav firmy, platba. */
export type AccountOverview = components['schemas']['AccountOverviewResource'];

/** Co obrazovka Účet ví o čtení přehledu; `overview` je `null`, dokud nepřišla první odpověď. */
export type AccountRead = {
  readonly overview: AccountOverview | null;
  readonly loading: boolean;
  readonly failure: string | null;
  readonly retry: () => void;
};

/** Klíč přehledu v cache. Nese i uživatele: telefon může střídat účty (`null`, dokud přihlášený není). */
export const accountKey = (userId: string | null, companyId: string) => ['account', userId, companyId];

/** Přehled účtu firmy `companyId`; neúspěch vyhodí `Rejection` (výpadek sítě je `networkFailure`). */
export const readAccountOverview = (api: ApiClient, companyId: string): Promise<AccountOverview> =>
  answer(api.GET('/companies/{company}/account', { params: { path: { company: companyId } } }));

/**
 * Přehled účtu firmy `companyId` jedním čtením (`GET /companies/{company}/account`). Aplikace je
 * online (ADR 0043): bez dat chybu řekne obrazovka a jde to zkusit znovu; nad daty, která už jsou
 * vidět, mlčí síťová chyba a řekne ji lišta. Nic se tu nepočítá, čísla jsou ze serveru.
 */
export function useAccountOverview(companyId: string): AccountRead {
  const { api } = useServices();
  const session = useSessionState();
  const query = useQuery({
    queryKey: accountKey(session.status === 'signedIn' ? session.me.id : null, companyId),
    queryFn: () => readAccountOverview(api, companyId),
    throwOnError: throwUnlessRejection,
    // Po odhlášení už nic nečte: přehled patří přihlášenému uživateli.
    enabled: session.status === 'signedIn',
  });
  const failure = useFailureMessage(query);
  const { refetch } = query;

  return useMemo(
    () => ({ overview: query.data ?? null, loading: query.isFetching, failure, retry: () => void refetch() }),
    [failure, query.data, query.isFetching, refetch],
  );
}
