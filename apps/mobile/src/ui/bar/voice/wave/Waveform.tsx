import { StyleSheet, View } from 'react-native';
import { barSizes, listeningPaint } from '../../../theme';
import { waveBars } from './waveBars';

/**
 * Vlnka v barvách koule (návrh „2 · Hlasitost“): ukazuje, že tě Bára slyší. Výška sloupků jde
 * za hlasitostí; v tichu klesnou. Je jen ozdoba, čtečka ji přeskočí.
 */
export function Waveform({ level }: { level: number }) {
  return (
    <View accessibilityElementsHidden importantForAccessibility="no-hide-descendants" style={styles.wave}>
      {waveBars(level).map((share, index) => (
        <View key={index} style={[styles.bar, { height: barSizes.wave.height * share, backgroundColor: listeningPaint.wave[index % listeningPaint.wave.length] }]} />
      ))}
    </View>
  );
}

const styles = StyleSheet.create({
  wave: { flexDirection: 'row', alignItems: 'center', gap: barSizes.wave.gap, height: barSizes.wave.height },
  bar: { width: barSizes.wave.width, borderRadius: barSizes.wave.radius },
});
