import type { ViewStyle } from 'react-native';
import { StyleSheet, View } from 'react-native';
import { barSizes, listeningPaint, spacing } from '../../../theme';

/**
 * Prosvícení spodku jako `backgroundImage`: CSS `radial-gradient(120% 70% at 50% 100%, …)`
 * z návrhu „Hlas · nahrávání“. Velikost elipsy jako `{ x, y }` viz `auraBackground`.
 */
const glow: ViewStyle['backgroundImage'] = [
  {
    type: 'radial-gradient',
    shape: 'ellipse',
    size: { x: '120%', y: '70%' },
    position: { top: '100%', left: '50%' },
    colorStops: listeningPaint.glowStops,
  },
];

/**
 * Spodek obrazovky se při nahrávání jemně prosvítí v barvách koule. Leží za lištou, sahá přes
 * okraje obrazovky a nahoru přes rozhovor; dotyk ani čtečku nechytá.
 */
export function ListeningGlow() {
  return <View pointerEvents="none" accessibilityElementsHidden importantForAccessibility="no-hide-descendants" style={[styles.glow, { backgroundImage: glow }]} />;
}

/** Bez prosvícení (klid, Rozumím). */
export function NoGlow() {
  return null;
}

const styles = StyleSheet.create({
  glow: { position: 'absolute', left: -spacing.screen, right: -spacing.screen, bottom: -barSizes.glow.below, height: barSizes.glow.height },
});
