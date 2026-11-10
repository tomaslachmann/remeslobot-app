import type { components } from '@remeslobot/contracts';
import { useMemo } from 'react';
import { answer } from '@/api/answer';
import { useServices } from '@/services/ServicesContext';
import { useDrawerRead, type DrawerRead } from '../../../source/useDrawerRead';

export type Job = components['schemas']['DrawerJobResource'];

/** Co detail zakázky ukazuje: `job` je celá zakázka, zbytek stav jejího čtení (`DrawerRead`). */
export type JobState = Omit<DrawerRead<Job>, 'data'> & { readonly job: Job | null };

/** Celá zakázka `jobId` firmy `companyId` z API (#912), čtená jako všechno ze šuplíku (`useDrawerRead`). */
export function useJob(companyId: string, jobId: string): JobState {
  const { api } = useServices();
  const { data, loading, failure, retry } = useDrawerRead(companyId, ['job', jobId], () =>
    answer(api.GET('/companies/{company}/drawer/records/jobs/{job}', { params: { path: { company: companyId, job: jobId } } })),
  );

  return useMemo(() => ({ job: data, loading, failure, retry }), [data, loading, failure, retry]);
}
