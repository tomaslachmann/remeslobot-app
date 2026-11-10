import type { DrawerSectionModule } from './drawerSection';
import { agreementsSection } from './agreements/agreementsSection';
import { daysSection } from './days/daysSection';
import { documentsSection } from './documents/documentsSection';
import { jobsSection } from './jobs/jobsSection';
import { moneySection } from './money/moneySection';
import { notebookSection } from './notebook/notebookSection';
import { peopleSection } from './people/peopleSection';
import { priceListSection } from './priceList/priceListSection';
import { stepLogSection } from './stepLog/stepLogSection';

/**
 * Registr přihrádek šuplíku podle stálého jména z kontraktu (CONTEXT: Přihrádka). Pořadí tu nic
 * neznamená, to určuje server. Stálý údaj na dlaždici („24 lidí“, „dluží 2 375“) zatím není
 * (rozhodnutí zakladatele 9. 11. 2026) a přepínač pohledu zatím žádná přihrádka nedeklaruje
 * (rozhodnutí zakladatele 10. 11. 2026); obojí doplní ticket obsahu každé přihrádky.
 */
const modules: readonly DrawerSectionModule[] = [
  peopleSection,
  jobsSection,
  documentsSection,
  moneySection,
  daysSection,
  notebookSection,
  priceListSection,
  agreementsSection,
  stepLogSection,
];

const byName: ReadonlyMap<string, DrawerSectionModule> = new Map(modules.map((section) => [section.name, section]));

/** Přihrádka `name`; `null` u jména, které aplikace nezná (novější server). */
export const drawerSection = (name: string): DrawerSectionModule | null => byName.get(name) ?? null;
