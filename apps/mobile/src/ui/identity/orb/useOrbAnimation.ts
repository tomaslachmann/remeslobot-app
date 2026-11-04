import { useEffect, useMemo, useState } from 'react';
import { Animated, Easing } from 'react-native';
import { motion } from '../../theme';
import type { OrbMotion } from './orbMotion';

/** Jedna otočka přechodu koule. */
const spinOnce = (value: Animated.Value) =>
  Animated.timing(value, { toValue: 1, duration: motion.orbSpin.duration, easing: Easing.linear, useNativeDriver: true });

/** Jeden nádech a výdech koule. */
const breatheOnce = (value: Animated.Value) =>
  Animated.sequence([
    Animated.timing(value, { toValue: 1, duration: motion.orbBreathe.duration / 2, easing: Easing.inOut(Easing.ease), useNativeDriver: true }),
    Animated.timing(value, { toValue: 0, duration: motion.orbBreathe.duration / 2, easing: Easing.inOut(Easing.ease), useNativeDriver: true }),
  ]);

/**
 * Hodnoty animace koule: otáčení přechodu, dýchání a velikost podle stavu. Hraje jen to, co
 * dovolí `orbMotion`; zastavená koule se vrátí do klidu (bez otočení, bez nádechu).
 * Animace běží v nativním vlákně (`useNativeDriver`), jen `transform`. Uzly animace vzniknou
 * jednou, takže překreslení rodiče nativní graf znovu nenapojuje.
 */
export function useOrbAnimation(play: OrbMotion, scale: number) {
  const [values] = useState(() => ({ spin: new Animated.Value(0), breath: new Animated.Value(0), stateScale: new Animated.Value(scale) }));
  const { spin, breath, stateScale } = values;

  useLoop(spin, play.spin, spinOnce);
  useLoop(breath, play.breathe, breatheOnce);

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

  return useMemo(
    () => ({
      rotate: spin.interpolate({ inputRange: [0, 1], outputRange: ['0deg', '360deg'] }),
      scale: Animated.multiply(stateScale, breath.interpolate({ inputRange: [0, 1], outputRange: [1, motion.orbBreathe.scale] })),
    }),
    [spin, breath, stateScale],
  );
}

/** Smyčka animace `once`, dokud `playing`; po zastavení vrátí hodnotu do klidu. */
function useLoop(value: Animated.Value, playing: boolean, once: (value: Animated.Value) => Animated.CompositeAnimation) {
  useEffect(() => {
    if (!playing) {
      value.setValue(0);
      return;
    }
    const loop = Animated.loop(once(value));
    loop.start();

    return () => loop.stop();
  }, [playing, value, once]);
}
