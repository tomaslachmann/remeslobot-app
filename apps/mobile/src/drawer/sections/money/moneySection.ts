import { drawerTexts } from '../../drawerTexts';
import type { DrawerSectionModule } from '../drawerSection';

/** Přihrádka Peníze. TODO(#1526): údaj na dlaždici (API ho už dává v `count`, #293) a tečka u dluhu, obsah z `GET /drawer/money` a případný přepínač pohledu. */
export const moneySection: DrawerSectionModule = {
  name: 'money',
  icon: 'coinsLine',
  ...drawerTexts.sections.money,
};
