import { useEffect, useMemo, useState } from 'react';
import { Animated, StyleSheet, useWindowDimensions, View } from 'react-native';
import { plainRun } from '@/ui/conversation/assistantSentence/markup/sentenceMarkup';
import { ArrivingWord, type WordLook } from '@/ui/conversation/assistantSentence/spoken/ArrivingWord';
import { useReduceMotionAnswer } from '@/ui/motion/useReduceMotion';
import { colors, motion, spacing, typography } from '@/ui/theme';
import type { ThoughtWord } from './thoughtWords';
import { useArrivalProgress } from './useFadeIn';

const { thinking: pace } = motion;

/** Slova, která už mají být vidět: čas drží hodiny, řádek odjetý z výřezu se po návratu chytí. */
function useVisibleWords(words: readonly ThoughtWord[]) {
  const [now, setNow] = useState(Date.now);
  const next = words.find((word) => word.at > now)?.at;

  useEffect(() => {
    if (next === undefined) return undefined;
    const timer = setTimeout(() => setNow(Math.max(Date.now(), next)), Math.max(0, next - Date.now()));

    return () => clearTimeout(timer);
  }, [next]);

  return useMemo(() => words.filter((word) => word.at <= now), [now, words]);
}

const thoughtLook: WordLook = { textStyle: { ...typography.callout, color: colors.text.gray }, duration: pace.wordFade, rise: 0 };

type WordsProps = { words: readonly ThoughtWord[]; shown: boolean; still: boolean };

/** Klíč podle pozice v řádku jako ve větě Báry: čas ani slovo nejsou jedinečné. */
function Words({ words, shown, still }: WordsProps) {
  const { fontScale } = useWindowDimensions();

  return (
    <View style={[styles.words, { columnGap: spacing.xxs * fontScale }]}>
      {words.map(({ word }, position) => (
        <ArrivingWord key={`${position}:${word}`} runs={plainRun(word)} shown={shown} still={still} look={thoughtLook} />
      ))}
    </View>
  );
}

type ChangeProps = { current: readonly ThoughtWord[]; previous: readonly ThoughtWord[]; height: number; reduceMotion: boolean | null };

/** Nová myšlenka vyjede zespodu, stará zmizí nahoru (35a, `brRise`). Klíč podle řádku: nová výměna od začátku. */
function LineChange({ current, previous, height, reduceMotion }: ChangeProps) {
  const value = useArrivalProgress(true, pace.lineSwap, reduceMotion);
  const entering = useMemo(() => ({ opacity: value, transform: [{ translateY: value.interpolate({ inputRange: [0, 1], outputRange: [height, 0] }) }] }), [height, value]);
  const leaving = useMemo(
    () => ({
      opacity: value.interpolate({ inputRange: [0, 1], outputRange: [1, 0] }),
      transform: [{ translateY: value.interpolate({ inputRange: [0, 1], outputRange: [0, -height] }) }],
    }),
    [height, value],
  );

  return (
    <>
      {previous.length > 0 ? (
        <Animated.View style={[styles.layer, leaving]}>
          <Words words={previous} shown still />
        </Animated.View>
      ) : null}
      <Animated.View style={[styles.layer, entering]}>
        <Words words={current} shown={reduceMotion !== null} still={reduceMotion === true} />
      </Animated.View>
    </>
  );
}

type Props = { words: readonly ThoughtWord[] };

/**
 * Jeden viditelný řádek šedého textu (35a, 35d). Okno je vysoké jeden řádek i při velkém písmu a stojí
 * dole na posledním řádku: delší myšlenka se zalomí a starší slova odjedou nahoru. Nic se neusekne,
 * celý text je po sbalení v rozbalené stopě a čtečka ho má v popisku řádku.
 */
export function ThoughtLine({ words }: Props) {
  const visible = useVisibleWords(words);
  // Jedna odpověď pro celý řádek, ne za každé slovo.
  const reduceMotion = useReduceMotionAnswer();
  const { fontScale } = useWindowDimensions();
  const height = typography.callout.lineHeight * fontScale;
  const line = visible.at(-1)?.line;
  const current = visible.filter((word) => word.line === line);
  const previous = line === undefined ? [] : visible.filter((word) => word.line === line - 1);

  return (
    <View style={[styles.window, { height }]}>
      {line === undefined ? null : <LineChange key={line} current={current} previous={previous} height={height} reduceMotion={reduceMotion} />}
    </View>
  );
}

const styles = StyleSheet.create({
  window: { overflow: 'hidden' },
  layer: { position: 'absolute', left: 0, right: 0, bottom: 0 },
  words: { flexDirection: 'row', flexWrap: 'wrap' },
});
