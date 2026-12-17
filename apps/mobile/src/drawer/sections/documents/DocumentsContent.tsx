import { RowGroup } from '@/ui/drawer/rowGroup/RowGroup';
import { useLeaveOnce } from '@/ui/screen/useLeaveOnce';
import { drawerTexts } from '../../drawerTexts';
import { RecordList } from '../../records/list/RecordList';
import type { RecordRow } from '../../records/recordSource';
import { RecordListRow } from '../../records/row/RecordListRow';
import { useOpenRecord } from '../../records/row/useOpenRecord';
import { useRecords, type RecordsState } from '../../records/useRecords';
import type { DrawerSectionContentProps } from '../drawerSection';

const texts = drawerTexts.documents;

/**
 * Obsah přihrádky Doklady (#292, návrh 11d): vystavené faktury od nejnovější s větou stavu úhrady vpravo.
 * TODO(#292): přepínač Vše / Faktury / Nabídky a měsíce (návrh 11d) čekají na druh `documents` a nabídky ze serveru.
 */
export function DocumentsContent({ companyId }: DrawerSectionContentProps) {
  const openDocument = useOpenRecord(companyId, useLeaveOnce());
  const records = useRecords(companyId, 'invoices', {});

  return <DocumentsList records={records} onOpen={openDocument} />;
}

type ListProps = { records: RecordsState; onOpen: (row: RecordRow) => void };

/** Seznam dokladů nad daty odkudkoli (přihrádka, Storybook) v pořadí ze serveru; ťuknutí otevře detail dokladu. */
export function DocumentsList({ records, onOpen }: ListProps) {
  return (
    <RecordList records={records} empty={drawerTexts.sections.documents.empty} texts={texts}>
      {(rows) => (
        <RowGroup>
          {rows.map((row) => (
            <RecordListRow key={row.address} row={row} onOpen={onOpen} />
          ))}
        </RowGroup>
      )}
    </RecordList>
  );
}
