import { Pressable, StyleSheet } from 'react-native';
import { InfoStrip } from '@/ui/status/strip/InfoStrip';
import { minimumTouchTarget } from '@/ui/theme';

type Props = {
  /** Co na řemeslníka čeká; celá věta, nic se nezkracuje. */
  readonly message: string;
  /** Co ťuknutí udělá, řekne čtečka za větou. */
  readonly hint: string;
  readonly onPress: () => void;
};

/**
 * Sbalená karta připnutá nahoře v rozhovoru (#650): něco čeká a je to mimo obrazovku, ťuknutí
 * ke kartě sjede. Celá plocha je jedno tlačítko aspoň na výšku prstu.
 * TODO(#652): návrh těchto upozornění, ať jsou vidět. Zatím proužek s informací.
 */
export function PinnedCard({ message, hint, onPress }: Props) {
  return (
    <Pressable accessibilityRole="button" accessibilityLabel={message} accessibilityHint={hint} onPress={onPress} style={styles.pin}>
      <InfoStrip kind="waiting" message={message} />
    </Pressable>
  );
}

const styles = StyleSheet.create({ pin: { minHeight: minimumTouchTarget, justifyContent: 'center' } });
