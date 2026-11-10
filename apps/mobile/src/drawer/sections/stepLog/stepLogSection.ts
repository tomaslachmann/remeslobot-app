import { drawerTexts } from '../../drawerTexts';
import type { DrawerSectionModule } from '../drawerSection';

/** Přihrádka Co udělala Bára. TODO(#291): údaj na dlaždici, obsah a případný přepínač pohledu. */
export const stepLogSection: DrawerSectionModule = {
  name: 'step_log',
  icon: 'notebookLine',
  ...drawerTexts.sections.stepLog,
};
