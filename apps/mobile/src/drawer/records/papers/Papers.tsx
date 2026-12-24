import { StyleSheet, Text, View } from 'react-native';
import { OpenPaperPdf } from '@/documents/pdf/OpenPaperPdf';
import { dayOf } from '@/time/calendar/dayOf';
import { ListRow } from '@/ui/drawer/listRow/ListRow';
import { RowGroup } from '@/ui/drawer/rowGroup/RowGroup';
import { colors, spacing, typography } from '@/ui/theme';
import { RecordList } from '../list/RecordList';
import { recordId, type RecordFilters, type RecordRow } from '../recordSource';
import { hasNothingToShow, useRecords, type RecordsState } from '../useRecords';
import { papersTexts as texts } from './papersTexts';

const states: ReadonlyMap<string, string> = new Map(Object.entries(texts.states));

type Props = {
  companyId: string;
  /** Kdy se detail otevřel: data z jiného roku nesou i rok. */
  now: Date;
};

/** Dokumenty zakázky (`filters[job_id]`), nebo člověka (`filters[person_id]`, i u jeho zakázek) výpisem druhu `papers`. */
export function Papers({ companyId, filters, now }: Props & { filters: RecordFilters }) {
  return <PapersList companyId={companyId} now={now} records={useRecords(companyId, 'papers', filters)} />;
}

/**
 * Oddíl „Dokumenty“ v detailu zakázky a člověka (#2286; zakladatel 24. 12.: seznam jen v detailu, žádná vlastní
 * obrazovka): od nejnovějšího název, den vzniku a stav, pod řádkem „Otevřít PDF“ a „Stáhnout jako Word“
 * jako v rozhovoru. Bez dokumentů a během prvního čtení oddíl není vidět; po neúspěchu zůstává i během opakování.
 */
export function PapersList({ companyId, now, records }: Props & { records: RecordsState }) {
  if (hasNothingToShow(records)) return null;

  return (
    <>
      <Text accessibilityRole="header" style={styles.heading}>
        {texts.title}
      </Text>
      {/* `empty` se neukáže: prázdný oddíl se výš vůbec nekreslí. */}
      <RecordList records={records} empty={{ title: texts.title, message: '' }} texts={texts}>
        {(rows) => (
          <RowGroup>
            {rows.map((row) => (
              <PaperRow key={row.address} companyId={companyId} row={row} year={now.getFullYear()} />
            ))}
          </RowGroup>
        )}
      </RecordList>
    </>
  );
}

/** Stav, který aplikace nezná (novější server), řádek nemá. */
function PaperRow({ companyId, row, year }: { companyId: string; row: RecordRow; year: number }) {
  const state = states.get(row.status ?? '');

  return (
    <View>
      <ListRow title={row.title} {...(row.date === null ? {} : { subtitle: dayOf(row.date, year) })} {...(state === undefined ? {} : { trailing: { kind: 'value', text: state } })} />
      <View style={styles.pdf}>
        <OpenPaperPdf companyId={companyId} paperId={recordId(row.address)} title={row.title} />
      </View>
    </View>
  );
}

const styles = StyleSheet.create({
  heading: { ...typography.sectionTitle, color: colors.text.ink },
  pdf: { paddingHorizontal: spacing.l, paddingBottom: spacing.m },
});
