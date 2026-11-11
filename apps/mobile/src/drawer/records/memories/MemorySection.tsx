import { StyleSheet, Text, View } from 'react-native';
import { MemoryNote } from '@/ui/drawer/memory/MemoryNote';
import { colors, spacing, typography } from '@/ui/theme';
import { drawerTexts } from '../../drawerTexts';
import { RecordList } from '../list/RecordList';
import type { RecordFilters } from '../recordSource';
import { useRecords, type RecordsState } from '../useRecords';
import { memoryOrigin } from './memoryOrigin';

const texts = drawerTexts.memories;

type Props = {
  /** Paměť z výpisu druhu `memories` (`useMemories`), od nejnovější. */
  records: RecordsState;
  /** Kdy se detail otevřel: podle toho paměť ještě platí, nebo už ne, a data z jiného roku nesou rok. */
  now: Date;
  /** Co Bára řekne, když si nic nepamatuje; bez něj se oddíl bez paměti vůbec neukáže. */
  empty?: { readonly title: string; readonly message: string } | undefined;
};

/**
 * „Co si pamatuju“ (návrh 11b) v detailu člověka i zakázky: co Bára drží, od nejnovějšího, a pod
 * každou větou odkud to ví, kdy si to zapamatovala a dokdy to platí. Prošlou paměť Bára dál drží,
 * ukáže ji s „už neplatí“ stejně jako výpis Šuplíku (zakladatel 11. 11. 2026). Detail, který
 * prázdný stav nemá (zakázka), oddíl ukáže, jen když je co ukázat: ani nadpis, ani načítání.
 */
export function MemorySection({ records, now, empty }: Props) {
  if (empty === undefined && (records.rows === null || records.rows.length === 0)) return null;

  return (
    <>
      <Text accessibilityRole="header" style={styles.heading}>
        {texts.title}
      </Text>
      <RecordList records={records} empty={empty ?? texts.empty} texts={texts}>
        {(rows) => (
          <View style={styles.notes}>
            {rows.map((row) => (
              <MemoryNote key={row.address} text={row.title} origin={memoryOrigin(row, now)} />
            ))}
          </View>
        )}
      </RecordList>
    </>
  );
}

/**
 * Paměť podle filtrů výpisu `memories`: k člověku (`filters[person_id]`, i o jeho zakázkách), nebo
 * k zakázce (`filters[job_id]`, i o jejím zákazníkovi, jak se to Báře u zakázky vybaví). Platí
 * stejná hranice jako pro Báru: zapomenutá ani cizí paměť o řemeslníkovi se neukáže.
 */
export const useMemories = (companyId: string, filters: RecordFilters): RecordsState => useRecords(companyId, 'memories', filters);

const styles = StyleSheet.create({
  heading: { ...typography.sectionTitle, color: colors.text.ink },
  notes: { gap: spacing.m },
});
