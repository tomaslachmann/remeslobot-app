import { clockOf } from '@/time/calendar/calendarDates';
import { dayOf } from '@/time/calendar/dayOf';
import type { ChapterStep } from '@/ui/drawer/chapter/open/stepStates';
import { drawerTexts } from '../../../drawerTexts';
import type { Quote } from './useQuote';

const texts = drawerTexts.documents.quote;

/**
 * Kroky příběhu nabídky odshora nejnovější (server je posílá od nejstaršího), každý hotový s dnem, časem a číslem verze, když ho
 * krok nese (rok jen z jiného roku než `year`). Krok s kódem, který aplikace nezná (novější server), se vynechá.
 */
export function quoteSteps({ story }: Pick<Quote, 'story'>, year: number): readonly ChapterStep[] {
  return [...story].reverse().flatMap(({ kind, at, revision_no, by }) => {
    const label = texts.steps[kind]?.(by);
    const when = `${dayOf(at, year)} ${clockOf(at)}`;

    return label === undefined ? [] : [{ state: 'done', label, note: revision_no === null ? when : texts.withRevision(when, revision_no) } satisfies ChapterStep];
  });
}
