import type { components } from '@remeslobot/contracts';
import { useQuery } from '@tanstack/react-query';
import { useMemo } from 'react';
import { answer } from '@/api/answer';
import { isRejection } from '@/api/rejection';
import { useReadFailure } from '@/connectivity/useReadFailure';
import { useServices } from '@/services/ServicesContext';
import { useSessionState } from '@/session/useSession';
import { drawerKey } from '../../../source/drawerSource';

export type Job = components['schemas']['DrawerJobResource'];

/**
 * Co detail zakázky ukazuje. `job` je `null`, dokud nepřišla první odpověď; po neúspěchu zůstává,
 * co už přišlo. `failure` je věta, kterou má obrazovka říct, nebo `null`.
 */
export type JobState = {
  readonly job: Job | null;
  readonly loading: boolean;
  readonly failure: string | null;
  readonly retry: () => void;
};

/**
 * Celá zakázka `jobId` firmy `companyId` z API (#912) v cache TanStack Query. Klíč začíná klíčem
 * šuplíku: co zneplatní šuplík, zneplatní i detail. Bez signálu se chová jako šuplík (`useDrawer`,
 * ADR 0043): poslední data zůstanou a síťovou chybu nad nimi řekne lišta. Chybu v kódu (ne
 * odmítnutí z API) dotaz vyhodí při renderu, ať ji chytí error boundary.
 */
export function useJob(companyId: string, jobId: string): JobState {
  const { api } = useServices();
  const session = useSessionState();
  const userId = session.status === 'signedIn' ? session.me.id : null;
  const query = useQuery({
    queryKey: [...drawerKey(userId, companyId), 'job', jobId],
    queryFn: () => answer(api.GET('/companies/{company}/drawer/records/jobs/{job}', { params: { path: { company: companyId, job: jobId } } })),
    throwOnError: (error) => !isRejection(error),
  });
  const failure = useReadFailure(query);
  const { refetch } = query;

  return useMemo(
    () => ({ job: query.data ?? null, loading: query.isFetching, failure: isRejection(failure) ? failure.message : null, retry: () => void refetch() }),
    [failure, query.data, query.isFetching, refetch],
  );
}
