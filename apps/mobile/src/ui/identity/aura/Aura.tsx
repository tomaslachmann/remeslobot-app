import { StyleSheet, View } from 'react-native';
import { colors } from '../../theme';
import { auraBackground } from './auraBackground';
import { auraPhaseAt, type TimeOfDay } from './auraPhases';

type Props = { time: TimeOfDay };

/**
 * Aura za Bárou podle denní doby (návrh 8c). Vyplní rodiče za obsahem; barva je nahoře a
 * k textu vybledne do bílé. Čas je vstup: komponenta hodiny nečte, čas dodá obrazovka.
 * Je jen ozdoba, čtečka ji přeskočí.
 */
export function Aura({ time }: Props) {
  const phase = auraPhaseAt(time);

  return (
    <View
      pointerEvents="none"
      accessibilityElementsHidden
      importantForAccessibility="no-hide-descendants"
      style={[StyleSheet.absoluteFill, { backgroundImage: auraBackground(colors.aura[phase.sky]) }]}
    />
  );
}
