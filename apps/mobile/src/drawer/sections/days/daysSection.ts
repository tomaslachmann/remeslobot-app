import { drawerTexts } from '../../drawerTexts';
import type { DrawerSectionModule } from '../drawerSection';
import { DaysContent } from './DaysContent';

/**
 * Přihrádka Dny (#290, návrh 10b, 11e): dny s věcmi od nejnovějšího, každý jedním řádkem; na
 * dlaždici počet takových dnů. Přepínač nemá: návrh 11e žádný nekreslí. Nadpisy týdnů z návrhu
 * („Tento týden“, „Minulý týden“) tu nejsou, o starších týdnech rozhodne zakladatel.
 */
export const daysSection: DrawerSectionModule = {
  name: 'days',
  icon: 'calendarCheckLine',
  ...drawerTexts.sections.days,
  Content: DaysContent,
  tileCount: drawerTexts.days.tile,
};
