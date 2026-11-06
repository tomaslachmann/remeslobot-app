import { useEffect, useState } from 'react';
import { StyleSheet, Text, View } from 'react-native';
import { colors, typography } from '../../theme';
import { SpokenWords } from './spoken/SpokenWords';

type Props = {
  /** Jméno Báry, jak si ho řemeslník zvolil. */
  assistantName: string;
  text: string;
  /**
   * Věta, kterou Bára právě říká: objevuje se po slovech. `complete: false` znamená, že další text
   * teprve chodí ze streamu. Rozhoduje se při objevení, ať se doběhnutá věta nepřeskládá. Věta, která
   * se objevila celá, je dořečená hned.
   */
  spoken?: { complete: boolean; onDone?: () => void } | undefined;
};

/**
 * Věta Báry, hlavní hlas rozhovoru (návrh „Věta Báry“): velké písmo bez bubliny, Bára mluví
 * jako člověk, ne jako okno chatu. Čtečka přečte i to, kdo mluví („Bára: …“).
 */
export function AssistantSentence({ assistantName, text, spoken }: Props) {
  const [live] = useState(spoken !== undefined);
  const label = `${assistantName}: ${text}`;
  const onDone = spoken?.complete ? spoken.onDone : undefined;

  useEffect(() => {
    if (!live) onDone?.();
  }, [live, onDone]);

  return live ? (
    <View accessible accessibilityLabel={label}>
      <SpokenWords text={text} complete={spoken?.complete ?? true} onDone={spoken?.onDone} />
    </View>
  ) : (
    <Text accessible accessibilityLabel={label} style={styles.sentence}>
      {text}
    </Text>
  );
}

const styles = StyleSheet.create({ sentence: { ...typography.sentence, color: colors.text.ink } });
