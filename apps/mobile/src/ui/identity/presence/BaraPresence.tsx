import { StyleSheet, Text, View } from 'react-native';
import { colors, spacing, textColorStyle, typography } from '@/ui/theme';
import { useAssistant } from '@/ui/identity/assistant/assistantIdentity';
import { Orb } from '@/ui/identity/orb/Orb';
import { orbStates, type OrbState } from '@/ui/identity/orb/orbStates';
import { CHROME_MAX_FONT_SCALE } from '@/ui/accessibility/useLargeText';

type Props = {
  state: OrbState;
  /** Slovo místo slova stavu („jsi pryč do pátku“, návrh 26b); jen když Bára mlčí, jinak stav slovo má vždy. */
  restingWord?: string;
};

/**
 * Parťák se stavem (návrh 8c): koule 40, jméno a slovo stavu inkoustem. Stav má vždy slovo, koule ho
 * jen podtrhne (8b, pravidlo 3). Čtečka přečte „Bára, mluví“ jako jeden prvek. Jméno je jméno parťáka
 * firmy (#457, `useAssistant`); soubor a komponentu přejmenuje díl B2 spolu s `baraState` v hlavičce.
 */
export function BaraPresence({ state, restingWord }: Props) {
  const { name } = useAssistant();
  const look = orbStates[state];
  const word = state === 'silent' && restingWord !== undefined ? restingWord : look.word;

  return (
    <View accessible accessibilityLabel={`${name}, ${word}`} style={styles.row}>
      {/* Koule je pro čtečku skrytá: „Bára, mluví“ přečte celý řádek jednou (TalkBack). */}
      <View accessibilityElementsHidden importantForAccessibility="no-hide-descendants">
        <Orb size="small" state={state} />
      </View>
      <View style={styles.words}>
        <Text maxFontSizeMultiplier={CHROME_MAX_FONT_SCALE} style={styles.name}>{name}</Text>
        <Text maxFontSizeMultiplier={CHROME_MAX_FONT_SCALE} style={styles.word}>{word}</Text>
      </View>
    </View>
  );
}

const styles = StyleSheet.create({
  row: { flexDirection: 'row', alignItems: 'center', gap: spacing.sm },
  words: { flexShrink: 1 },
  name: { ...typography.calloutStrong, ...textColorStyle(colors.text.ink) },
  word: { ...typography.caption, ...textColorStyle(colors.text.ink) },
});
