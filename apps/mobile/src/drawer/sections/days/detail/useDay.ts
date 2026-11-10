import type { components } from '@remeslobot/contracts';
import { useRecordDetail } from '../../../records/detail/useRecordDetail';
import type { DrawerRead } from '../../../source/useDrawerRead';

export type Day = components['schemas']['DrawerDayDetailResource'];

/** Co detail dne ukazuje: `data` je celý den, zbytek stav jeho čtení. */
export type DayState = DrawerRead<Day>;

/** Detail dne `date` (`2026-11-05`) firmy `companyId` z API (#290). */
export const useDay = (companyId: string, date: string): DayState =>
  useRecordDetail(companyId, ['day', date], (api) => api.GET('/companies/{company}/drawer/days/{date}', { params: { path: { company: companyId, date } } }));
