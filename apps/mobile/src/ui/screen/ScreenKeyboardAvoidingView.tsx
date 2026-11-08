import { KeyboardAvoidingView, StyleSheet, type KeyboardAvoidingViewProps } from 'react-native';
import { useSafeAreaFrame } from 'react-native-safe-area-context';

/**
 * `KeyboardAvoidingView` obrazovky. Překryv s klávesnicí počítá z polohy vůči rodiči, takže lišta
 * nad obrazovkami by z něj ubrala svou výšku a klávesnice by zakryla spodek. Posun o začátek
 * obrazovky v okně to vrací; bez lišty je nulový.
 *
 * Změnu posunu sám nepřepočítá, jen událost klávesnice nebo `onLayout` s jinou výškou. Vlasový okraj
 * změní výšku ve stejném renderu jako posun: lišta může přijít i odejít při otevřené klávesnici.
 */
export function ScreenKeyboardAvoidingView({ style, ...props }: KeyboardAvoidingViewProps) {
  const { y } = useSafeAreaFrame();

  return <KeyboardAvoidingView keyboardVerticalOffset={y} style={[style, { marginBottom: y > 0 ? StyleSheet.hairlineWidth : 0 }]} {...props} />;
}
