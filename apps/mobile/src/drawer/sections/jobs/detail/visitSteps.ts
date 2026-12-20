import type { ChapterStep } from '@/ui/drawer/chapter/open/stepStates';
import { drawerTexts } from '../../../drawerTexts';
import { daysOf } from '@/time/calendar/dayOf';
import type { Job } from './useJob';

/** Krok s okamžikem, ke kterému se stal (`at`, čas ze serveru s posunem pásma firmy); podle něj se kroky řadí. */
export type TimedStep = { readonly at: string; readonly step: ChapterStep };

/**
 * Proběhlé návštěvy toho, kdo čte, jako časované kroky od nejstaršího (server je posílá od nejnovější, nejvýš
 * dvacet): každá je hotový krok se dnem, vícedenní s rozsahem dnů v čase firmy; rok jen u dne z jiného roku než `year`.
 */
export function timedVisitSteps({ visits }: Pick<Job, 'visits'>, year: number, onPress: (() => void) | undefined): readonly TimedStep[] {
  return [...visits].reverse().map(({ starts_at, ends_at }) => ({
    at: starts_at,
    step: {
      state: 'done',
      label: drawerTexts.jobs.detail.visit,
      note: daysOf(starts_at, ends_at, year),
      ...(onPress === undefined ? {} : { onPress }),
    },
  }));
}

/**
 * Kroky zakázky z návštěv od nejstaršího, jak je čte kapitola (kapitola v detailu člověka). Kroky z dokladů
 * k nim přidává detail zakázky (`jobSteps`).
 * Ťuknutí na krok (návrh 25) otevře rozhovor u té věci (`onPress`): dnes u návštěvy místnost
 * zákazníka zúženou na zakázku. Bez místnosti jsou kroky jen čtené, ne tlačítka.
 * TODO(#596): čí návštěvy smí kdo vidět, rozhodnou role; TODO(#297): omezení zpracování.
 */
export const visitSteps = (job: Pick<Job, 'visits'>, year: number, onPress: (() => void) | undefined): readonly ChapterStep[] => timedVisitSteps(job, year, onPress).map(({ step }) => step);
