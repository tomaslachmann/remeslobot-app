import { KeyboardAvoidingView, type KeyboardAvoidingViewProps } from 'react-native';
import { useSafeAreaFrame } from 'react-native-safe-area-context';

/**
 * `KeyboardAvoidingView` obrazovky. Překryv s klávesnicí počítá z polohy vůči rodiči, takže lišta
 * nad obrazovkami by z něj ubrala svou výšku a klávesnice by zakryla spodek. Posun o začátek
 * obrazovky v okně to vrací; bez lišty je nulový.
 */
export function ScreenKeyboardAvoidingView(props: KeyboardAvoidingViewProps) {
  const { y } = useSafeAreaFrame();

  return <KeyboardAvoidingView keyboardVerticalOffset={y} {...props} />;
}
