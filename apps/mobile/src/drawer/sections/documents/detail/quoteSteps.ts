import type { ChapterStep } from '@/ui/drawer/chapter/open/stepStates';
import { drawerTexts } from '../../../drawerTexts';
import { doneSteps } from './detailParts';
import type { Quote } from './useQuote';

const texts = drawerTexts.documents.quote;

/** Kroky příběhu nabídky odshora nejnovější, s číslem verze za časem, když ho krok nese. Krok s kódem, který aplikace nezná, se vynechá. */
export const quoteSteps = ({ story }: Pick<Quote, 'story'>, year: number): readonly ChapterStep[] =>
  doneSteps(story.map(({ kind, at, revision_no, by }) => ({ label: texts.steps[kind]?.(by), at, ...(revision_no === null ? {} : { note: (when: string) => texts.withRevision(when, revision_no) }) })), year);
