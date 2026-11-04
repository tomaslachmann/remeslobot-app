import { useRef } from 'react';
import { ActivityIndicator, FlatList, StyleSheet, View, type NativeScrollEvent, type NativeSyntheticEvent } from 'react-native';
import { channelNamed } from '../../ui/conversation/channel/channelKinds';
import { colors, spacing } from '../../ui/theme';
import type { RoomMessage } from '../history/roomSource';
import { roomTexts } from '../roomTexts';
import { roomAuthors } from './authors/roomAuthors';
import { badgeOf } from './status/statusBadges';
import { messageTime } from './time/messageTime';

type Props = {
  roomId: string;
  messages: readonly RoomMessage[];
  /** Okamžik, ke kterému se počítá „dnes“ a dny v týdnu nad bublinami. */
  now: Date;
  /** Načítají se starší zprávy (nahoře se točí kolečko). */
  loadingOlder: boolean;
  /** Posun k nejstarší zprávě: dočti starší. */
  onReachTop: () => void;
};

/** Jak blízko horního okraje se starší zprávy začnou dočítat, a kdy je historie „dole“. */
const EDGE = 80;

/**
 * Historie místnosti od nejstarší zprávy nahoře po nejnovější dole (17a): každá zpráva je
 * bublina svého autora s kanálem, časem a stavem. Po otevření stojí dole u nejnovější; když
 * dojedeš nahoru, dočtou se starší a pohled zůstane na místě. Seznam vykreslí jen zprávy
 * kolem obrazovky, takže dlouhá dočtená historie nedrží v paměti všechno.
 */
export function RoomMessages({ roomId, messages, now, loadingOlder, onReachTop }: Props) {
  const list = useRef<FlatList<RoomMessage>>(null);
  const atBottom = useRef(true);
  const onScroll = ({ nativeEvent }: NativeSyntheticEvent<NativeScrollEvent>) => {
    const { contentOffset, contentSize, layoutMeasurement } = nativeEvent;
    atBottom.current = contentSize.height - layoutMeasurement.height - contentOffset.y < EDGE;
    if (contentOffset.y < EDGE) onReachTop();
  };

  return (
    <FlatList
      ref={list}
      data={messages}
      keyExtractor={(message) => message.id}
      extraData={now}
      renderItem={({ item: message }) =>
        roomAuthors[message.author_kind](message, {
          roomId,
          stamp: { time: messageTime(new Date(message.created_at), now), channel: channelNamed(message.channel) },
          badge: badgeOf(message.status),
        })
      }
      // Kolečko nahoře je vždy první prvek seznamu (i prázdné), pozici drží první zpráva za ním.
      ListHeaderComponent={<View>{loadingOlder ? <ActivityIndicator accessibilityLabel={roomTexts.loadingOlder} color={colors.text.ink} /> : null}</View>}
      contentContainerStyle={styles.content}
      maintainVisibleContentPosition={{ minIndexForVisible: 1 }}
      scrollEventThrottle={16}
      onScroll={onScroll}
      onContentSizeChange={() => {
        if (atBottom.current) list.current?.scrollToEnd({ animated: false });
      }}
    />
  );
}

const styles = StyleSheet.create({
  content: { flexGrow: 1, justifyContent: 'flex-end', gap: spacing.m, paddingTop: spacing.xs, paddingBottom: spacing.m, paddingHorizontal: spacing.l },
});
