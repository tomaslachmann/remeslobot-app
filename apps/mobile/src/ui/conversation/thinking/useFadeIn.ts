import { useEffect, useMemo, useState } from 'react';
import { Animated, Easing } from 'react-native';
import { useReduceMotionAnswer } from '@/ui/motion/useReduceMotion';
import { motion } from '@/ui/theme';

const [x1, y1, x2, y2] = motion.arrivalCurve;

/**
 * Průběh jednoho příchodu od 0 do 1: hraje jednou, až systém řekne, že pohyb smí (`reduceMotion`
 * odpověď z `useReduceMotionAnswer` u rodiče). Co nepřichází (`arriving: false`) a s „Omezit pohyb“
 * stojí v cíli hned.
 */
export function useArrivalProgress(arriving: boolean, duration: number, reduceMotion: boolean | null) {
  const [value] = useState(() => new Animated.Value(arriving ? 0 : 1));

  useEffect(() => {
    if (reduceMotion === null) return undefined;
    if (reduceMotion || !arriving) {
      value.setValue(1);
      return undefined;
    }
    const animation = Animated.timing(value, { toValue: 1, duration, easing: Easing.bezier(x1, y1, x2, y2), useNativeDriver: true });
    animation.start();

    return () => animation.stop();
  }, [arriving, duration, reduceMotion, value]);

  return value;
}

/** Řádek přemýšlení jednou vyjede: průhlednost a posun o `rise` zespodu (`brIn`, bez rozmazání). */
export function useFadeIn(arriving: boolean, duration: number, rise: number) {
  const value = useArrivalProgress(arriving, duration, useReduceMotionAnswer());

  return useMemo(() => ({ opacity: value, transform: [{ translateY: value.interpolate({ inputRange: [0, 1], outputRange: [rise, 0] }) }] }), [rise, value]);
}
