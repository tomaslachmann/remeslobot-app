import { useMemo } from 'react';
import { Animated, StyleSheet, View } from 'react-native';
import { useAssistant } from '@/ui/identity/assistant/assistantIdentity';
import { useReduceMotion } from '@/ui/motion/useReduceMotion';
import { orbSizes } from '@/ui/theme';
import { orbGeometry } from './orbGeometry';
import { OrbLight } from './OrbLight';
import { orbMotion } from './orbMotion';
import { OrbRing } from './OrbRing';
import { orbStates, type OrbState } from './orbStates';
import { useOrbAnimation } from './useOrbAnimation';

/** Velikost koule: velikosti identity, podpis 14 v popisku bubliny a koule lišty a hlasu 36 / 64 / 76. */
export type OrbSize = keyof typeof orbSizes;

type Props = { size: OrbSize; state?: OrbState };

/**
 * Koule Báry (návrh „Identita“): vždy stejná, to je identita. Když Bára mluví, přemýšlí nebo poslouchá
 * nahrávání, přechod se otáčí a koule dýchá tempem stavu; velikost se mění podle stavu. Při „Omezit pohyb“ se nehýbe.
 * Čtečka přečte jméno parťáka firmy (#457) a slovo stavu.
 */
export function Orb({ size, state = 'silent' }: Props) {
  const diameter = orbSizes[size];
  const look = orbStates[state];
  const { name } = useAssistant();
  const geometry = useMemo(() => orbGeometry(diameter), [diameter]);
  const reduceMotion = useReduceMotion();
  const play = orbMotion(state, reduceMotion);
  const animation = useOrbAnimation(play, look.scale, look.tempo);

  return (
    <Animated.View
      accessible
      accessibilityRole="image"
      accessibilityLabel={`${name}, ${look.word}`}
      style={{ width: diameter, height: diameter, transform: [{ scale: animation.scale }] }}
    >
      <View style={[styles.clip, { borderRadius: diameter / 2 }]}>
        <Animated.View
          style={{ position: 'absolute', left: -geometry.overhang, top: -geometry.overhang, transform: [{ rotate: animation.rotate }] }}
        >
          <OrbRing size={geometry.ringSize} blur={geometry.blur} />
        </Animated.View>
        <OrbLight size={diameter} light={geometry.light} />
      </View>
    </Animated.View>
  );
}

const styles = StyleSheet.create({ clip: { flex: 1, overflow: 'hidden' } });
