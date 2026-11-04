import { StyleSheet, View } from 'react-native';
import { colors } from '../../theme';
import { auraAt } from './auraAt';
import { auraBackground } from './auraBackground';

type Props = {
  /** Okamžik, pro který se aura kreslí; komponenta hodiny nečte, čas dodá obrazovka. */
  at: Date;
};

/**
 * Aura za Bárou (návrh 8c): obloha v Praze v daném okamžiku, plynule podle skutečného
 * východu a západu slunce. Vyplní rodiče za obsahem; barva je v horní třetině a vybledne do
 * bílé. Mezi fázemi se dvě oblohy prolínají. Je jen ozdoba, čtečka ji přeskočí.
 */
export function Aura({ at }: Props) {
  const blend = auraAt(at);

  return (
    <View pointerEvents="none" accessibilityElementsHidden importantForAccessibility="no-hide-descendants" style={StyleSheet.absoluteFill}>
      <View style={[StyleSheet.absoluteFill, { backgroundImage: auraBackground(colors.aura[blend.from.sky]) }]} />
      <View style={[StyleSheet.absoluteFill, { opacity: blend.mix, backgroundImage: auraBackground(colors.aura[blend.to.sky]) }]} />
    </View>
  );
}
