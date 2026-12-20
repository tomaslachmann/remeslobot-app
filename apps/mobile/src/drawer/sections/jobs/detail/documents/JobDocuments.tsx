import { StyleSheet, Text } from 'react-native';
import { RowGroup } from '@/ui/drawer/rowGroup/RowGroup';
import { colors, typography } from '@/ui/theme';
import { drawerTexts } from '../../../../drawerTexts';
import { RecordList } from '../../../../records/list/RecordList';
import type { RecordRow } from '../../../../records/recordSource';
import { RecordListRow } from '../../../../records/row/RecordListRow';
import type { RecordsState } from '../../../../records/useRecords';
import { ReadStatus } from '../../../../status/DrawerStatus';
import type { JobDocumentsState } from './useJobDocuments';

/** Výpis, který ještě nic neřekl (první čtení běží), a výpis bez dokladů: oddíl z nich nic nekreslí. */
const silent = ({ rows, failure }: RecordsState) => (rows === null ? failure === null : rows.length === 0);
const failed = ({ failure }: RecordsState) => failure !== null;

/**
 * Doklady zakázky pod kroky (návrh 25b): nabídky a pod nimi faktury, každý řádek jako v přihrádce Doklady (stav, částka,
 * datum slovy) a ťuknutí otevře detail dokladu. Oddíl je vidět, až má obsah nebo chybu: zakázka bez dokladů ho nemá a během
 * prvního čtení neposkočí. Selžou-li oba výpisy, řekne to jedna věta s jedním „Zkusit znovu“ pro oba.
 * TODO(#940): fotky zakázky v tomtéž oddílu (název „Doklady a fotky“).
 */
export function JobDocuments({ documents, onOpen }: { documents: JobDocumentsState; onOpen: (row: RecordRow) => void }) {
  if (silent(documents.quotes) && silent(documents.invoices)) return null;
  // Selžou-li oba výpisy (i nad načtenými řádky), říká to jedna věta pod nimi; výpisy samy chybu neříkají.
  const bothFailed = failed(documents.quotes) && failed(documents.invoices);
  const [quotes, invoices] = [documents.quotes, documents.invoices].map((records) => (bothFailed ? { ...records, failure: null } : records));

  return (
    <>
      <Text accessibilityRole="header" style={styles.heading}>
        {drawerTexts.sections.documents.title}
      </Text>
      {[quotes, invoices].map((records, index) => (
        <DocumentRows key={index === 0 ? 'quotes' : 'invoices'} records={records as RecordsState} onOpen={onOpen} />
      ))}
      {bothFailed ? (
        <ReadStatus loaded failure={documents.quotes.failure} loading={documents.quotes.loading || documents.invoices.loading} retry={() => (documents.quotes.retry(), documents.invoices.retry())} loadingLabel={drawerTexts.documents.loading} />
      ) : null}
    </>
  );
}

function DocumentRows({ records, onOpen }: { records: RecordsState; onOpen: (row: RecordRow) => void }) {
  if (silent(records)) return null;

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
