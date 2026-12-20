import type { ChapterStep } from '@/ui/drawer/chapter/open/stepStates';
import { drawerTexts } from '../../../drawerTexts';
import { doneSteps } from './detailParts';
import type { DocumentStory } from './useDocumentStory';

/** Kroky příběhu dokladu odshora nejnovější (mock 34e). Krok s kódem, který aplikace nezná (novější server), se vynechá. */
export const documentSteps = ({ steps }: DocumentStory, year: number): readonly ChapterStep[] => doneSteps(steps.map(({ kind, at }) => ({ label: drawerTexts.documents.detail.steps[kind], at })), year);
