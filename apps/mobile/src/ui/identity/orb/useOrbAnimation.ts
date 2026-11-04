import { useEffect, useRef } from 'react';
import { Animated, Easing } from 'react-native';
import { motion } from '../../theme';
import type { OrbMotion } from './orbMotion';

/**
 * Hodnoty animace koule: otáčení přechodu, dýchání a velikost podle stavu. Hraje jen to, co
 * dovolí `orbMotion`; zastavená koule se vrátí do klidu (bez otočení, bez nádechu).
 * Animace běží v nativním vlákně (`useNativeDriver`), jen `transform`.
 */
export function useOrbAnimation(play: OrbMotion, scale: number) {
  const spin = useRef(new Animated.Value(0)).current;
  const breath = useRef(new Animated.Value(0)).current;
  const stateScale = useRef(new Animated.Value(scale)).current;

  useLoop(spin, play.spin, Animated.timing(spin, { toValue: 1, duration: motion.orbSpin.duration, easing: Easing.linear, useNativeDriver: true }));
  useLoop(
    breath,
    play.breathe,
    Animated.sequence([
      Animated.timing(breath, { toValue: 1, duration: motion.orbBreathe.duration / 2, easing: Easing.inOut(Easing.ease), useNativeDriver: true }),
      Animated.timing(breath, { toValue: 0, duration: motion.orbBreathe.duration / 2, easing: Easing.inOut(Easing.ease), useNativeDriver: true }),
    ]),
  );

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

  return {
    rotate: spin.interpolate({ inputRange: [0, 1], outputRange: ['0deg', '360deg'] }),
    scale: Animated.multiply(stateScale, breath.interpolate({ inputRange: [0, 1], outputRange: [1, motion.orbBreathe.scale] })),
  };
}

/** Smyčka animace, dokud `playing`; po zastavení vrátí hodnotu do klidu. */
function useLoop(value: Animated.Value, playing: boolean, animation: Animated.CompositeAnimation) {
  const latest = useRef(animation);
  latest.current = animation;

  useEffect(() => {
    if (!playing) {
      value.setValue(0);
      return;
    }
    const loop = Animated.loop(latest.current);
    loop.start();

    return () => loop.stop();
  }, [playing, value]);
}
