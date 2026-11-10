import { StyleSheet, Text, View } from 'react-native';
import { MemoryNote } from '@/ui/drawer/memory/MemoryNote';
import { colors, spacing, typography } from '@/ui/theme';
import { drawerTexts } from '../../../drawerTexts';
import { RecordList } from '../../../records/list/RecordList';
import type { RecordRow } from '../../../records/recordSource';
import { useRecords, type RecordsState } from '../../../records/useRecords';
import { dayOf } from '../../jobs/detail/jobDates';

const texts = drawerTexts.people.detail.memories;

/**
 * „Co si pamatuju“ u člověka (návrh 11b): co Bára o člověku a jeho zakázkách drží, od nejnovějšího
 * (`records` z `usePersonMemories`). Pod každou větou je odkud to Bára ví a kdy si to zapamatovala.
 */
export function PersonMemories({ records, year }: { records: RecordsState; year: number }) {
  return (
    <>
      <Text accessibilityRole="header" style={styles.heading}>
        {texts.title}
      </Text>
      <RecordList records={records} empty={texts.empty} texts={texts}>
        {(rows) => (
          <View style={styles.notes}>
            {rows.map((row) => (
              <MemoryNote key={row.address} text={row.title} origin={originOf(row, year)} />
            ))}
          </View>
        )}
      </RecordList>
    </>
  );
}

/** Odkud to Bára ví a kdy („z hovoru 29. 10.“); slovo k původu je z výčtu kontraktu, původ od novějšího serveru slovo nemá a zbude jen den. */
function originOf({ origin, date }: RecordRow, year: number): string {
  const word: string | undefined = origin === null ? undefined : texts.origin[origin];

  return [word, date === null ? undefined : dayOf(date, year)].filter((part) => part !== undefined).join(' ');
}

const styles = StyleSheet.create({
  heading: { ...typography.sectionTitle, color: colors.text.ink },
  notes: { gap: spacing.m },
});

/**
 * Paměť o člověku `personId` z druhu paměti filtrem člověka (`memories`, `person_id`), takže platí
 * stejná hranice jako pro Báru: zapomenutá ani cizí paměť o řemeslníkovi se neukáže.
 */
export const usePersonMemories = (companyId: string, personId: string): RecordsState => useRecords(companyId, 'memories', { 'filters[person_id]': personId });
