import type { components } from '@remeslobot/contracts';
import { answer } from '@/api/answer';
import { dateOf } from '@/conversation/blocks/calendar/calendarDates';
import { useServices } from '@/services/ServicesContext';
import { usePagedRows } from '../../records/useRecords';
import type { RecordsState } from '../../records/useRecords';

/** Krok parťáka v deníku, jak ho posílá server (`DrawerStepResource`). */
export type DrawerStep = components['schemas']['DrawerStepResource'];

export type StepKind = components['schemas']['StepKind'];

/**
 * Krok deníku a kolik kroků výběru má celkem den firmy, ve kterém se stal (`days` stránky), i na
 * stránkách, které ještě nepřišly; `null`, když počet dne ze serveru nepřišel.
 */
export type LoggedStep = DrawerStep & { readonly dayCount: number | null };

/**
 * Kroky z deníku firmy `companyId` po stránkách od nejnovějšího (`GET …/drawer/steps`, #971);
 * `kind` vybere jen jeden druh, `null` všechny, a podle něj je i počet kroků dne. Další stránku
 * určuje kurzor ze serveru.
 */
export function useSteps(companyId: string, kind: StepKind | null): RecordsState<LoggedStep> {
  const { api } = useServices();

  return usePagedRows(companyId, ['steps', kind], async (cursor) => {
    const page = await answer(
      api.GET('/companies/{company}/drawer/steps', {
        params: { path: { company: companyId }, query: { ...(kind === null ? {} : { step_kind: kind }), ...(cursor === null ? {} : { cursor }) } },
      }),
    );
    const days = new Map(page.days.map(({ date, count }) => [date, count]));

    return { ...page, items: page.items.map((step) => ({ ...step, dayCount: days.get(dateOf(step.at)) ?? null })) };
  });
}
