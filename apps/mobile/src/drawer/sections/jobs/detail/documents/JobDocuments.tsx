import { StyleSheet, Text } from 'react-native';
import { RowGroup } from '@/ui/drawer/rowGroup/RowGroup';
import { colors, typography } from '@/ui/theme';
import { drawerTexts } from '../../../../drawerTexts';
import { RecordList } from '../../../../records/list/RecordList';
import type { RecordRow } from '../../../../records/recordSource';
import { RecordListRow } from '../../../../records/row/RecordListRow';
import type { RecordsState } from '../../../../records/useRecords';
import type { JobDocumentsState } from './useJobDocuments';

const isEmpty = ({ rows }: RecordsState) => rows !== null && rows.length === 0;

/**
 * Doklady zakázky pod kroky (návrh 25b): nabídky a pod nimi faktury, každý řádek jako v přihrádce Doklady (stav, částka,
 * datum slovy) a ťuknutí otevře detail dokladu. Zakázka bez dokladů oddíl nemá; nenačtený výpis ukáže stav čtení.
 * TODO(#940): fotky zakázky v tomtéž oddílu (název „Doklady a fotky“).
 */
export function JobDocuments({ documents, onOpen }: { documents: JobDocumentsState; onOpen: (row: RecordRow) => void }) {
  if (isEmpty(documents.quotes) && isEmpty(documents.invoices)) return null;

  return (
    <>
      <Text accessibilityRole="header" style={styles.heading}>
        {drawerTexts.sections.documents.title}
      </Text>
      {[documents.quotes, documents.invoices].map((records, index) => (
        <DocumentRows key={index === 0 ? 'quotes' : 'invoices'} records={records} onOpen={onOpen} />
      ))}
    </>
  );
}

function DocumentRows({ records, onOpen }: { records: RecordsState; onOpen: (row: RecordRow) => void }) {
  if (isEmpty(records)) return null;

  return (
    <RecordList records={records} empty={drawerTexts.sections.documents.empty} texts={drawerTexts.documents}>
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

const styles = StyleSheet.create({ heading: { ...typography.sectionTitle, color: colors.text.ink } });
