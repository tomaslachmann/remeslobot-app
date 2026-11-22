import { StyleSheet, Text, View } from 'react-native';
import { calendarSizes, colors, spacing, typography } from '@/ui/theme';
import { slotLookOf, slotOutline, type SlotLook, type SlotLookName } from '@/ui/calendar/slotLook/slotLooks';

/** Člověk v legendě: jeho ID dá barvu, jméno je popisek („Svoboda“). */
export type LegendPerson = { readonly id: string; readonly name: string };

/**
 * Legenda pod týdnem a měsícem (návrh 7f): nejdřív lidé, čtvereček v barvě člověka a jméno,
 * pak čtvereček vzhledu a slovo stavu („návrh“). Čtečka ji přeskočí, stav i jméno řekne
 * každý den sám.
 */
export function SlotLegend({ looks, people = [] }: { readonly looks: readonly SlotLookName[]; readonly people?: readonly LegendPerson[] }) {
  const items: { readonly key: string; readonly look: SlotLook; readonly label: string }[] = [
    ...people.map((person) => ({ key: `person:${person.id}`, look: slotLookOf('agreed', person.id), label: person.name })),
    ...looks.map((name) => ({ key: name, look: slotLookOf(name), label: slotLookOf(name).word })),
  ];

  return (
    <View accessibilityElementsHidden importantForAccessibility="no-hide-descendants" style={styles.legend}>
      {items.map(({ key, look, label }) => (
        <View key={key} style={styles.item}>
          <View style={[styles.swatch, { backgroundColor: look.fill }, slotOutline(look)]} />
          <Text style={styles.word}>{label}</Text>
        </View>
      ))}
    </View>
  );
}

const styles = StyleSheet.create({
  legend: { flexDirection: 'row', flexWrap: 'wrap', gap: spacing.ml },
  item: { flexDirection: 'row', alignItems: 'center', gap: spacing.xs },
  swatch: { width: calendarSizes.legendSwatch, height: calendarSizes.legendSwatch, borderRadius: calendarSizes.legendSwatchRadius },
  word: { ...typography.note, color: colors.text.gray },
});
