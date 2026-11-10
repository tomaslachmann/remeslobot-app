import { drawerTexts } from '../../drawerTexts';
import type { DrawerSectionModule } from '../drawerSection';

/** Přihrádka Ceník. TODO(#294): údaj na dlaždici, obsah a případný přepínač pohledu. */
export const priceListSection: DrawerSectionModule = {
  name: 'price_list',
  icon: 'tagLine',
  ...drawerTexts.sections.priceList,
};
