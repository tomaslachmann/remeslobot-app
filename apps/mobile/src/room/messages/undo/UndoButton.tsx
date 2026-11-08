import { StyleSheet, View } from 'react-native';
import { Button } from '@/ui/controls/button/Button';
import { useCountdown } from '@/ui/useCountdown';
import { roomTexts } from '@/room/roomTexts';

type Props = {
  /** Okamžik ze serveru, do kdy jde zprávu vrátit. */
  undoUntil: string;
  busy: boolean;
  onPress: () => void;
};

/**
 * „Vrátit“ u čekající zprávy (návrh „Link · Vrátit“), jen do `undo_until` ze serveru; po něm
 * zmizí. Hodiny telefonu se můžou lišit, proto konečné slovo má server a odmítnutí se ukáže.
 */
export function UndoButton({ undoUntil, busy, onPress }: Props) {
  const { remaining } = useCountdown((Date.parse(undoUntil) - Date.now()) / 1000);

  if (remaining === 0) return null;

  return (
    <View style={styles.action}>
      <Button label={roomTexts.undo} variant="link" size="S" busy={busy} onPress={onPress} />
    </View>
  );
}

const styles = StyleSheet.create({ action: { alignItems: 'flex-end' } });
