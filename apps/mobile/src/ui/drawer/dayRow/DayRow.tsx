import { Pressable, StyleSheet, Text, View } from 'react-native';
import { Icon } from '@/ui/icon/Icon';
import { DateTile } from '@/ui/calendar/dateTile/DateTile';
import type { DayLookName } from '@/ui/calendar/dateTile/dayLooks';
import { colors, drawerSizes, minimumTouchTarget, spacing, typography } from '@/ui/theme';

type Props = {
  /** Dnešek, nebo dřívější den. */
  when: DayLookName;
  /** Zkratka dne v dlaždici („ČT“). */
  dayName: string;
  /** Den v měsíci v dlaždici („29“). */
  dayNumber: string;
  /** Datum pro čtečku celými slovy („čtvrtek 29. října“). */
  spokenDate: string;
  /** Nadpis dne („Dnes · 11 věcí“). */
  title: string;
  /** Shrnutí dne jednou větou; den bez něj má jen nadpis. */
  summary?: string;
  /** Ťuknutí otevře den. Bez něj řádek není tlačítko a nemá šipku: jen se čte. */
  onPress?: () => void;
};

/**
 * Řádek dne (návrh „Řádek dne“): den jako dlaždice s datem, nadpis, shrnutí dne jednou větou
 * a šipka. Ťukne se na celý řádek; čtečka přečte datum slovy, nadpis a shrnutí, když je. Řádek,
 * který zatím nemá kam vést, je jen čitelný prvek: bez role tlačítka a bez šipky.
 */
export function DayRow({ when, dayName, dayNumber, spokenDate, title, summary, onPress }: Props) {
  const label = summary === undefined ? `${spokenDate}, ${title}` : `${spokenDate}, ${title}, ${summary}`;
  const content = (
    <>
      <DateTile when={when} label={dayName} number={dayNumber} />
      <View style={styles.texts}>
        <Text style={styles.title}>{title}</Text>
        {summary === undefined ? null : <Text style={styles.summary}>{summary}</Text>}
      </View>
    </>
  );

  if (!onPress) {
    return (
      <View accessible accessibilityLabel={label} style={styles.row}>
        {content}
      </View>
    );
  }

  return (
    <Pressable accessible accessibilityRole="button" accessibilityLabel={label} onPress={onPress} style={styles.row}>
      {content}
      <Icon name="chevron" size={drawerSizes.chevronSize} tint={colors.text.gray} />
    </Pressable>
  );
}

const styles = StyleSheet.create({
  row: {
    minHeight: minimumTouchTarget,
    flexDirection: 'row',
    alignItems: 'center',
    gap: spacing.ml,
    paddingVertical: spacing.ml,
    paddingHorizontal: spacing.l,
  },
  texts: { flex: 1 },
  title: { ...typography.calloutStrong, color: colors.text.ink },
  summary: { ...typography.footnote, color: colors.text.gray },
});
