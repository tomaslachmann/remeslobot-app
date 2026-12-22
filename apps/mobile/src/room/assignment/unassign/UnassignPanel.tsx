import { StyleSheet, View } from 'react-native';
import { Button } from '@/ui/controls/button/Button';
import { spacing } from '@/ui/theme';
import type { ReturnableRoom } from './unassignSource';
import { unassignTexts as texts } from './unassignTexts';
import { UnassignSheet } from './UnassignSheet';
import type { UnassignState } from './useRoomUnassign';

type Props = {
  /** Přiřazené místnosti, jejichž přiřazení jde vrátit (`room.assigned_rooms`). */
  rooms: readonly ReturnableRoom[];
  unassign: UnassignState;
  now: Date;
  openRoom: (roomId: string) => (() => void) | null;
};

/** „Vrátit přiřazení“ pod hlavičkou místnosti člověka (#479). List zůstává i bez tlačítka: po vrácení v něm je výsledek. */
export function UnassignPanel({ rooms, unassign, now, openRoom }: Props) {
  return (
    <>
      {rooms.length > 0 ? (
        <View style={styles.panel}>
          <Button label={texts.open} icon="back" variant="secondary" size="M" onPress={() => unassign.show(rooms)} />
        </View>
      ) : null}
      <UnassignSheet rooms={rooms} unassign={unassign} now={now} openRoom={openRoom} />
    </>
  );
}

const styles = StyleSheet.create({
  panel: { paddingHorizontal: spacing.l, paddingBottom: spacing.s, alignItems: 'flex-start' },
});
