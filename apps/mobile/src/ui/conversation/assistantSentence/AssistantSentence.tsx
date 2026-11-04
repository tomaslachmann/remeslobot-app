import { StyleSheet, Text } from 'react-native';
import { colors, typography } from '../../theme';

type Props = {
  /** Jméno Báry, jak si ho řemeslník zvolil. */
  assistantName: string;
  text: string;
};

/**
 * Věta Báry, hlavní hlas rozhovoru (návrh „Věta Báry“): velké písmo bez bubliny, Bára mluví
 * jako člověk, ne jako okno chatu. Čtečka přečte i to, kdo mluví („Bára: …“).
 */
export function AssistantSentence({ assistantName, text }: Props) {
  return (
    <Text accessible accessibilityLabel={`${assistantName}: ${text}`} style={styles.sentence}>
      {text}
    </Text>
  );
}

const styles = StyleSheet.create({ sentence: { ...typography.sentence, color: colors.text.ink } });
