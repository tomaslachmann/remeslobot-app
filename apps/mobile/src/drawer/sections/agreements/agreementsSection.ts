import { drawerTexts } from '../../drawerTexts';
import type { DrawerSectionModule } from '../drawerSection';

/** Přihrádka Dohody. TODO(#295): údaj na dlaždici, obsah a případný přepínač pohledu. */
export const agreementsSection: DrawerSectionModule = {
  name: 'agreements',
  icon: 'handshakeLine',
  ...drawerTexts.sections.agreements,
};
