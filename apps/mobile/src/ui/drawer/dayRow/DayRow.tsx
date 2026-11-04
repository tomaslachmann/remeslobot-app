import { Pressable, StyleSheet, Text, View } from 'react-native';
import { Icon } from '../../icon/Icon';
import { colors, drawerSizes, minimumTouchTarget, radii, spacing, textColorStyle, typography } from '../../theme';
import { dayLooks, type DayLookName } from './dayLooks';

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
  /** Shrnutí dne jednou větou. */
  summary: string;
  onPress: () => void;
};

/**
 * Řádek dne (návrh „Řádek dne“): den jako dlaždice s datem, nadpis, shrnutí dne jednou větou
 * a šipka. Ťukne se na celý řádek; čtečka přečte datum slovy, nadpis a shrnutí.
 */
export function DayRow({ when, dayName, dayNumber, spokenDate, title, summary, onPress }: Props) {
  const look = dayLooks[when];

  return (
    <Pressable accessible accessibilityRole="button" accessibilityLabel={`${spokenDate}, ${title}, ${summary}`} onPress={onPress} style={styles.row}>
      <View style={[styles.date, { backgroundColor: look.background }]}>
        <Text style={[styles.dayName, textColorStyle(look.dayName)]}>{dayName}</Text>
        <Text style={[styles.dayNumber, textColorStyle(look.dayNumber)]}>{dayNumber}</Text>
      </View>
      <View style={styles.texts}>
        <Text style={styles.title}>{title}</Text>
        <Text style={styles.summary}>{summary}</Text>
      </View>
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
  date: {
    minWidth: drawerSizes.dayTile.width,
    minHeight: drawerSizes.dayTile.height,
    paddingHorizontal: spacing.xxs,
    borderRadius: radii.tile,
    alignItems: 'center',
    justifyContent: 'center',
  },
  dayName: typography.dayName,
  dayNumber: typography.dayNumber,
  texts: { flex: 1 },
  title: { ...typography.calloutStrong, color: colors.text.ink },
  summary: { ...typography.footnote, color: colors.text.gray },
});
