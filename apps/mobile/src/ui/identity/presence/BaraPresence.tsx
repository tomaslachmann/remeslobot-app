import { StyleSheet, Text, View } from 'react-native';
import { colors, spacing, textColorStyle, typography } from '@/ui/theme';
import { Orb } from '@/ui/identity/orb/Orb';
import { orbStates, type OrbState } from '@/ui/identity/orb/orbStates';

type Props = { state: OrbState };

/**
 * Bára se stavem (návrh 8c): koule 40, jméno a slovo stavu inkoustem. Stav má vždy slovo, koule ho
 * jen podtrhne (8b, pravidlo 3). Čtečka přečte „Bára, mluví“ jako jeden prvek.
 */
export function BaraPresence({ state }: Props) {
  const look = orbStates[state];

  return (
    <View accessible accessibilityLabel={`Bára, ${look.word}`} style={styles.row}>
      {/* Koule je pro čtečku skrytá: „Bára, mluví“ přečte celý řádek jednou (TalkBack). */}
      <View accessibilityElementsHidden importantForAccessibility="no-hide-descendants">
        <Orb size="small" state={state} />
      </View>
      <View>
        <Text style={styles.name}>Bára</Text>
        <Text style={styles.word}>{look.word}</Text>
      </View>
    </View>
  );
}

const styles = StyleSheet.create({
  row: { flexDirection: 'row', alignItems: 'center', gap: spacing.sm },
  name: { ...typography.calloutStrong, ...textColorStyle(colors.text.ink) },
  word: { ...typography.caption, ...textColorStyle(colors.text.ink) },
});
