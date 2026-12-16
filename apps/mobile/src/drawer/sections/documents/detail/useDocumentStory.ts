import type { components } from '@remeslobot/contracts';
import { useRecordDetail } from '../../../records/detail/useRecordDetail';
import type { DrawerRead } from '../../../source/useDrawerRead';

export type DocumentStory = components['schemas']['DocumentStoryResource'];

/** Co detail dokladu ukazuje: `data` je příběh dokladu, zbytek stav jeho čtení. */
export type DocumentStoryState = DrawerRead<DocumentStory>;

/** Příběh vystaveného dokladu `documentId` firmy `companyId` z API (#1511). */
export const useDocumentStory = (companyId: string, documentId: string): DocumentStoryState =>
  useRecordDetail(companyId, ['documentStory', documentId], (api) => api.GET('/companies/{company}/documents/{document}/story', { params: { path: { company: companyId, document: documentId } } }));
