import { useMemo, useState } from 'react';
import { Animated, Easing, StyleSheet } from 'react-native';
import { useLoop } from '../../../motion/useLoop';
import { barSizes, listeningPaint, motion } from '../../../theme';
import { wavePeak, waveRest } from './waveBars';

/** Jeden kmit sloupku tam a zpět za `period` ms (`brWave`, ease-in-out). */
const swingOnce = (period: number) => (value: Animated.Value) =>
  Animated.sequence([
    Animated.timing(value, { toValue: 1, duration: period / 2, easing: Easing.inOut(Easing.ease), useNativeDriver: true }),
    Animated.timing(value, { toValue: 0, duration: period / 2, easing: Easing.inOut(Easing.ease), useNativeDriver: true }),
  ]);

type Props = { index: number; level: number; moving: boolean };

/**
 * Sloupek vlnky (návrh „2 · Hlasitost“, `brWave`): kmitá sám svou periodou a s vlastním
 * zpožděním mezi klidovou výškou a výškou, kterou dá hlasitost; v tichu klesne. Bez pohybu
 * (s „Omezit pohyb“) stojí ve výšce podle hlasitosti.
 */
export function WaveBar({ index, level, moving }: Props) {
  const { periods, delayStep } = motion.voiceWave;
  const period = periods[index % periods.length];
  const [swing] = useState(() => new Animated.Value(0));
  useLoop(swing, moving, useMemo(() => swingOnce(period), [period]), index * delayStep);
  const peak = wavePeak(level);
  const scaleY = moving ? swing.interpolate({ inputRange: [0, 1], outputRange: [barSizes.wave.quiet, peak] }) : waveRest(index, level);

  return <Animated.View style={[styles.bar, { backgroundColor: listeningPaint.wave[index % listeningPaint.wave.length], transform: [{ scaleY }] }]} />;
}

const styles = StyleSheet.create({ bar: { width: barSizes.wave.width, height: barSizes.wave.height, borderRadius: barSizes.wave.radius } });
