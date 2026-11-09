import { memo, useId, useMemo, useState } from 'react';
import { Animated, Easing, StyleSheet, View } from 'react-native';
import Svg, { Circle, Defs, RadialGradient, Stop } from 'react-native-svg';
import { useLoop } from '@/ui/motion/useLoop';
import { useReduceMotion } from '@/ui/motion/useReduceMotion';
import { colors, emberPlaces, motion, orbSizes } from '@/ui/theme';
import { Orb } from '../Orb';

const { thinkingHalo: halo } = motion;
const size = orbSizes.thinking;
const center = size / 2;
/** `radial-gradient(circle, …)` z návrhu sahá k nejvzdálenějšímu rohu čtverce kolem koule. */
const gradientRadius = center * Math.SQRT2;
const startAfter = motion.orbTempo.thinking.startAfter;
const [x1, y1, x2, y2] = halo.curve;

const waveOnce = (value: Animated.Value) => Animated.timing(value, { toValue: 1, duration: halo.duration, easing: Easing.bezier(x1, y1, x2, y2), useNativeDriver: true });

/**
 * Jedna vlna halo: roztáhne se z koule a zmizí (`bwHalo`). Běží v nativním vlákně. Na úplném začátku
 * (i během čekání na start) je průhledná: před první vlnou kolem koule nic není.
 */
const Wave = memo(function Wave({ delay }: { delay: number }) {
  const [value] = useState(() => new Animated.Value(0));
  const gradientId = `orb-halo-${useId().replace(/[^A-Za-z0-9_-]/g, '')}`;
  useLoop(value, true, waveOnce, delay);
  const look = useMemo(
    () => ({
      opacity: value.interpolate({ inputRange: [0, halo.visibleFrom, 1], outputRange: [0, halo.opacity, 0] }),
      transform: [{ scale: value.interpolate({ inputRange: [0, 1], outputRange: [1, halo.scale] }) }],
    }),
    [value],
  );

  return (
    <Animated.View pointerEvents="none" style={[styles.wave, look]}>
      <Svg width={size} height={size}>
        <Defs>
          <RadialGradient id={gradientId} gradientUnits="userSpaceOnUse" cx={center} cy={center} r={gradientRadius} fx={center} fy={center}>
            {colors.orb.halo.map(({ color, opacity, at }) => (
              <Stop key={at} offset={at} stopColor={emberPlaces.orb(color)} stopOpacity={opacity} />
            ))}
          </RadialGradient>
        </Defs>
        <Circle cx={center} cy={center} r={center} fill={`url(#${gradientId})`} />
      </Svg>
    </Animated.View>
  );
});

/**
 * Koule, která přemýšlí (návrh 35): 34 pt, dýchá a kolem ní se šíří dvě vlny halo s odstupem 1,3 s.
 * S „Omezit pohyb“ stojí bez vln. Čtečka přečte, co řekne `Orb`; přemýšlení ji skrývá za svůj popisek.
 */
export function ThinkingOrb() {
  const reduceMotion = useReduceMotion();

  return (
    <View style={styles.orb}>
      {reduceMotion ? null : (
        <>
          <Wave delay={startAfter} />
          <Wave delay={startAfter + halo.stagger} />
        </>
      )}
      <Orb size="thinking" state="thinking" />
    </View>
  );
}

const styles = StyleSheet.create({
  orb: { width: size, height: size },
  wave: { position: 'absolute', width: size, height: size },
});
