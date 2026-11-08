import { useEffect, useState, type ComponentRef, type Ref } from 'react';
import { StyleSheet, Text, View } from 'react-native';
import { colors, typography } from '@/ui/theme';
import { Runs } from './markup/Runs';
import { SentenceRow } from './markup/SentenceRow';
import { heardSentence, sentenceLines } from './markup/sentenceMarkup';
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
  /** Prvek, na který může přejít čtečka. */
  ref?: Ref<ComponentRef<typeof View>> | undefined;
};

/** Věta, která stojí celá. */
function StillSentence({ text }: { text: string }) {
  return sentenceLines(text).map(({ mark, runs }, index) => (
    <SentenceRow key={index} mark={mark ? <Text style={styles.sentence}>{mark.shown}</Text> : null}>
      <Text style={styles.sentence}>
        <Runs runs={runs} />
      </Text>
    </SentenceRow>
  ));
}

/**
 * Věta Báry, hlavní hlas rozhovoru (návrh „Věta Báry“): velké písmo bez bubliny, Bára mluví
 * jako člověk, ne jako okno chatu. Tučné a seznamy z jejího Markdownu se vykreslí, hvězdičky ne
 * (`sentenceMarkup`). Čtečka přečte i to, kdo mluví („Bára: …“), a text bez značek.
 */
export function AssistantSentence({ assistantName, text, spoken, ref }: Props) {
  const [live] = useState(spoken !== undefined);
  const label = `${assistantName}: ${heardSentence(text)}`;
  const onDone = spoken?.complete ? spoken.onDone : undefined;

  useEffect(() => {
    if (!live) onDone?.();
  }, [live, onDone]);

  return (
    <View ref={ref} accessible accessibilityLabel={label}>
      {live ? <SpokenWords text={text} complete={spoken?.complete ?? true} onDone={spoken?.onDone} /> : <StillSentence text={text} />}
    </View>
  );
}

const styles = StyleSheet.create({ sentence: { ...typography.sentence, color: colors.text.ink } });
