import { useEffect, useMemo, useState } from 'react';
import { Animated, Easing, useWindowDimensions } from 'react-native';
import { useReduceMotionAnswer } from '../motion/useReduceMotion';
import { motion } from '../theme';

const [x1, y1, x2, y2] = motion.sheetRise.bezier;

/**
 * Příchod spodního listu: list vyjede zespodu a rozhovor pod ním ztmavne (prototyp Šuplíku,
 * `drUp` a `drFade`). Hraje se jednou, až systém řekne, jestli smí; při „Omezit pohyb“ je list
 * hned na místě a rozhovor hned ztmavlý. Do té doby je list pod okrajem obrazovky.
 */
export function useSheetRise() {
  const { height } = useWindowDimensions();
  const reduceMotion = useReduceMotionAnswer();
  const [values] = useState(() => ({ rise: new Animated.Value(0), scrim: new Animated.Value(0) }));

  useEffect(() => {
    if (reduceMotion === null) return;
    if (reduceMotion) {
      values.rise.setValue(1);
      values.scrim.setValue(1);
      return;
    }
    const rise = Animated.timing(values.rise, { toValue: 1, duration: motion.sheetRise.duration, easing: Easing.bezier(x1, y1, x2, y2), useNativeDriver: true });
    const scrim = Animated.timing(values.scrim, { toValue: 1, duration: motion.scrimFade.duration, easing: Easing.ease, useNativeDriver: true });
    rise.start();
    scrim.start();

    return () => {
      rise.stop();
      scrim.stop();
    };
  }, [reduceMotion, values]);

  return useMemo(
    () => ({ translateY: values.rise.interpolate({ inputRange: [0, 1], outputRange: [height, 0] }), scrimOpacity: values.scrim }),
    [values, height],
  );
}
