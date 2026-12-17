import type { ChapterStep } from '@/ui/drawer/chapter/open/stepStates';
import { drawerTexts } from '../../../drawerTexts';
import { daysOf } from '@/time/calendar/dayOf';
import type { Job } from './useJob';

/**
 * Kroky zakázky od nejstaršího, jak je čte kapitola (detail zakázky, kapitola v detailu člověka).
 * Z dat dnes jdou jen proběhlé návštěvy toho, kdo čte (server je posílá od nejnovější, nejvýš
 * dvacet): každá je hotový krok se dnem, vícedenní s rozsahem dnů v čase firmy; rok jen u dne
 * z jiného roku než `year`.
 *
 * TODO(#292): kroky z dokladů (nabídka odeslána, faktura) a čekající kroky z návrhu 25b.
 * Ťuknutí na krok (návrh 25) otevře rozhovor u té věci (`onPress`): dnes u návštěvy místnost
 * zákazníka zúženou na zakázku. Bez místnosti jsou kroky jen čtené, ne tlačítka.
 * TODO(#596): čí návštěvy smí kdo vidět, rozhodnou role; TODO(#297): omezení zpracování.
 */
export function visitSteps({ visits }: Pick<Job, 'visits'>, year: number, onPress: (() => void) | undefined): readonly ChapterStep[] {
  return [...visits].reverse().map(({ starts_at, ends_at }) => ({
    state: 'done',
    label: drawerTexts.jobs.detail.visit,
    note: daysOf(starts_at, ends_at, year),
    ...(onPress === undefined ? {} : { onPress }),
  }));
}
