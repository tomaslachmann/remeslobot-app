import { drawerTexts } from '../../drawerTexts';
import type { DrawerSectionModule } from '../drawerSection';

/** Přihrádka Doklady. TODO(#292): údaj na dlaždici, obsah a případný přepínač pohledu. */
export const documentsSection: DrawerSectionModule = {
  name: 'documents',
  icon: 'receiptLine',
  ...drawerTexts.sections.documents,
};
