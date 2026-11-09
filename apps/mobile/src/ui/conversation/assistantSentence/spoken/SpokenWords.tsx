import { useMemo } from 'react';
import { StyleSheet, useWindowDimensions, View } from 'react-native';
import { useReduceMotionAnswer } from '@/ui/motion/useReduceMotion';
import { plainRun } from '@/ui/conversation/assistantSentence/markup/sentenceMarkup';
import { SentenceRow } from '@/ui/conversation/assistantSentence/markup/SentenceRow';
import { colors, motion, sentenceSizes, typography } from '@/ui/theme';
import { ArrivingWord, type WordLook } from './ArrivingWord';
import { useWordReveal, wordLines } from './wordReveal';

const { sentenceWord: pace } = motion;

const sentenceLook: WordLook = { textStyle: { ...typography.sentence, color: colors.text.ink }, duration: pace.duration, rise: typography.sentence.fontSize * pace.riseEm };

type Props = { text: string; complete: boolean; onDone?: () => void };

/**
 * Věta Báry po slovech (`sentence` a `brWord` z návrhu, onboarding v sekci 13). Všechna známá
 * slova stojí od začátku na svém místě a postupně se objevují, takže se řádky nepřelévají.
 */
export function SpokenWords({ text, complete, onDone }: Props) {
  const reduceMotion = useReduceMotionAnswer();
  const { fontScale } = useWindowDimensions();
  const lines = useMemo(() => wordLines(text, complete), [text, complete]);
  const words = useMemo(() => lines.flatMap((line) => line.words.map((word) => word.plain)), [lines]);
  const visible = useWordReveal(words, complete, reduceMotion, onDone);
  const still = reduceMotion === true;
  let index = 0;

  return lines.map((line, lineIndex) => {
    const first = index;

    return (
      // Značka seznamu tempo neřídí, přijde se svým prvním slovem.
      <SentenceRow key={lineIndex} mark={line.mark ? <ArrivingWord runs={plainRun(line.mark.shown)} shown={first < visible} still={still} look={sentenceLook} /> : null}>
        <View style={[styles.words, { columnGap: sentenceSizes.wordGap * fontScale }]}>
          {line.words.map((word) => {
            const position = index++;

            return <ArrivingWord key={`${position}:${word.plain}`} runs={word.runs} shown={position < visible} still={still} look={sentenceLook} />;
          })}
        </View>
      </SentenceRow>
    );
  });
}

const styles = StyleSheet.create({
  words: { flexDirection: 'row', flexWrap: 'wrap' },
});
