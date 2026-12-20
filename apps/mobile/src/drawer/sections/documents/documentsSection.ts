import { drawerTexts } from '../../drawerTexts';
import type { DrawerSectionModule } from '../drawerSection';
import { DocumentsContent } from './DocumentsContent';
import { documentViews } from './views/documentViews';

/**
 * Přihrádka Doklady (#292, návrh 11d): přepínač Vše / Faktury / Nabídky s počtem a doklady od nejnovějšího po měsících; na dlaždici počet všech
 * dokladů („12 dokladů“). Výchozí pohled je první volba, Vše.
 */
export const documentsSection: DrawerSectionModule = {
  name: 'documents',
  icon: 'receiptLine',
  ...drawerTexts.sections.documents,
  toggle: { label: drawerTexts.documents.toggle, useOptions: documentViews.useOptions },
  Content: DocumentsContent,
  tileCount: drawerTexts.documents.tile,
};
