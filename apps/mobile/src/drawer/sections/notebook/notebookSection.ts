import { drawerTexts } from '../../drawerTexts';
import type { DrawerSectionModule } from '../drawerSection';

/** Přihrádka Zápisník. TODO(#70): údaj na dlaždici, obsah a případný přepínač pohledu. */
export const notebookSection: DrawerSectionModule = {
  name: 'notebook',
  icon: 'notepadLine',
  ...drawerTexts.sections.notebook,
};
