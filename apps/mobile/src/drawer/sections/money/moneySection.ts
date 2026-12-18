import { drawerTexts } from '../../drawerTexts';
import type { DrawerSectionModule } from '../drawerSection';
import { MoneyContent } from './MoneyContent';

/**
 * Přihrádka Peníze (#1526, návrh 10c, příběh 136): souhrn měsíce, kdo dluží a naposledy zaplaceno z jednoho čtení
 * serveru (#293). Na dlaždici počet neuhrazených faktur a tečka, dokud nějaká je. Přepínač pohledu nemá: návrh
 * žádný nekreslí.
 */
export const moneySection: DrawerSectionModule = {
  name: 'money',
  icon: 'coinsLine',
  ...drawerTexts.sections.money,
  Content: MoneyContent,
  tileCount: drawerTexts.money.tile,
  tileAttention: (count) => count > 0,
};
