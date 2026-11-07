import { StyleSheet, Text, View } from 'react-native';
import { calendarSizes, colors, outlineWidths, radii, spacing, typography } from '../../theme';
import { SlotLegend } from '../legend/SlotLegend';
import { slotLooks, type SlotLookName } from '../slotLook/slotLooks';

/** Den měsíce: číslo, vzhled podle termínů toho dne (`null` = volno) a den slovy pro čtečku. */
export type MonthDay = { readonly key: string; readonly number: string; readonly look: SlotLookName | null; readonly spoken: string };

type Props = {
  /** Měsíc a rok („Listopad 2026“). */
  title: string;
  /** Zkratky dnů v týdnu od pondělí („po“ až „ne“). */
  weekdays: readonly string[];
  /** Kolik prázdných míst je před prvním dnem (pondělí = 0). */
  leadingBlanks: number;
  days: readonly MonthDay[];
  legend: readonly SlotLookName[];
};

/** Šířka sloupce dne: týden má sedm sloupců. */
const dayWidth = `${100 / 7}%` as const;

/**
 * Měsíc (návrh 7f, „Jak vypadá listopad?“): mřížka dnů od pondělí, den s domluveným termínem
 * plné kolečko, jen s návrhem obrys. Čtečka přečte každý den slovy i se stavem.
 */
export function MonthGrid({ title, weekdays, leadingBlanks, days, legend }: Props) {
  return (
    <View style={styles.month}>
      <Text accessibilityRole="header" style={styles.title}>
        {title}
      </Text>
      <View accessibilityElementsHidden importantForAccessibility="no-hide-descendants" style={styles.row}>
        {weekdays.map((weekday) => (
          <Text key={weekday} style={styles.weekday}>
            {weekday}
          </Text>
        ))}
      </View>
      <View style={styles.row}>
        {Array.from({ length: leadingBlanks }, (_, index) => (
          <View key={`blank-${index}`} style={styles.cell} />
        ))}
        {days.map((day) => {
          const look = day.look === null ? null : slotLooks[day.look];

          return (
            <View key={day.key} accessible accessibilityLabel={day.spoken} style={styles.cell}>
              <View
                style={[
                  styles.circle,
                  look ? { backgroundColor: look.fill } : null,
                  look?.line ? { borderWidth: outlineWidths.pressed, borderColor: look.line } : null,
                ]}
              >
                <Text style={styles.number}>{day.number}</Text>
              </View>
            </View>
          );
        })}
      </View>
      <SlotLegend looks={legend} />
    </View>
  );
}

const styles = StyleSheet.create({
  month: { gap: spacing.sm, padding: spacing.l },
  title: { ...typography.cardTitle, color: colors.text.ink },
  row: { flexDirection: 'row', flexWrap: 'wrap', rowGap: spacing.xs },
  cell: { width: dayWidth, alignItems: 'center' },
  weekday: { ...typography.dayName, width: dayWidth, textAlign: 'center', color: colors.text.gray },
  circle: {
    minWidth: calendarSizes.monthDayCircle,
    minHeight: calendarSizes.monthDayCircle,
    borderRadius: radii.pill,
    alignItems: 'center',
    justifyContent: 'center',
  },
  number: { ...typography.controlSmall, color: colors.text.ink },
});
