import { StyleSheet, Text, View } from 'react-native';
import { monthTitle } from '@/time/calendar/calendarDates';
import { RowGroup } from '@/ui/drawer/rowGroup/RowGroup';
import { useLeaveOnce } from '@/ui/screen/useLeaveOnce';
import { colors, spacing, typography } from '@/ui/theme';
import { drawerTexts } from '../../drawerTexts';
import { RecordList } from '../../records/list/RecordList';
import type { RecordRow } from '../../records/recordSource';
import { RecordListRow } from '../../records/row/RecordListRow';
import { useOpenRecord } from '../../records/row/useOpenRecord';
import type { RecordsState } from '../../records/useRecords';
import type { DrawerSectionContentProps } from '../drawerSection';
import { monthGroups } from './monthGroups';
import { DOCUMENTS_ALL, DOCUMENTS_INVOICES, DOCUMENTS_QUOTES, documentViews, type DocumentsView } from './views/documentViews';

const texts = drawerTexts.documents;

/** Co přihrádka řekne, když v pohledu nic není; pohled „Vše“ má prázdný stav přihrádky. */
const empties: Readonly<Record<DocumentsView, { readonly title: string; readonly message: string }>> = {
  [DOCUMENTS_ALL]: drawerTexts.sections.documents.empty,
  [DOCUMENTS_INVOICES]: texts.emptyInvoices,
  [DOCUMENTS_QUOTES]: texts.emptyQuotes,
};

/** Pohled přihrádky z hodnoty přepínače; hodnota, kterou aplikace nezná, je „Vše“. */
const viewOf = (view: string | null): DocumentsView => (view === DOCUMENTS_INVOICES || view === DOCUMENTS_QUOTES ? view : DOCUMENTS_ALL);

/**
 * Obsah přihrádky Doklady (#292, návrh 11d): faktury a nabídky od nejnovější podle přepínače, s větou o datu pod názvem
 * a stavem úhrady vpravo. Ťuknutí otevře detail podle druhu řádku z registru.
 */
export function DocumentsContent({ companyId, view }: DrawerSectionContentProps) {
  const openDocument = useOpenRecord(companyId, useLeaveOnce());
  const shown = viewOf(view);
  const records = documentViews.useRecords(companyId, shown);

  return <DocumentsList records={records} empty={empties[shown]} onOpen={openDocument} />;
}

type ListProps = { records: RecordsState; empty: { readonly title: string; readonly message: string }; onOpen: (row: RecordRow) => void };

/** Seznam dokladů nad daty odkudkoli (přihrádka, Storybook) v pořadí ze serveru po měsících (návrh 11d); ťuknutí otevře detail dokladu. */
export function DocumentsList({ records, empty, onOpen }: ListProps) {
  return (
    <RecordList records={records} empty={empty} texts={texts}>
      {(rows) => (
        <View style={styles.months}>
          {monthGroups(rows).map(({ month, rows: inMonth }) => (
            <View key={month ?? 'undated'} style={styles.month}>
              {month === null ? null : (
                <Text accessibilityRole="header" style={styles.heading}>
                  {monthTitle(month)}
                </Text>
              )}
              <RowGroup>
                {inMonth.map((row) => (
                  <RecordListRow key={row.address} row={row} onOpen={onOpen} />
                ))}
              </RowGroup>
            </View>
          ))}
        </View>
      )}
    </RecordList>
  );
}

const styles = StyleSheet.create({
  months: { gap: spacing.xl },
  month: { gap: spacing.m },
  heading: { ...typography.sectionTitle, color: colors.text.ink },
});
