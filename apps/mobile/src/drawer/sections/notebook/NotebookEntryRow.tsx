import { Pressable, StyleSheet, Text, View } from 'react-native';
import { CheckboxBox } from '@/ui/controls/checkbox/CheckboxBox';
import { colors, minimumTouchTarget, opacity, spacing, typography } from '@/ui/theme';
import type { NotebookEntry } from './NotebookContent';
import { notebookTexts } from './notebookTexts';

type Props = {
  readonly entry: NotebookEntry;
  /** Změna věci právě běží: ťuknutí nic nepošle. */
  readonly disabled: boolean;
  readonly onPress: () => void;
};

/** Druhá řádka věci: množství s jednotkou a zakázka, ze které věc je; bez obojího žádná. */
const detailOf = ({ amount, job_title }: NotebookEntry) => [amount, job_title].filter((part) => part !== null).join(' · ');

/**
 * Jedna věc Zápisníku jako zaškrtávátko přes celou šířku řádku: ťuknutí odškrtne otevřenou a vrátí odškrtnutou.
 * Čtečka ji čte jako jeden prvek (text, množství, zakázka) se stavem zaškrtnutí.
 */
export function NotebookEntryRow({ entry, disabled, onPress }: Props) {
  const done = entry.state === 'done';
  const detail = detailOf(entry);

  return (
    <Pressable
      accessible
      accessibilityRole="checkbox"
      accessibilityLabel={[entry.text, detail].filter((part) => part !== '').join(', ')}
      accessibilityHint={done ? notebookTexts.hint.reopen : notebookTexts.hint.markDone}
      accessibilityState={{ checked: done, disabled }}
      disabled={disabled}
      onPress={onPress}
      style={[styles.row, disabled && styles.disabled]}
    >
      <CheckboxBox checked={done} />
      <View style={styles.texts}>
        <Text style={[styles.title, done && styles.done]}>{entry.text}</Text>
        {detail === '' ? null : <Text style={styles.detail}>{detail}</Text>}
      </View>
    </Pressable>
  );
}

const styles = StyleSheet.create({
  row: { minHeight: minimumTouchTarget, flexDirection: 'row', alignItems: 'center', gap: spacing.m, paddingHorizontal: spacing.l, paddingVertical: spacing.m },
  texts: { flex: 1, minWidth: 0 },
  title: { ...typography.calloutStrong, color: colors.text.ink },
  done: { color: colors.text.gray, textDecorationLine: 'line-through' },
  detail: { ...typography.footnote, color: colors.text.gray },
  disabled: { opacity: opacity.disabled },
});
