import { drawerTexts } from '../../drawerTexts';
import type { DrawerSectionModule } from '../drawerSection';
import { PeopleContent } from './PeopleContent';
import { peopleViews } from './views/peopleViews';

/**
 * Přihrádka Lidé (#288, návrh 11a): přepínač Zákazníci / Ostatní s počtem (vize 5.7, jediný
 * přepínač přihrádky) a lidé abecedně; na dlaždici počet všech lidí („24 lidí“, návrh 10b).
 * Výchozí pohled je první volba, Zákazníci.
 *
 * TODO(#963): „Naposledy“ z návrhu 11a, lidé, se kterými se naposledy něco dělo; jak ho ukázat
 * vedle jediného přepínače, rozhodne zakladatel.
 */
export const peopleSection: DrawerSectionModule = {
  name: 'people',
  icon: 'usersLine',
  ...drawerTexts.sections.people,
  toggle: { label: drawerTexts.people.toggle, useOptions: peopleViews.useOptions },
  Content: PeopleContent,
  tileCount: drawerTexts.people.tile,
};
