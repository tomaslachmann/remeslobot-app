import { drawerTexts } from '../../drawerTexts';
import type { DrawerSectionModule } from '../drawerSection';
import { AgreementsContent } from './AgreementsContent';

/**
 * Přihrádka Dohody (#295, návrh 33): co smí Bára sama, pravidla, co se naučila, co čeká na ano a pevné
 * hranice (`AgreementsContent`); na dlaždici počet platných dohod. Přepínač nemá: návrh 33 žádný nemá.
 */
export const agreementsSection: DrawerSectionModule = {
  name: 'agreements',
  icon: 'handshakeLine',
  ...drawerTexts.sections.agreements,
  Content: AgreementsContent,
  tileCount: drawerTexts.agreements.tile,
};
