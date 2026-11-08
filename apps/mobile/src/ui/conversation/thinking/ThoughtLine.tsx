import { useEffect, useMemo, useState } from 'react';
import { Animated, StyleSheet, Text, useWindowDimensions, View } from 'react-native';
import { colors, motion, spacing, typography } from '@/ui/theme';
import type { ThoughtWord } from './thoughtWords';
import { useArrivalProgress, useFadeIn } from './useFadeIn';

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

/** Slovo jednou vyjede (`brIn .9s`). Co už stálo na předchozím řádku, nepřichází znovu. */
function Word({ word, arriving }: { word: string; arriving: boolean }) {
  const arrival = useFadeIn(arriving, pace.wordFade, 0);

  return (
    <Animated.View style={arrival}>
      <Text style={styles.word}>{word}</Text>
    </Animated.View>
  );
}

function Words({ words, arriving }: { words: readonly ThoughtWord[]; arriving: boolean }) {
  const { fontScale } = useWindowDimensions();

  return (
    <View style={[styles.words, { columnGap: spacing.xxs * fontScale }]}>
      {words.map(({ word, at }) => (
        <Word key={`${at}:${word}`} word={word} arriving={arriving} />
      ))}
    </View>
  );
}

type ChangeProps = { current: readonly ThoughtWord[]; previous: readonly ThoughtWord[]; height: number };

/** Nová myšlenka vyjede zespodu, stará zmizí nahoru (35a, `brRise`). Klíč podle řádku: nová výměna od začátku. */
function LineChange({ current, previous, height }: ChangeProps) {
  const value = useArrivalProgress(true, pace.lineSwap);

  const entering = { opacity: value, transform: [{ translateY: value.interpolate({ inputRange: [0, 1], outputRange: [height, 0] }) }] };
  const leaving = {
    opacity: value.interpolate({ inputRange: [0, 1], outputRange: [1, 0] }),
    transform: [{ translateY: value.interpolate({ inputRange: [0, 1], outputRange: [0, -height] }) }],
  };

  return (
    <>
      {previous.length > 0 ? (
        <Animated.View style={[styles.layer, leaving]}>
          <Words words={previous} arriving={false} />
        </Animated.View>
      ) : null}
      <Animated.View style={[styles.layer, entering]}>
        <Words words={current} arriving />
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
  const { fontScale } = useWindowDimensions();
  const height = typography.callout.lineHeight * fontScale;
  const line = visible.at(-1)?.line;
  const current = visible.filter((word) => word.line === line);
  const previous = line === undefined ? [] : visible.filter((word) => word.line === line - 1);

  return (
    <View style={[styles.window, { height }]}>
      {line === undefined ? null : <LineChange key={line} current={current} previous={previous} height={height} />}
    </View>
  );
}

const styles = StyleSheet.create({
  window: { overflow: 'hidden' },
  layer: { position: 'absolute', left: 0, right: 0, bottom: 0 },
  words: { flexDirection: 'row', flexWrap: 'wrap' },
  word: { ...typography.callout, color: colors.text.gray },
});
