import type { components } from '@remeslobot/contracts';
import { answer } from '@/api/answer';
import { useServices } from '@/services/ServicesContext';
import { usePagedRows } from '../../../records/useRecords';
import type { RecordsState } from '../../../records/useRecords';

/** Den, kdy parťák zvažoval, jak ho posílá server: kolikrát zvažoval, kolikrát mlčel a jednotlivá mlčení. */
export type SilentDay = components['schemas']['DrawerSilentDaysResource']['items'][number];

/** Jedno mlčení nebo „podívám se znovu“ v rozbaleném dni. */
export type SilentDecision = components['schemas']['DrawerSilentDecisionResource'];

/**
 * Dny firmy `companyId`, kdy parťák zvažoval, po stránkách od nejnovějšího (`GET …/drawer/steps/silence`, #197).
 * Další stránku určuje kurzor ze serveru (den, před kterým se pokračuje).
 */
export function useSilentDays(companyId: string): RecordsState<SilentDay> {
  const { api } = useServices();

  return usePagedRows(companyId, ['steps', 'silence'], async (cursor) => {
    const page = await answer(api.GET('/companies/{company}/drawer/steps/silence', { params: { path: { company: companyId }, query: cursor === null ? {} : { cursor } } }));

    return { ...page, count: page.items.length };
  });
}
