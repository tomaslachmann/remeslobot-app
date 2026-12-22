import { clockOf, dateOf } from '@/time/calendar/calendarDates';
import type { Assistant } from '@/ui/identity/assistant/assistantIdentity';
import type { TimelineTone } from '@/ui/drawer/timeline/TimelineRow';
import { drawerTexts } from '../../../drawerTexts';
import type { Day } from './useDay';

/** Jedna položka osy dne: zastávka řemeslníka, nebo krok Báry (`tone`). */
export type TimelineItem = {
  readonly key: string;
  readonly tone: TimelineTone;
  /** Čas v pásmu firmy („8:00“); zastávka bez data a vícedenní návštěva, která začala dřív, ho nemají. */
  readonly time: string | null;
  readonly title: string;
  readonly note: string | null;
};

type Placed = { readonly at: number; readonly item: TimelineItem };

/**
 * Osa dne podle času: zastávky řemeslníka (návštěvy) a kroky parťáka z deníku v jednom seznamu;
 * krok jmenuje parťáka firmy a sloveso je v jeho rodě (#457).
 * Zastávka bez data a návštěva, která začala v jiný den (vícedenní), je na začátku bez času: její čas by
 * patřil jinému dni. Při stejném čase zůstává pořadí ze serveru, zastávky před kroky.
 */
export function dayTimeline({ day, stops, steps }: Pick<Day, 'day' | 'stops' | 'steps'>, assistant: Assistant): readonly TimelineItem[] {
  const startsToday = (date: string | null): date is string => date !== null && dateOf(date) === day.date;
  const placed: Placed[] = [
    ...stops.map(({ address, title, subtitle, date }) => ({ at: startsToday(date) ? Date.parse(date) : -Infinity, item: { key: address, tone: 'stop', time: startsToday(date) ? clockOf(date) : null, title, note: subtitle } as const })),
    ...steps.map(({ id, kind, at }) => ({ at: Date.parse(at), item: { key: id, tone: 'step', time: clockOf(at), title: drawerTexts.days.detail.step[kind](assistant), note: null } as const })),
  ];

  return placed.sort((a, b) => a.at - b.at).map(({ item }) => item);
}
