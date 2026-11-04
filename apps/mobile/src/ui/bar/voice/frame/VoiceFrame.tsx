import { useState, type ReactNode } from 'react';
import { Animated, Easing, StyleSheet, View } from 'react-native';
import { OrbRing } from '../../../identity/orb/OrbRing';
import { useLoop } from '../../../motion/useLoop';
import { useReduceMotion } from '../../../motion/useReduceMotion';
import { barSizes, colors, listeningPaint, motion, radii } from '../../../theme';

/** Jedna otočka rámečku. */
const spinOnce = (value: Animated.Value) =>
  Animated.timing(value, { toValue: 1, duration: motion.voiceSpin.duration, easing: Easing.linear, useNativeDriver: true });

/**
 * Lišta při nahrávání (návrh „Hlas · nahrávání“): 56 vysoká, s obíhajícím rámečkem v barvách
 * koule a měkkým stínem. Rámeček je kuželový přechod koule (`OrbRing` bez rozmazání), který se
 * točí za bílou výplní. Při „Omezit pohyb“ stojí.
 */
export function VoiceFrame({ children }: { children: ReactNode }) {
  const [spin] = useState(() => new Animated.Value(0));
  useLoop(spin, !useReduceMotion(), spinOnce);
  const rotate = spin.interpolate({ inputRange: [0, 1], outputRange: ['0deg', '360deg'] });

  return (
    <View style={styles.frame}>
      <Animated.View style={[styles.ring, { transform: [{ rotate }] }]}>
        <OrbRing size={barSizes.frameRing} blur={0} />
      </Animated.View>
      <View style={styles.inside}>{children}</View>
    </View>
  );
}

const ringOffset = -barSizes.frameRing / 2;

const styles = StyleSheet.create({
  frame: {
    flex: 1,
    minWidth: 0,
    height: barSizes.voiceHeight,
    borderRadius: radii.pill,
    padding: barSizes.frame,
    overflow: 'hidden',
    boxShadow: [listeningPaint.frameShadow],
  },
  ring: { position: 'absolute', left: '50%', top: '50%', marginLeft: ringOffset, marginTop: ringOffset },
  inside: {
    flex: 1,
    borderRadius: radii.pill,
    backgroundColor: colors.fill.paper,
    flexDirection: 'row',
    alignItems: 'center',
    gap: barSizes.gap,
    paddingStart: barSizes.voicePaddingStart,
    paddingEnd: barSizes.voicePaddingEnd,
  },
});
