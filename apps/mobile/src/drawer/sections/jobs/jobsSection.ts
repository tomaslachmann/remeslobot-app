import { drawerTexts } from '../../drawerTexts';
import type { DrawerSectionModule } from '../drawerSection';

/** Přihrádka Zakázky. TODO(#289): údaj na dlaždici, obsah a případný přepínač pohledu. */
export const jobsSection: DrawerSectionModule = {
  name: 'jobs',
  icon: 'hammerLine',
  ...drawerTexts.sections.jobs,
};
