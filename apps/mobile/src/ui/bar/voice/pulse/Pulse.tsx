import { useMemo, useState } from 'react';
import { Animated, Easing, StyleSheet } from 'react-native';
import { useLoop } from '../../../motion/useLoop';
import { useReduceMotion } from '../../../motion/useReduceMotion';
import { motion, radii } from '../../../theme';
import { pulseKinds, type PulseKindName } from './pulseKinds';

/** Jedno rozšíření kruhu. */
const pulseOnce = (duration: number) => (value: Animated.Value) =>
  Animated.timing(value, { toValue: 1, duration, easing: Easing.out(Easing.ease), useNativeDriver: true });

/** Průhlednost kruhu na začátku rozšíření (`brPulse` 0 %). */
const startOpacity = 0.55;

/**
 * Kruh kolem koule, který se při nahrávání šíří a mizí: Bára poslouchá. Leží za koulí přes
 * celého rodiče. Při „Omezit pohyb“ zůstane stát v klidu. Čtečka ho přeskočí.
 */
export function Pulse({ kind }: { kind: PulseKindName }) {
  const { style, duration } = pulseKinds[kind];
  const [pulse] = useState(() => new Animated.Value(0));
  useLoop(pulse, !useReduceMotion(), useMemo(() => pulseOnce(duration), [duration]));
  const scale = pulse.interpolate({ inputRange: [0, 1], outputRange: [1, motion.voicePulse.scale] });
  const opacity = pulse.interpolate({ inputRange: [0, 1], outputRange: [startOpacity, 0] });

  return (
    <Animated.View
      pointerEvents="none"
      accessibilityElementsHidden
      importantForAccessibility="no-hide-descendants"
      style={[styles.pulse, style, { opacity, transform: [{ scale }] }]}
    />
  );
}

const styles = StyleSheet.create({ pulse: { position: 'absolute', borderRadius: radii.pill } });
