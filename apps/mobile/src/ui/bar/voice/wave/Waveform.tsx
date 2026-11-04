import { StyleSheet, View } from 'react-native';
import { useReduceMotion } from '../../../motion/useReduceMotion';
import { barSizes } from '../../../theme';
import { WaveBar } from './WaveBar';

const bars = Array.from({ length: barSizes.wave.count }, (_, index) => index);

/**
 * Vlnka v barvách koule (návrh „2 · Hlasitost“): ukazuje, že tě Bára slyší. Každý sloupek
 * kmitá sám; hlasitost určuje, jak vysoko, v tichu klesnou. S „Omezit pohyb“ sloupky stojí
 * ve výšce podle hlasitosti. Je jen ozdoba, čtečka ji přeskočí.
 */
export function Waveform({ level }: { level: number }) {
  const moving = !useReduceMotion();

  return (
    <View accessibilityElementsHidden importantForAccessibility="no-hide-descendants" style={styles.wave}>
      {bars.map((index) => (
        <WaveBar key={index} index={index} level={level} moving={moving} />
      ))}
    </View>
  );
}

const styles = StyleSheet.create({ wave: { flexDirection: 'row', alignItems: 'center', gap: barSizes.wave.gap, height: barSizes.wave.height } });
