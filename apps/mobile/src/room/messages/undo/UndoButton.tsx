import { StyleSheet, View } from 'react-native';
import type { UndoPhase } from '@/room/composer/useRoomComposer';
import { Button } from '@/ui/controls/button/Button';
import { useCountdown } from '@/ui/useCountdown';
import { roomTexts } from '@/room/roomTexts';

type Props = {
  /** Okamžik ze serveru, do kdy jde zprávu vrátit. */
  undoUntil: string;
  /** Rozběhnuté vrácení, nebo takové, o kterém nevíme, jak dopadlo; `undefined`, když žádné není. */
  phase: UndoPhase | undefined;
  disabled: boolean;
  onPress: () => void;
};

/**
 * „Vrátit“ u čekající zprávy (návrh „Link · Vrátit“), jen do `undo_until` ze serveru; po něm
 * zmizí. Zůstane, když o rozběhnutém pokusu nevíme, jak dopadl: jeho opakování vrátí text.
 * Hodiny telefonu se můžou lišit, proto konečné slovo má server a odmítnutí se ukáže.
 */
export function UndoButton({ undoUntil, phase, disabled, onPress }: Props) {
  const deadline = Date.parse(undoUntil);
  const { remaining } = useCountdown(Number.isNaN(deadline) ? 0 : (deadline - Date.now()) / 1000);

  if (remaining === 0 && phase === undefined) return null;

  return (
    <View style={styles.action}>
      <Button label={roomTexts.undo} variant="link" size="S" busy={phase === 'running'} disabled={disabled} onPress={onPress} />
    </View>
  );
}

// Odkaz sám stojí uprostřed (`alignSelf` tvaru `link`), k vlastní zprávě ho dá až řada.
const styles = StyleSheet.create({ action: { flexDirection: 'row', justifyContent: 'flex-end' } });
