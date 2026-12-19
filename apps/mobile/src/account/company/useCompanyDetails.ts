import { useQuery } from '@tanstack/react-query';
import type { ApiClient, components } from '@remeslobot/contracts';
import { useMemo } from 'react';
import { answer } from '@/api/answer';
import { useFailureMessage } from '@/drawer/source/useDrawerRead';
import { throwUnlessRejection } from '@/query/throwUnlessRejection';
import { useServices } from '@/services/ServicesContext';
import { useSessionState } from '@/session/useSession';
import { accountKey } from '../overview/useAccountOverview';

/** Údaje firmy a její živé bankovní účty z API (#1559); účty jsou výchozí první. */
export type CompanyDetails = components['schemas']['CompanyDetailsResource'];

/** Co oddíl Firma ví o čtení; `details` je `null`, dokud nepřišla první odpověď. */
export type CompanyRead = {
  readonly details: CompanyDetails | null;
  readonly loading: boolean;
  readonly failure: string | null;
  readonly retry: () => void;
};

/** Údaje firmy `companyId`; neúspěch vyhodí `Rejection` (výpadek sítě je `networkFailure`). */
export const readCompanyDetails = (api: ApiClient, companyId: string): Promise<CompanyDetails> =>
  answer(api.GET('/companies/{company}/details', { params: { path: { company: companyId } } }));

/**
 * Údaje a účty firmy `companyId` jedním čtením (`GET /companies/{company}/details`), pod klíčem Účtu
 * (po odhlášení se zapomenou jako přehled). Online (ADR 0043): bez dat chybu řekne oddíl a jde to
 * zkusit znovu; nad viditelnými daty mlčí síťová chyba a řekne ji lišta. Po návratu z rozhovoru
 * s Bárou se čte znovu, takže uložená změna je vidět.
 */
export function useCompanyDetails(companyId: string): CompanyRead {
  const { api } = useServices();
  const session = useSessionState();
  const query = useQuery({
    queryKey: [...accountKey(session.status === 'signedIn' ? session.me.id : null, companyId), 'details'],
    queryFn: () => readCompanyDetails(api, companyId),
    throwOnError: throwUnlessRejection,
    enabled: session.status === 'signedIn',
  });
  const failure = useFailureMessage(query);
  const { refetch } = query;

  return useMemo(() => ({ details: query.data ?? null, loading: query.isFetching, failure, retry: () => void refetch() }), [failure, query.data, query.isFetching, refetch]);
}
