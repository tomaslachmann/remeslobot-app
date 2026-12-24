import { StyleSheet, Text, View } from 'react-native';
import { OpenQuotePdf } from '@/documents/pdf/OpenQuotePdf';
import { RowGroup } from '@/ui/drawer/rowGroup/RowGroup';
import { colors, spacing, typography } from '@/ui/theme';
import { drawerTexts } from '../../../../drawerTexts';
import { RecordList } from '../../../../records/list/RecordList';
import type { RecordRow } from '../../../../records/recordSource';
import { RecordListRow } from '../../../../records/row/RecordListRow';
import { hasNothingToShow, type RecordsState } from '../../../../records/useRecords';
import { ReadStatus } from '../../../../status/DrawerStatus';
import type { JobDocumentsState } from './useJobDocuments';

const failed = ({ failure }: RecordsState) => failure !== null;

/**
 * Doklady zakázky pod kroky (návrh 25b): nabídky a pod nimi faktury, každý řádek jako v přihrádce Doklady (stav, částka,
 * datum slovy) a ťuknutí otevře detail dokladu. Oddíl je vidět, až má obsah nebo chybu: zakázka bez dokladů ho nemá a během
 * prvního čtení neposkočí. Selžou-li oba výpisy, řekne to jedna věta s jedním „Zkusit znovu“ pro oba a během opakování se
 * načítá jednou za oba.
 * TODO(#940): fotky zakázky v tomtéž oddílu (název „Doklady a fotky“).
 */
export function JobDocuments({ documents, onOpen }: { documents: JobDocumentsState; onOpen: (row: RecordRow) => void }) {
  if (hasNothingToShow(documents.quotes) && hasNothingToShow(documents.invoices)) return null;
  // Selžou-li oba výpisy (i nad načtenými řádky), říká to jedna věta pod nimi; výpisy samy chybu neříkají.
  const bothFailed = failed(documents.quotes) && failed(documents.invoices);
  const bothRetrying = documents.quotes.retrying === true && documents.invoices.retrying === true;
  const [quotes, invoices] = [documents.quotes, documents.invoices].map((records) => (bothFailed ? { ...records, failure: null } : records));

  return (
    <>
      <Text accessibilityRole="header" style={styles.heading}>
        {drawerTexts.sections.documents.title}
      </Text>
      {bothRetrying
        ? null
        : [quotes, invoices].map((records, index) => (
            <DocumentRows companyId={documents.companyId} key={index === 0 ? 'quotes' : 'invoices'} records={records as RecordsState} onOpen={onOpen} />
          ))}
      {bothFailed || bothRetrying ? (
        <ReadStatus loaded={!bothRetrying} failure={documents.quotes.failure} loading={documents.quotes.loading || documents.invoices.loading} retry={() => (documents.quotes.retry(), documents.invoices.retry())} retryable={documents.quotes.retryable !== false || documents.invoices.retryable !== false} loadingLabel={drawerTexts.documents.loading} />
      ) : null}
    </>
  );
}

function DocumentRows({ companyId, records, onOpen }: { companyId: string; records: RecordsState; onOpen: (row: RecordRow) => void }) {
  if (hasNothingToShow(records)) return null;

  return (
    <RecordList records={records} empty={drawerTexts.sections.documents.empty} texts={drawerTexts.documents}>
      {(rows) => (
        <RowGroup>
          {rows.map((row) => (
            <View key={row.address}>
              <RecordListRow row={row} onOpen={onOpen} />
              <Revision companyId={companyId} row={row} />
            </View>
          ))}
        </RowGroup>
      )}
    </RecordList>
  );
}

/** Číslo jako v tisku nabídky. Dokud není render, zůstává jen číslo. */
function Revision({ companyId, row }: { companyId: string; row: RecordRow }) {
  const number = row.document?.revision_no;
  if (number === undefined) return null;

  const title = drawerTexts.documents.quote.revision(number);
  const revision = row.document?.pdf_revision_id;
  if (!revision) return <Text style={styles.version}>{title}</Text>;

  return (
    <View style={styles.pdf}>
      <OpenQuotePdf key={revision} companyId={companyId} revision={revision} title={title} />
    </View>
  );
}

const styles = StyleSheet.create({
  heading: { ...typography.sectionTitle, color: colors.text.ink },
  pdf: { paddingHorizontal: spacing.l, paddingBottom: spacing.m },
  version: { ...typography.callout, color: colors.text.inkSoft, paddingHorizontal: spacing.l, paddingBottom: spacing.m },
});
