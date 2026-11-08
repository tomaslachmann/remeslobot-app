import { useMemo } from 'react';
import { ActivityIndicator, FlatList, StyleSheet, View } from 'react-native';
import { channelNamed } from '@/ui/conversation/channel/channelKinds';
import { colors, spacing } from '@/ui/theme';
import { ROOM_PAGE, type RoomMessage } from '@/room/history/roomSource';
import type { UndoPhase } from '@/room/composer/useRoomComposer';
import { roomTexts } from '@/room/roomTexts';
import { roomAuthors } from './authors/roomAuthors';
import { useStartAtNewest } from './scroll/useStartAtNewest';
import { badgeOf } from './status/statusBadges';
import { messageTime } from './time/messageTime';
import { UndoButton } from './undo/UndoButton';

type Props = {
  roomId: string;
  messages: readonly RoomMessage[];
  /** Okamžik, ke kterému se počítá „dnes“ a dny v týdnu nad bublinami. */
  now: Date;
  /** Načítají se starší zprávy (nahoře se točí kolečko). */
  loadingOlder: boolean;
  /** Posun k nejstarší zprávě: dočti starší. */
  onReachTop: () => void;
  /** Rozběhnutá nebo nedokončená vrácení podle zprávy. */
  undoPhases: ReadonlyMap<string, UndoPhase>;
  /** Běží odeslání: vrátit teď nejde. */
  sending: boolean;
  /** Kolik zpráv řemeslník odeslal; po každé se seznam posune dolů. */
  sent: number;
  onUndo: (message: RoomMessage) => void;
};

/**
 * Historie místnosti od nejstarší zprávy nahoře po nejnovější dole (17a): každá zpráva je
 * bublina svého autora s kanálem, časem a stavem. První stránku vykreslí najednou celou a ukáže
 * ji až dole u nejnovější (`useStartAtNewest`). Když dojedeš nahoru, dočtou se starší a pohled
 * zůstane na místě. Dočtené starší stránky seznam vykresluje jen kolem obrazovky. Pod čekající
 * zprávou je „Vrátit“, dokud `undo_until` ze serveru neuplyne; o tom, co vrátit jde, rozhoduje
 * server tím, že `undo_until` pošle, ne autor zprávy.
 */
export function RoomMessages({ roomId, messages, now, loadingOlder, onReachTop, undoPhases, sending, sent, onUndo }: Props) {
  const startAtNewest = useStartAtNewest<RoomMessage>(onReachTop, { sent });
  const extraData = useMemo(() => ({ now, undoPhases, sending }), [now, undoPhases, sending]);

  return (
    <FlatList
      {...startAtNewest}
      data={messages}
      keyExtractor={(message) => message.id}
      extraData={extraData}
      initialNumToRender={ROOM_PAGE}
      renderItem={({ item: message }) => (
        <>
          {roomAuthors[message.author_kind](message, {
            roomId,
            stamp: { time: messageTime(new Date(message.created_at), now), channel: channelNamed(message.channel) },
            badge: badgeOf(message.status),
          })}
          {message.undo_until === null ? null : <UndoButton undoUntil={message.undo_until} phase={undoPhases.get(message.id)} disabled={sending} onPress={() => onUndo(message)} />}
        </>
      )}
      // Kolečko nahoře je vždy první prvek seznamu (i prázdné), pozici drží první zpráva za ním.
      ListHeaderComponent={<View>{loadingOlder ? <ActivityIndicator accessibilityLabel={roomTexts.loadingOlder} color={colors.text.ink} /> : null}</View>}
      contentContainerStyle={styles.content}
      maintainVisibleContentPosition={{ minIndexForVisible: 1 }}
      scrollEventThrottle={16}
      keyboardShouldPersistTaps="handled"
    />
  );
}

const styles = StyleSheet.create({
  content: { flexGrow: 1, justifyContent: 'flex-end', gap: spacing.m, paddingTop: spacing.xs, paddingBottom: spacing.m, paddingHorizontal: spacing.l },
});
