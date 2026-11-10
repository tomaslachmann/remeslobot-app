import { drawerTexts } from '../../drawerTexts';
import type { DrawerSectionModule } from '../drawerSection';

/** Přihrádka Lidé. TODO(#288): údaj na dlaždici, obsah a případný přepínač pohledu. */
export const peopleSection: DrawerSectionModule = {
  name: 'people',
  icon: 'usersLine',
  ...drawerTexts.sections.people,
};
