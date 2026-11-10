import { drawerTexts } from '../../drawerTexts';
import type { DrawerSectionModule } from '../drawerSection';

/** Přihrádka Peníze. TODO(#293): údaj na dlaždici a tečka u dluhu, obsah a případný přepínač pohledu. */
export const moneySection: DrawerSectionModule = {
  name: 'money',
  icon: 'coinsLine',
  ...drawerTexts.sections.money,
};
