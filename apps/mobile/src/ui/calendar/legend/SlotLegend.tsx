import { StyleSheet, Text, View } from 'react-native';
import { calendarSizes, colors, spacing, typography } from '@/ui/theme';
import { slotLooks, slotOutline, type SlotLookName } from '@/ui/calendar/slotLook/slotLooks';

/**
 * Legenda pod týdnem a měsícem (návrh 7f): čtvereček vzhledu a slovo stavu. Čtečka ji
 * přeskočí, stav řekne každý den sám.
 */
export function SlotLegend({ looks }: { readonly looks: readonly SlotLookName[] }) {
  return (
    <View accessibilityElementsHidden importantForAccessibility="no-hide-descendants" style={styles.legend}>
      {looks.map((name) => {
        const look = slotLooks[name];

        return (
          <View key={name} style={styles.item}>
            <View style={[styles.swatch, { backgroundColor: look.fill }, slotOutline(look)]} />
            <Text style={styles.word}>{look.word}</Text>
          </View>
        );
      })}
    </View>
  );
}

const styles = StyleSheet.create({
  legend: { flexDirection: 'row', flexWrap: 'wrap', gap: spacing.ml },
  item: { flexDirection: 'row', alignItems: 'center', gap: spacing.xs },
  swatch: { width: calendarSizes.legendSwatch, height: calendarSizes.legendSwatch, borderRadius: calendarSizes.legendSwatchRadius },
  word: { ...typography.note, color: colors.text.gray },
});
