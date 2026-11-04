import { useEffect, useMemo, useRef, useState } from 'react';
import { Animated, Easing } from 'react-native';
import { useReduceMotionAnswer } from '../../../motion/useReduceMotion';
import { motion } from '../../../theme';

const { widgetArrival: pop, widgetGlow: glow } = motion;

/**
 * Příchod widgetu (návrh „Stav · příchod (záře)“): karta jednou vyjede zespodu a zazáří. Hraje
 * jednou, až systém řekne, že pohyb smí; s „Omezit pohyb“ karta rovnou stojí na místě bez
 * záře a zapnutí za běhu animaci zastaví v klidu. Jen `opacity` a `transform` v nativním
 * vlákně (`useNativeDriver`). Widget, který nepřichází (starší v rozhovoru), stojí v klidu hned.
 */
export function useArrival(arriving: boolean) {
  const reduceMotion = useReduceMotionAnswer();
  const [values] = useState(() => ({ pop: new Animated.Value(arriving ? 0 : 1), glow: new Animated.Value(0) }));
  const played = useRef(!arriving);

  useEffect(() => {
    if (reduceMotion === null) return undefined;
    if (reduceMotion || played.current) {
      values.pop.setValue(1);
      values.glow.setValue(0);
      return undefined;
    }
    played.current = true;
    const [x1, y1, x2, y2] = motion.arrivalCurve;
    const animations = [
      Animated.timing(values.pop, { toValue: 1, duration: pop.duration, easing: Easing.bezier(x1, y1, x2, y2), useNativeDriver: true }),
      Animated.timing(values.glow, { toValue: 1, duration: glow.duration, easing: Easing.inOut(Easing.ease), useNativeDriver: true }),
    ];
    animations.forEach((animation) => animation.start());

    return () => animations.forEach((animation) => animation.stop());
  }, [reduceMotion, values]);

  return useMemo(
    () => ({
      card: {
        opacity: values.pop.interpolate({ inputRange: [0, pop.visibleAt], outputRange: [0, 1], extrapolate: 'clamp' }),
        transform: [
          { translateY: values.pop.interpolate({ inputRange: [0, 1], outputRange: [pop.rise, 0] }) },
          { scale: values.pop.interpolate({ inputRange: [0, 1], outputRange: [pop.scale, 1] }) },
        ],
      },
      glow: { opacity: values.glow.interpolate({ inputRange: [0, glow.peakAt, 1], outputRange: [0, 1, 0] }) },
    }),
    [values],
  );
}
