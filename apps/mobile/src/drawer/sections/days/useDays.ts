import { answer } from '@/api/answer';
import { useServices } from '@/services/ServicesContext';
import { usePagedRows } from '../../records/useRecords';
import type { RecordsState } from '../../records/useRecords';
import type { DrawerDay } from '../../source/drawerSource';

/** Dny s věcmi firmy `companyId` po stránkách od nejnovějšího (`GET …/drawer/days`, #290); další stránku určuje kurzor ze serveru. */
export function useDays(companyId: string): RecordsState<DrawerDay> {
  const { api } = useServices();

  return usePagedRows(companyId, ['days'], (cursor) =>
    answer(api.GET('/companies/{company}/drawer/days', { params: { path: { company: companyId }, query: cursor === null ? {} : { cursor } } })),
  );
}
