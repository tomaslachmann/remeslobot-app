import { drawerTexts } from '../../drawerTexts';
import type { DrawerSectionModule } from '../drawerSection';
import { MoneyContent } from './MoneyContent';

/** Údaje dlaždice ze serveru (`DrawerSectionResource.figures`): dlužná částka v haléřích a počet faktur po splatnosti. */
const OWED = 'owed';
const OVERDUE_COUNT = 'overdue_count';

/**
 * Přihrádka Peníze (#1526, návrh 10c, příběh 136): souhrn měsíce, kdo dluží a naposledy zaplaceno z jednoho čtení
 * serveru (#293). Na dlaždici dlužná částka („dluží 89 740 Kč“) a tečka, dokud je aspoň jedna faktura po splatnosti
 * (zakladatel 18. 12. 2026: „Částka, tečka jen po splatnosti“). Přepínač pohledu nemá: návrh žádný nekreslí.
 */
export const moneySection: DrawerSectionModule = {
  name: 'money',
  icon: 'coinsLine',
  ...drawerTexts.sections.money,
  Content: MoneyContent,
  /** Bez částky ze serveru (starší server) dlaždice nemá údaj: „nikdo nedluží“ by tvrdilo, co aplikace neví. */
  tileCount: (_count, figures) => (figures[OWED] === undefined ? undefined : drawerTexts.money.tile(figures[OWED])),
  tileAttention: (_count, figures) => (figures[OVERDUE_COUNT] ?? 0) > 0,
};
