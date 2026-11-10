import type { components } from '@remeslobot/contracts';
import { useRecordDetail } from '../../../records/detail/useRecordDetail';
import type { DrawerRead } from '../../../source/useDrawerRead';

export type Person = components['schemas']['DrawerPersonResource'];

/** Co detail člověka ukazuje: `data` je celý člověk, zbytek stav jeho čtení. */
export type PersonState = DrawerRead<Person>;

/** Celý člověk `personId` firmy `companyId` z API (#288). */
export const usePerson = (companyId: string, personId: string): PersonState =>
  useRecordDetail(companyId, ['person', personId], (api) => api.GET('/companies/{company}/drawer/records/people/{person}', { params: { path: { company: companyId, person: personId } } }));
