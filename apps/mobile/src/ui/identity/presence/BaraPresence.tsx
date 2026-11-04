import { StyleSheet, Text, View } from 'react-native';
import { colors, spacing, typography } from '../../theme';
import { Orb } from '../orb/Orb';
import { orbStates, type OrbState } from '../orb/orbStates';

type Props = { state: OrbState };

/**
 * Bára se stavem (návrh 8c): koule 40, jméno a slovo stavu. Stav má vždy slovo, koule ho
 * jen podtrhne (8b, pravidlo 3). Čtečka přečte „Bára, mluví“ jako jeden prvek.
 */
export function BaraPresence({ state }: Props) {
  const look = orbStates[state];

  return (
    <View accessible accessibilityLabel={`Bára, ${look.word}`} style={styles.row}>
      <Orb size="small" state={state} />
      <View>
        <Text style={styles.name}>Bára</Text>
        <Text style={[styles.word, { color: look.foreground }]}>{look.word}</Text>
      </View>
    </View>
  );
}

const styles = StyleSheet.create({
  row: { flexDirection: 'row', alignItems: 'center', gap: spacing.sm },
  name: { ...typography.calloutStrong, color: colors.text.ink },
  word: typography.caption,
});
