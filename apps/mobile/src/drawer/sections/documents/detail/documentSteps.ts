import type { ChapterStep } from '@/ui/drawer/chapter/open/stepStates';
import { drawerTexts } from '../../../drawerTexts';
import { dayOf } from '../../jobs/detail/jobDates';
import type { DocumentStory } from './useDocumentStory';

/**
 * Kroky příběhu dokladu od nejstaršího, jak je posílá server, každý hotový s dnem v čase firmy (rok jen
 * z jiného roku než `year`). Krok s kódem, který aplikace nezná (novější server), se vynechá.
 */
export function documentSteps({ steps }: DocumentStory, year: number): readonly ChapterStep[] {
  return steps.flatMap(({ kind, at }) => {
    const label = drawerTexts.documents.detail.steps[kind];

    return label === undefined ? [] : [{ state: 'done', label, note: dayOf(at, year) } satisfies ChapterStep];
  });
}
