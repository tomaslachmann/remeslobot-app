import { StyleSheet, Text, View } from 'react-native';
import { calendarSizes, colors, radii, spacing, textColorStyle, typography } from '@/ui/theme';
import { SlotLegend, type LegendPerson } from '@/ui/calendar/legend/SlotLegend';
import { slotLookOf, slotOutline, type SlotLookName } from '@/ui/calendar/slotLook/slotLooks';

/** Termín ve sloupci dne: kde začíná a jak je vysoký jako podíl sloupce (0 až 1), u člověka v jeho barvě. */
export type WeekBar = { readonly key: string; readonly top: number; readonly height: number; readonly look: SlotLookName; readonly personId?: string };

/** Den týdne: zkratka, číslo a pruhy termínů. */
export type WeekDay = {
  readonly key: string;
  readonly dayName: string;
  readonly dayNumber: string;
  readonly today: boolean;
  readonly bars: readonly WeekBar[];
};

/** Kolečko čísla dne: dnešek tmavý, ostatní bez podkladu. Mřížka se podle dne nevětví. */
const circles = {
  today: { fill: colors.fill.ink, text: colors.text.onInk },
  other: { fill: null, text: colors.text.ink },
} as const;

/**
 * Týden (návrh 7f, „Co mám tenhle týden?“): sloupec pro každý den, v něm pruhy termínů podle
 * času v barvě člověka, pod tím legenda lidí (`people`) a stavů. Je to obrázek týdne: čtečka ho přeskočí, termíny jmény a časy
 * přečtou řádky dnů pod ním, které skládá blok.
 */
export function WeekGrid({ days, legend, people }: { readonly days: readonly WeekDay[]; readonly legend: readonly SlotLookName[]; readonly people?: readonly LegendPerson[] }) {
  return (
    <View accessibilityElementsHidden importantForAccessibility="no-hide-descendants" style={styles.week}>
      <View style={styles.days}>
        {days.map((day) => {
          const circle = circles[day.today ? 'today' : 'other'];

          return (
            <View key={day.key} style={styles.day}>
              <Text style={styles.dayName}>{day.dayName}</Text>
              <View style={[styles.circle, circle.fill ? { backgroundColor: circle.fill } : null]}>
                <Text style={[styles.dayNumber, textColorStyle(circle.text)]}>{day.dayNumber}</Text>
              </View>
              <View style={styles.column}>
                {day.bars.map((bar) => {
                  const look = slotLookOf(bar.look, bar.personId);

                  return (
                    <View
                      key={bar.key}
                      style={[
                        styles.bar,
                        { top: `${bar.top * 100}%`, height: `${bar.height * 100}%`, backgroundColor: look.fill },
                        slotOutline(look),
                      ]}
                    />
                  );
                })}
              </View>
            </View>
          );
        })}
      </View>
      <SlotLegend looks={legend} people={people} />
    </View>
  );
}

const styles = StyleSheet.create({
  week: { gap: spacing.sm, padding: spacing.l },
  days: { flexDirection: 'row', gap: spacing.xs },
  day: { flex: 1, alignItems: 'center', gap: spacing.xxxs },
  dayName: { ...typography.dayName, color: colors.text.gray },
  circle: {
    minWidth: calendarSizes.weekDayCircle,
    minHeight: calendarSizes.weekDayCircle,
    borderRadius: radii.pill,
    alignItems: 'center',
    justifyContent: 'center',
  },
  dayNumber: typography.itemTitle,
  column: {
    alignSelf: 'stretch',
    height: calendarSizes.weekColumnHeight,
    marginTop: spacing.xs,
    borderRadius: radii.smallTile,
    backgroundColor: colors.fill.surfaceSoft,
  },
  bar: { position: 'absolute', left: calendarSizes.weekBarInset, right: calendarSizes.weekBarInset, borderRadius: calendarSizes.weekBarRadius },
});
