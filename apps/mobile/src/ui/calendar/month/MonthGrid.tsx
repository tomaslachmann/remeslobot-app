import { Pressable, StyleSheet, Text, View } from 'react-native';
import { calendarSizes, colors, minimumTouchTarget, radii, spacing, typography } from '@/ui/theme';
import { slotLookOf, slotOutline, type SlotLookName } from '@/ui/calendar/slotLook/slotLooks';
import { monthWeeks } from './monthWeeks';

/**
 * Den měsíce: číslo, vzhled podle termínů toho dne (`null` = bez termínů), u člověka v jeho barvě,
 * a den větou pro čtečku; vybraný den (`selected`, rozbalený seznam jeho termínů) má tmavý kroužek a čtečka ho čte jako rozbalený. Den s `onPress` je tlačítko s plochou aspoň 44 (detail termínu, #606).
 */
export type MonthDay = { readonly key: string; readonly number: string; readonly look: SlotLookName | null; readonly personId?: string; readonly spoken: string; readonly onPress?: () => void; readonly hint?: string; readonly selected?: boolean };

/** Číslo dne je v kruhu o 34 bodech: větší písmo než 1,3násobek by dvojciferné číslo zalomilo nebo kruh roztáhlo přes sousední dny; zvětšuje se hlavně plocha dne. */
const DAY_NUMBER_MAX_FONT_SCALE = 1.3;

const hidden = { accessibilityElementsHidden: true, importantForAccessibility: 'no-hide-descendants' } as const;

/**
 * Co z mřížky přečte čtečka: každý den (věta pod mřížkou jen popisuje kolečka), nebo u prázdného
 * měsíce jen větu, ať nečte dokola třicetkrát totéž. Mřížka se podle toho nevětví.
 */
const readers = {
  days: { days: {}, note: hidden },
  note: { days: hidden, note: {} },
} as const;

type Props = {
  /** Měsíc a rok („Listopad 2026“). */
  title: string;
  /** Zkratky dnů v týdnu od pondělí („po“ až „ne“). */
  weekdays: readonly string[];
  /** Kolik prázdných míst je před prvním dnem (pondělí = 0). */
  leadingBlanks: number;
  days: readonly MonthDay[];
  /** Věta pod mřížkou (co znamenají kolečka, nebo že v měsíci nic není). */
  note: string;
  reader: keyof typeof readers;
};

/**
 * Měsíc (návrh 7f, „Jak vypadá listopad?“): mřížka dnů od pondělí, den s domluveným termínem
 * plné kolečko, jen s návrhem obrys, obojí v barvě člověka, pod ní věta. Čtečka čte po týdnech jako oko.
 */
export function MonthGrid({ title, weekdays, leadingBlanks, days, note, reader }: Props) {
  return (
    <View style={styles.month}>
      <Text accessibilityRole="header" style={styles.title}>
        {title}
      </Text>
      <View accessibilityElementsHidden importantForAccessibility="no-hide-descendants" style={styles.week}>
        {weekdays.map((weekday) => (
          <Text key={weekday} style={styles.weekday}>
            {weekday}
          </Text>
        ))}
      </View>
      <View {...readers[reader].days} style={styles.weeks}>
        {monthWeeks(leadingBlanks, days).map((week, weekIndex) => (
          <View key={weekIndex} style={styles.week}>
            {week.map((day, place) => {
              const look = day?.look ? slotLookOf(day.look, day.personId) : null;

              return day ? (
                <Pressable
                  key={day.key}
                  accessible
                  accessibilityRole={day.onPress ? 'button' : undefined}
                  accessibilityLabel={day.spoken}
                  accessibilityHint={day.onPress ? day.hint : undefined}
                  accessibilityState={day.selected === undefined ? undefined : { expanded: day.selected }}
                  onPress={day.onPress}
                  style={styles.cell}
                >
                  <View style={[styles.circle, look ? { backgroundColor: look.fill } : null, look ? slotOutline(look) : null, day.selected ? styles.selected : null]}>
                    <Text adjustsFontSizeToFit numberOfLines={1} maxFontSizeMultiplier={DAY_NUMBER_MAX_FONT_SCALE} style={styles.number}>{day.number}</Text>
                  </View>
                </Pressable>
              ) : (
                <View key={`blank-${place}`} style={styles.cell} />
              );
            })}
          </View>
        ))}
      </View>
      <Text {...readers[reader].note} style={styles.note}>
        {note}
      </Text>
    </View>
  );
}

const styles = StyleSheet.create({
  month: { gap: spacing.sm, padding: spacing.l },
  title: { ...typography.cardTitle, color: colors.text.ink },
  weeks: { gap: spacing.xs },
  week: { flexDirection: 'row' },
  cell: { flex: 1, alignItems: 'center', justifyContent: 'center', minHeight: minimumTouchTarget },
  weekday: { ...typography.dayName, flex: 1, textAlign: 'center', color: colors.text.gray },
  circle: {
    minWidth: calendarSizes.monthDayCircle,
    minHeight: calendarSizes.monthDayCircle,
    borderRadius: radii.pill,
    alignItems: 'center',
    justifyContent: 'center',
  },
  selected: { borderWidth: 2, borderColor: colors.text.ink },
  number: { ...typography.controlSmall, color: colors.text.ink },
  note: { ...typography.note, color: colors.text.gray },
});
