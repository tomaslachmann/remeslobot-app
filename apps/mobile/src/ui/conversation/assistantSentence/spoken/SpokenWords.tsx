import { memo, useEffect, useMemo, useState } from 'react';
import { Animated, Easing, StyleSheet, Text, useWindowDimensions, View } from 'react-native';
import { useReduceMotionAnswer } from '../../../motion/useReduceMotion';
import { colors, motion, sentenceSizes, typography } from '../../../theme';
import { useWordReveal, wordLines } from './wordReveal';

const { sentenceWord: pace } = motion;
const [x1, y1, x2, y2] = motion.arrivalCurve;

type WordProps = { word: string; shown: boolean; still: boolean };

/**
 * Slovo se jednou vynoří zespodu a dosedne přesně na místo. Hýbe se jen obal v nativním vlákně,
 * text se nepřekresluje, takže po dosednutí nic nevibruje. Rozmazání z návrhu se nekreslí.
 */
const Word = memo(function Word({ word, shown, still }: WordProps) {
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
      <Text style={styles.word}>{word}</Text>
    </Animated.View>
  );
});

type Props = { text: string; complete: boolean; onDone?: () => void };

/**
 * Věta Báry po slovech (`sentence` a `brWord` z návrhu, onboarding v sekci 13). Všechna známá
 * slova stojí od začátku na svém místě a postupně se objevují, takže se řádky nepřelévají.
 */
export function SpokenWords({ text, complete, onDone }: Props) {
  const reduceMotion = useReduceMotionAnswer();
  const { fontScale } = useWindowDimensions();
  const lines = useMemo(() => wordLines(text, complete), [text, complete]);
  const words = useMemo(() => lines.flat(), [lines]);
  const visible = useWordReveal(words, complete, reduceMotion, onDone);
  let index = 0;

  return lines.map((line, lineIndex) => (
    <View key={lineIndex} style={[styles.line, { columnGap: sentenceSizes.wordGap * fontScale }]}>
      {line.map((word) => {
        const position = index++;

        return <Word key={`${position}:${word}`} word={word} shown={position < visible} still={reduceMotion === true} />;
      })}
    </View>
  ));
}

const styles = StyleSheet.create({
  line: { flexDirection: 'row', flexWrap: 'wrap', minHeight: typography.sentence.lineHeight },
  word: { ...typography.sentence, color: colors.text.ink },
});
