import { drawerTexts } from '../../../drawerTexts';
import type { RecordKindModule } from '../../../records/kinds/recordKind';

/**
 * Záznam položky ceníku: řádek je „název, cena v jednotce“ a nikam nevede, položky se mění hlasem
 * (návrh 33). Vpravo nese nepotvrzená položka slovo stavu (rozhodnutí zakladatele 10. 11. 2026:
 * „Ano, se slovem stavu“) a potvrzená s cenou z fotky štítek původu (#63, rozhodnutí zakladatele
 * 27. 12. 2026: „z fotky“); jinak je potvrzená bez slova. Platí v přihrádce Ceník i ve výsledku hledání.
 */
export const priceListRecordKind: RecordKindModule = {
  kind: 'price_list',
  trailing: ({ status, price_list_item: item }) => {
    const text = status === 'unconfirmed' ? drawerTexts.priceList.unconfirmed : item?.origin === 'photo' ? drawerTexts.priceList.fromPhoto : undefined;

    return text === undefined ? undefined : { kind: 'value', text };
  },
};
