import type { ChapterStep } from '@/ui/drawer/chapter/open/stepStates';
import { drawerTexts } from '../../../drawerTexts';
import { dayOf } from '@/time/calendar/dayOf';
import { clockOf } from '@/time/calendar/calendarDates';
import type { DocumentStory } from './useDocumentStory';

/**
 * Kroky příběhu dokladu odshora nejnovější (mock 34e; server je posílá od nejstaršího), každý hotový s dnem a časem v čase firmy (rok jen
 * z jiného roku než `year`). Krok s kódem, který aplikace nezná (novější server), se vynechá.
 */
export function documentSteps({ steps }: DocumentStory, year: number): readonly ChapterStep[] {
  return [...steps].reverse().flatMap(({ kind, at }) => {
    const label = drawerTexts.documents.detail.steps[kind];

    return label === undefined ? [] : [{ state: 'done', label, note: `${dayOf(at, year)} ${clockOf(at)}` } satisfies ChapterStep];
  });
}
