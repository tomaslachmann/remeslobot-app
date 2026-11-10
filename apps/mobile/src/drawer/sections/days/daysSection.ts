import { drawerTexts } from '../../drawerTexts';
import type { DrawerSectionModule } from '../drawerSection';

/** Přihrádka Dny. TODO(#290): údaj na dlaždici, obsah a případný přepínač pohledu. */
export const daysSection: DrawerSectionModule = {
  name: 'days',
  icon: 'calendarCheckLine',
  ...drawerTexts.sections.days,
};
