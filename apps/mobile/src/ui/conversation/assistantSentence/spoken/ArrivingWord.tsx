import { memo, useEffect, useMemo, useState } from 'react';
import { Animated, Easing, Text, type TextStyle } from 'react-native';
import { Runs } from '@/ui/conversation/assistantSentence/markup/Runs';
import { sameRuns, type TextRun } from '@/ui/conversation/assistantSentence/markup/sentenceMarkup';
import { motion } from '@/ui/theme';

const [x1, y1, x2, y2] = motion.arrivalCurve;

/** Vzhled slova: písmo, jak dlouho se vynořuje a o kolik zespodu. Konstanta u volajícího. */
export type WordLook = { readonly textStyle: TextStyle; readonly duration: number; readonly rise: number };

type Props = { runs: readonly TextRun[]; shown: boolean; still: boolean; look: WordLook };

const sameWord = (a: Props, b: Props) => a.shown === b.shown && a.still === b.still && a.look === b.look && sameRuns(a.runs, b.runs);

/**
 * Slovo se jednou vynoří zespodu a dosedne přesně na místo. Hýbe se jen obal v nativním vlákně,
 * text se nepřekresluje, takže po dosednutí nic nevibruje. Rozmazání z návrhu se nekreslí.
 */
export const ArrivingWord = memo(function ArrivingWord({ runs, shown, still, look }: Props) {
  // Slovo, které už stojí, je vidět od prvního vykreslení: efekt přijde o snímek později.
  const [arrival] = useState(() => new Animated.Value(shown && still ? 1 : 0));

  useEffect(() => {
    if (!shown) return undefined;
    if (still) {
      arrival.setValue(1);
      return undefined;
    }
    const animation = Animated.timing(arrival, { toValue: 1, duration: look.duration, easing: Easing.bezier(x1, y1, x2, y2), useNativeDriver: true });
    animation.start();

    return () => animation.stop();
  }, [arrival, look.duration, shown, still]);

  const arriving = useMemo(
    () => ({ opacity: arrival, transform: [{ translateY: arrival.interpolate({ inputRange: [0, 1], outputRange: [look.rise, 0] }) }] }),
    [arrival, look.rise],
  );

  return (
    <Animated.View style={arriving}>
      <Text style={look.textStyle}>
        <Runs runs={runs} />
      </Text>
    </Animated.View>
  );
}, sameWord);
