import { drawerTexts } from '../../drawerTexts';
import type { DrawerSectionModule } from '../drawerSection';
import { PriceListContent } from './PriceListContent';

/**
 * Přihrádka Ceník (#294, návrh 10c, 10d, 33): položky ceníku s cenou a nepotvrzené odlišené slovem
 * stavu; na dlaždici počet všech položek (rozhodnutí zakladatele 10. 11. 2026: „Všechny“).
 * Přepínač nemá: návrh pro Ceník žádný nemá.
 */
export const priceListSection: DrawerSectionModule = {
  name: 'price_list',
  icon: 'tagLine',
  ...drawerTexts.sections.priceList,
  Content: PriceListContent,
  tileCount: drawerTexts.priceList.tile,
};
