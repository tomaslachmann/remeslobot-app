import { StyleSheet, Text, View } from 'react-native';
import { RowGroup } from '@/ui/drawer/rowGroup/RowGroup';
import { colors, spacing, typography } from '@/ui/theme';
import { drawerTexts } from '../../drawerTexts';
import type { NotebookEntry, NotebookListData } from './NotebookContent';
import { NotebookEntryRow } from './NotebookEntryRow';
import { notebookTexts } from './notebookTexts';

type Props = {
  readonly list: NotebookListData;
  /** Adresa věci, jejíž změna právě běží. */
  readonly running: string | null;
  readonly onChange: (entry: NotebookEntry) => void;
};

/**
 * Jeden seznam Zápisníku: jeho jméno z dat s počtem otevřených věcí, pod ním otevřené věci a pod nadpisem „Hotovo“
 * odškrtnuté, obojí v pořadí od serveru. Počet hotových je celkový v seznamu, přihrádka jich ukáže jen nejnovější.
 */
export function NotebookList({ list: { name, open_count, done_count, entries }, running, onChange }: Props) {
  const open = entries.filter(({ state }) => state === 'open');
  const done = entries.filter(({ state }) => state === 'done');

  return (
    <View style={styles.list}>
      <Text accessibilityRole="header" style={styles.heading}>
        {drawerTexts.counted(name, open_count > 0 ? open_count : null)}
      </Text>
      <Rows entries={open} running={running} onChange={onChange} />
      {done.length === 0 ? null : (
        <>
          <Text accessibilityRole="header" style={styles.doneHeading}>
            {drawerTexts.counted(notebookTexts.done, done_count)}
          </Text>
          <Rows entries={done} running={running} onChange={onChange} />
        </>
      )}
    </View>
  );
}

function Rows({ entries, running, onChange }: { entries: readonly NotebookEntry[]; running: string | null; onChange: (entry: NotebookEntry) => void }) {
  return entries.length === 0 ? null : (
    <RowGroup>
      {entries.map((entry) => (
        <NotebookEntryRow key={entry.entry} entry={entry} disabled={running === entry.entry} onPress={() => onChange(entry)} />
      ))}
    </RowGroup>
  );
}

const styles = StyleSheet.create({
  list: { gap: spacing.s },
  heading: { ...typography.sectionTitle, color: colors.text.ink },
  doneHeading: { ...typography.footnote, color: colors.text.gray, marginTop: spacing.s },
});
