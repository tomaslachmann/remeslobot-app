import type { components } from '@remeslobot/contracts';
import { answer } from '@/api/answer';
import { useServices } from '@/services/ServicesContext';
import { usePagedRows } from '../../records/useRecords';
import type { RecordsState } from '../../records/useRecords';

/** Krok parťáka v deníku, jak ho posílá server (`DrawerStepResource`). */
export type DrawerStep = components['schemas']['DrawerStepResource'];

export type StepKind = components['schemas']['StepKind'];

/**
 * Kroky z deníku firmy `companyId` po stránkách od nejnovějšího (`GET …/drawer/steps`, #971);
 * `kind` vybere jen jeden druh, `null` všechny. Další stránku určuje kurzor ze serveru.
 */
export function useSteps(companyId: string, kind: StepKind | null): RecordsState<DrawerStep> {
  const { api } = useServices();

  return usePagedRows(companyId, ['steps', kind], (cursor) =>
    answer(
      api.GET('/companies/{company}/drawer/steps', {
        params: { path: { company: companyId }, query: { ...(kind === null ? {} : { step_kind: kind }), ...(cursor === null ? {} : { cursor }) } },
      }),
    ),
  );
}
