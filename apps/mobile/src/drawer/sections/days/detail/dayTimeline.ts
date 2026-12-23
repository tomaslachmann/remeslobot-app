import { clockOf, dateOf } from '@/time/calendar/calendarDates';
import type { Assistant, ByAssistant } from '@/ui/identity/assistant/assistantIdentity';
import type { TimelineTone } from '@/ui/drawer/timeline/TimelineRow';
import { drawerTexts } from '../../../drawerTexts';
import type { Day } from './useDay';

const texts = drawerTexts.days.detail;

/** Jedna položka osy dne: zastávka řemeslníka, nebo krok Báry (`tone`). */
export type TimelineItem = {
  readonly key: string;
  readonly tone: TimelineTone;
  /** Čas v pásmu firmy („8:00“); zastávka bez data a vícedenní návštěva, která začala dřív, ho nemají. */
  readonly time: string | null;
  readonly title: string;
  readonly note: string | null;
};

/** Slova kroku podle druhu; druh z novějšího serveru, který aplikace nezná, je obecné „udělala“ / „udělal“. */
const stepTitle = (kind: string): ByAssistant => (Object.hasOwn(texts.step, kind) ? texts.step[kind as keyof typeof texts.step] : texts.unknownStep);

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
    ...steps.map(({ id, kind, at }) => ({ at: Date.parse(at), item: { key: id, tone: 'step', time: clockOf(at), title: stepTitle(kind)(assistant), note: null } as const })),
  ];

  return placed.sort((a, b) => a.at - b.at).map(({ item }) => item);
}
