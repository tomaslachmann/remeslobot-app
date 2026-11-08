import { useEffect, useMemo, useState } from 'react';
import { Animated, Easing } from 'react-native';
import { useLoop } from '@/ui/motion/useLoop';
import { motion } from '@/ui/theme';
import type { OrbMotion } from './orbMotion';
import type { OrbTempo } from './orbStates';

/** Jedna otočka přechodu koule. */
const spinOnce = (duration: number) => (value: Animated.Value) =>
  Animated.timing(value, { toValue: 1, duration, easing: Easing.linear, useNativeDriver: true });

/** Jeden nádech a výdech koule. */
const breatheOnce = (duration: number) => (value: Animated.Value) =>
  Animated.sequence([
    Animated.timing(value, { toValue: 1, duration: duration / 2, easing: Easing.inOut(Easing.ease), useNativeDriver: true }),
    Animated.timing(value, { toValue: 0, duration: duration / 2, easing: Easing.inOut(Easing.ease), useNativeDriver: true }),
  ]);

/**
 * Hodnoty animace koule: otáčení přechodu a dýchání tempem stavu a velikost podle stavu. Hraje jen to, co
 * dovolí `orbMotion`; zastavená koule se vrátí do klidu (bez otočení, bez nádechu).
 * Animace běží v nativním vlákně (`useNativeDriver`), jen `transform`. Uzly animace vzniknou
 * jednou, takže překreslení rodiče nativní graf znovu nenapojuje.
 */
export function useOrbAnimation(play: OrbMotion, scale: number, tempo: OrbTempo) {
  const [values] = useState(() => ({ spin: new Animated.Value(0), breath: new Animated.Value(0), stateScale: new Animated.Value(scale) }));
  const { spin, breath, stateScale } = values;

  useLoop(spin, play.spin, useMemo(() => spinOnce(tempo.spin), [tempo.spin]));
  useLoop(breath, play.breathe, useMemo(() => breatheOnce(tempo.breathe), [tempo.breathe]), tempo.startAfter);

  // Koule, která nedýchá, stojí v klidu na své velikosti, i kdyby dýchání začínalo pod ní.
  const [low, high] = play.breathe ? (tempo.breathScale ?? [1, motion.orbBreathe.scale]) : [1, 1];

  useEffect(() => {
    if (!play.animateScale) {
      stateScale.setValue(scale);
      return;
    }
    const [x1, y1, x2, y2] = motion.orbScale.bezier;
    const animation = Animated.timing(stateScale, { toValue: scale, duration: motion.orbScale.duration, easing: Easing.bezier(x1, y1, x2, y2), useNativeDriver: true });
    animation.start();

    return () => animation.stop();
  }, [play.animateScale, scale, stateScale]);

  const rotate = useMemo(() => spin.interpolate({ inputRange: [0, 1], outputRange: ['0deg', '360deg'] }), [spin]);
  const breathing = useMemo(
    () => Animated.multiply(stateScale, breath.interpolate({ inputRange: [0, 1], outputRange: [low, high] })),
    [breath, high, low, stateScale],
  );

  return useMemo(() => ({ rotate, scale: breathing }), [breathing, rotate]);
}
