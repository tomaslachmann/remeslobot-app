import { drawerTexts } from '../../drawerTexts';
import type { DrawerSectionModule } from '../drawerSection';
import { DocumentsContent } from './DocumentsContent';

/**
 * Přihrádka Doklady (#292): vystavené faktury. TODO(#292): údaj na dlaždici (server posílá `null`), nabídky
 * a přepínač pohledu s dalším dílem.
 */
export const documentsSection: DrawerSectionModule = {
  name: 'documents',
  icon: 'receiptLine',
  ...drawerTexts.sections.documents,
  Content: DocumentsContent,
};
