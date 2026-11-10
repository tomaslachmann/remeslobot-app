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
 * neznamená, to určuje server. Údaj na dlaždici (`tileCount`), přepínač pohledu (`toggle`) a obsah
 * (`Content`) deklaruje přihrádka, až je má; ostatním je doplní ticket jejich obsahu.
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
