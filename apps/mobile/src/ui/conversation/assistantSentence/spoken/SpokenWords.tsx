import { memo, useEffect, useMemo, useState } from 'react';
import { Animated, Easing, StyleSheet, Text, useWindowDimensions, View } from 'react-native';
import { useReduceMotionAnswer } from '@/ui/motion/useReduceMotion';
import { plainRun, sameRuns, type TextRun } from '@/ui/conversation/assistantSentence/markup/sentenceMarkup';
import { Runs } from '@/ui/conversation/assistantSentence/markup/Runs';
import { SentenceRow } from '@/ui/conversation/assistantSentence/markup/SentenceRow';
import { colors, motion, sentenceSizes, typography } from '@/ui/theme';
import { useWordReveal, wordLines } from './wordReveal';

const { sentenceWord: pace } = motion;
const [x1, y1, x2, y2] = motion.arrivalCurve;

type WordProps = { runs: readonly TextRun[]; shown: boolean; still: boolean };

const sameWord = (a: WordProps, b: WordProps) => a.shown === b.shown && a.still === b.still && sameRuns(a.runs, b.runs);

/**
 * Slovo se jednou vynoří zespodu a dosedne přesně na místo. Hýbe se jen obal v nativním vlákně,
 * text se nepřekresluje, takže po dosednutí nic nevibruje. Rozmazání z návrhu se nekreslí.
 */
const Word = memo(function Word({ runs, shown, still }: WordProps) {
  const [arrival] = useState(() => new Animated.Value(0));

  useEffect(() => {
    if (!shown) return undefined;
    if (still) {
      arrival.setValue(1);
      return undefined;
    }
    const animation = Animated.timing(arrival, { toValue: 1, duration: pace.duration, easing: Easing.bezier(x1, y1, x2, y2), useNativeDriver: true });
    animation.start();

    return () => animation.stop();
  }, [arrival, shown, still]);

  const look = useMemo(
    () => ({
      opacity: arrival,
      transform: [{ translateY: arrival.interpolate({ inputRange: [0, 1], outputRange: [typography.sentence.fontSize * pace.riseEm, 0] }) }],
    }),
    [arrival],
  );

  return (
    <Animated.View style={look}>
      <Text style={styles.word}>
        <Runs runs={runs} />
      </Text>
    </Animated.View>
  );
}, sameWord);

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
      <SentenceRow key={lineIndex} mark={line.mark ? <Word runs={plainRun(line.mark.shown)} shown={first < visible} still={still} /> : null}>
        <View style={[styles.words, { columnGap: sentenceSizes.wordGap * fontScale }]}>
          {line.words.map((word) => {
            const position = index++;

            return <Word key={`${position}:${word.plain}`} runs={word.runs} shown={position < visible} still={still} />;
          })}
        </View>
      </SentenceRow>
    );
  });
}

const styles = StyleSheet.create({
  words: { flexDirection: 'row', flexWrap: 'wrap' },
  word: { ...typography.sentence, color: colors.text.ink },
});
