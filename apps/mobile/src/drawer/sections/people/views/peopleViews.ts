import { drawerTexts } from '../../../drawerTexts';
import { recordViews } from '../../../records/views/recordViews';

/** Hodnoty filtru `group` lidí z kontraktu (#288); jsou to i pohledy přihrádky a volby přepínače. */
export const PEOPLE_CUSTOMERS = 'customers';
export const PEOPLE_OTHERS = 'others';

export type PeopleView = typeof PEOPLE_CUSTOMERS | typeof PEOPLE_OTHERS;

/** Oba pohledy jsou abecedně podle příjmení (návrh 11a); řadí server, aplikace ukáže pořadí, jak přišlo. */
const alphabetical = { 'filters[order]': 'alphabetical' } as const;

/**
 * Pohledy přihrádky Lidé: zákazníci a ostatní („Zákazníci · 24 / Ostatní · 5“). Kdo roli
 * zákazníka nemá, je mezi ostatními, i člověk bez role (rozhodnutí zakladatele 10. 11. 2026).
 */
export const peopleViews = recordViews<PeopleView>('people', [
  { value: PEOPLE_CUSTOMERS, label: drawerTexts.people.customers, filters: { 'filters[group]': PEOPLE_CUSTOMERS, ...alphabetical } },
  { value: PEOPLE_OTHERS, label: drawerTexts.people.others, filters: { 'filters[group]': PEOPLE_OTHERS, ...alphabetical } },
]);
