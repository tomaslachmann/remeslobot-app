import type { components } from '@remeslobot/contracts';
import { useMemo } from 'react';
import { answer } from '@/api/answer';
import { useServices } from '@/services/ServicesContext';
import { useDrawerRead, type DrawerRead } from '../../../source/useDrawerRead';

export type Person = components['schemas']['DrawerPersonResource'];

/** Co detail člověka ukazuje: `person` je celý člověk, zbytek stav jeho čtení (`DrawerRead`). */
export type PersonState = Omit<DrawerRead<Person>, 'data'> & { readonly person: Person | null };

/** Celý člověk `personId` firmy `companyId` z API (#288), čtený jako všechno ze šuplíku (`useDrawerRead`). */
export function usePerson(companyId: string, personId: string): PersonState {
  const { api } = useServices();
  const { data, loading, failure, retry } = useDrawerRead(companyId, ['person', personId], () =>
    answer(api.GET('/companies/{company}/drawer/records/people/{person}', { params: { path: { company: companyId, person: personId } } })),
  );

  return useMemo(() => ({ person: data, loading, failure, retry }), [data, loading, failure, retry]);
}
