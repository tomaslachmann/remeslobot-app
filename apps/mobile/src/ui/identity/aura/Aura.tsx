import { StyleSheet, View } from 'react-native';
import { auraAt } from './auraAt';
import { auraBackground } from './auraBackground';
import { auraSkyAt } from './auraSky';

type Props = {
  /** Okamžik, pro který se aura kreslí; komponenta hodiny nečte, čas dodá obrazovka. */
  at: Date;
};

/**
 * Aura za Bárou (návrh 8c): obloha v Praze v daném okamžiku, plynule podle skutečného
 * východu a západu slunce. Vyplní rodiče za obsahem; barva je v horní třetině a vybledne do
 * bílé. Mezi fázemi je jedna obloha se smíchanými barvami. Je jen ozdoba, čtečka ji přeskočí.
 */
export function Aura({ at }: Props) {
  const sky = auraSkyAt(auraAt(at));

  return (
    <View
      pointerEvents="none"
      accessibilityElementsHidden
      importantForAccessibility="no-hide-descendants"
      style={[StyleSheet.absoluteFill, { backgroundImage: auraBackground(sky) }]}
    />
  );
}
