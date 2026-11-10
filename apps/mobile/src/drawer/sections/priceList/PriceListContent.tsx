import { RowGroup } from '@/ui/drawer/rowGroup/RowGroup';
import { drawerTexts } from '../../drawerTexts';
import { RecordList } from '../../records/list/RecordList';
import { RecordListRow } from '../../records/row/RecordListRow';
import type { RecordsState } from '../../records/useRecords';
import { useRecords } from '../../records/useRecords';
import type { DrawerSectionContentProps } from '../drawerSection';

/** Druh záznamu položek ceníku z kontraktu. */
const KIND = 'price_list';

/**
 * Obsah přihrádky Ceník (#294, návrh 10c, 10d, 33): položky ceníku v pořadí ze serveru, potvrzené
 * i nepotvrzené. Řádek je název a cena v jednotce, nepotvrzená položka nese vpravo slovo stavu
 * (`priceListRecordKind`). Položky se nemění tady, ale hlasem, proto řádek nikam nevede.
 */
export function PriceListContent({ companyId }: DrawerSectionContentProps) {
  return <PriceListItems records={useRecords(companyId, KIND, {})} />;
}

/** Seznam položek ceníku nad daty odkudkoli (přihrádka, Storybook). */
export function PriceListItems({ records }: { records: RecordsState }) {
  return (
    <RecordList records={records} empty={drawerTexts.sections.priceList.empty} texts={drawerTexts.priceList}>
      {(rows) => (
        <RowGroup>
          {rows.map((row) => (
            <RecordListRow key={row.address} row={row} />
          ))}
        </RowGroup>
      )}
    </RecordList>
  );
}
