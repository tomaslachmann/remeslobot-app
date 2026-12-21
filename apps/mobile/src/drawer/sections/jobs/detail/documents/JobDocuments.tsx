import { StyleSheet, Text, View } from 'react-native';
import { DocumentPdfAction } from '@/documents/pdf/DocumentPdfAction';
import { quoteRevisionRequest } from '@/documents/pdf/fetchDocumentPdf';
import { useOpenDocumentPdf } from '@/documents/pdf/useOpenDocumentPdf';
import { RowGroup } from '@/ui/drawer/rowGroup/RowGroup';
import { colors, spacing, typography } from '@/ui/theme';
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
        <DocumentRows companyId={documents.companyId} key={index === 0 ? 'quotes' : 'invoices'} records={records as RecordsState} onOpen={onOpen} />
      ))}
      {bothFailed ? (
        <ReadStatus loaded failure={documents.quotes.failure} loading={documents.quotes.loading || documents.invoices.loading} retry={() => (documents.quotes.retry(), documents.invoices.retry())} loadingLabel={drawerTexts.documents.loading} />
      ) : null}
    </>
  );
}

function DocumentRows({ companyId, records, onOpen }: { companyId: string | undefined; records: RecordsState; onOpen: (row: RecordRow) => void }) {
  if (silent(records)) return null;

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

/** Číslo jako v tisku nabídky. Dokud není render, zůstává jen číslo. Storybook bez firmy ukazuje samotné tlačítko. */
function Revision({ companyId, row }: { companyId: string | undefined; row: RecordRow }) {
  const number = row.document?.revision_no;
  if (number === undefined) return null;

  const title = drawerTexts.documents.quote.revision(number);
  const revision = row.document?.pdf_revision_id;
  if (!revision) return <Text style={styles.version}>{title}</Text>;

  return (
    <View style={styles.pdf}>
      {companyId === undefined ? (
        <DocumentPdfAction title={title} busy={false} notice={null} onOpen={() => undefined} />
      ) : (
        <QuotePdf key={revision} companyId={companyId} revision={revision} title={title} />
      )}
    </View>
  );
}

function QuotePdf({ companyId, revision, title }: { companyId: string; revision: string; title: string }) {
  const { open, busy, notice } = useOpenDocumentPdf(companyId, revision, quoteRevisionRequest);

  return <DocumentPdfAction title={title} busy={busy} notice={notice} onOpen={() => void open()} />;
}

const styles = StyleSheet.create({
  heading: { ...typography.sectionTitle, color: colors.text.ink },
  pdf: { paddingHorizontal: spacing.l, paddingBottom: spacing.m },
  version: { ...typography.callout, color: colors.text.inkSoft, paddingHorizontal: spacing.l, paddingBottom: spacing.m },
});
