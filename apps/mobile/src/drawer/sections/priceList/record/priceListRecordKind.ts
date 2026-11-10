import { drawerTexts } from '../../../drawerTexts';
import type { RecordKindModule } from '../../../records/kinds/recordKind';

/**
 * Záznam položky ceníku: řádek je „název, cena v jednotce“ a nikam nevede, položky se mění hlasem
 * (návrh 33). Jen nepotvrzená položka nese vpravo slovo stavu (rozhodnutí zakladatele 10. 11. 2026:
 * „Ano, se slovem stavu“); potvrzená je bez něj, v ceníku je normálně. Platí v přihrádce Ceník
 * i ve výsledku hledání.
 */
export const priceListRecordKind: RecordKindModule = {
  kind: 'price_list',
  trailing: ({ status }) => (status === 'unconfirmed' ? { kind: 'value', text: drawerTexts.priceList.unconfirmed } : undefined),
};
