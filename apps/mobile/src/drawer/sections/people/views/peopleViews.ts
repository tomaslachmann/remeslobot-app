import type { SegmentOption } from '@/ui/controls/segment/Segment';
import { drawerTexts } from '../../../drawerTexts';
import { useRecords, type RecordsState } from '../../../records/useRecords';

/** Druh záznamu lidí a hodnoty jeho filtrů z kontraktu (#288); hodnoty `group` jsou i pohledy přihrádky a volby přepínače. */
const KIND = 'people';
const ALPHABETICAL = 'alphabetical';
export const PEOPLE_CUSTOMERS = 'customers';
export const PEOPLE_OTHERS = 'others';

export type PeopleView = typeof PEOPLE_CUSTOMERS | typeof PEOPLE_OTHERS;

const texts = drawerTexts.people;

/**
 * Lidé jednoho pohledu firmy `companyId` abecedně podle příjmení (návrh 11a). Kdo roli zákazníka
 * nemá, je mezi ostatními; dělí je i řadí server, aplikace jen ukáže pořadí, jak přišlo.
 */
export const usePeopleRecords = (companyId: string, view: PeopleView): RecordsState => useRecords(companyId, KIND, { 'filters[group]': view, 'filters[order]': ALPHABETICAL });

/** Volby přepínače s počtem lidí v pohledu („Zákazníci · 24 / Ostatní · 5“). Pohled, jehož počet aplikace nezná (`null`), má jen název. */
export const peopleViewOptions = (customers: number | null, others: number | null): readonly SegmentOption<PeopleView>[] => [
  { value: PEOPLE_CUSTOMERS, label: texts.counted(texts.customers, customers) },
  { value: PEOPLE_OTHERS, label: texts.counted(texts.others, others) },
];

/**
 * Volby přepínače přihrádky Lidé firmy `companyId`. Počet nese každá odpověď výpisu, proto se při
 * otevření čtou oba pohledy: ten, který je vidět, čte ze stejné cache i obsah, a druhý je po
 * přepnutí hned.
 */
export function usePeopleViewOptions(companyId: string): readonly SegmentOption<PeopleView>[] {
  return peopleViewOptions(usePeopleRecords(companyId, PEOPLE_CUSTOMERS).count, usePeopleRecords(companyId, PEOPLE_OTHERS).count);
}
