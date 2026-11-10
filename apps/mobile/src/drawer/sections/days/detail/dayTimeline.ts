import { clockOf } from '@/conversation/blocks/calendar/calendarDates';
import type { TimelineTone } from '@/ui/drawer/timeline/TimelineRow';
import { drawerTexts } from '../../../drawerTexts';
import type { Day } from './useDay';

/** Jedna položka osy dne: zastávka řemeslníka, nebo krok Báry (`tone`). */
export type TimelineItem = {
  readonly key: string;
  readonly tone: TimelineTone;
  /** Čas v pásmu firmy („8:00“); zastávka bez data ho nemá. */
  readonly time: string | null;
  readonly title: string;
  readonly note: string | null;
};

type Placed = { readonly at: number; readonly item: TimelineItem };

/**
 * Osa dne podle času: zastávky řemeslníka (návštěvy) a kroky Báry z deníku v jednom seznamu.
 * Zastávka bez data je na začátku. Při stejném čase zůstává pořadí ze serveru, zastávky před kroky.
 */
export function dayTimeline({ stops, steps }: Pick<Day, 'stops' | 'steps'>): readonly TimelineItem[] {
  const placed: Placed[] = [
    ...stops.map(({ address, title, subtitle, date }) => ({ at: date === null ? -Infinity : Date.parse(date), item: { key: address, tone: 'stop', time: date === null ? null : clockOf(date), title, note: subtitle } as const })),
    ...steps.map(({ id, kind, at }) => ({ at: Date.parse(at), item: { key: id, tone: 'step', time: clockOf(at), title: drawerTexts.days.detail.step[kind], note: null } as const })),
  ];

  return placed.sort((a, b) => a.at - b.at).map(({ item }) => item);
}
