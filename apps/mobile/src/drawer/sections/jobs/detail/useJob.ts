import type { components } from '@remeslobot/contracts';
import { useRecordDetail } from '../../../records/detail/useRecordDetail';
import type { DrawerRead } from '../../../source/useDrawerRead';

export type Job = components['schemas']['DrawerJobResource'];

/** Co detail zakázky ukazuje: `data` je celá zakázka, zbytek stav jejího čtení. */
export type JobState = DrawerRead<Job>;

/** Celá zakázka `jobId` firmy `companyId` z API (#912). */
export const useJob = (companyId: string, jobId: string): JobState =>
  useRecordDetail(companyId, ['job', jobId], (api) => api.GET('/companies/{company}/drawer/records/jobs/{job}', { params: { path: { company: companyId, job: jobId } } }));
