import { Fragment, useRef } from 'react';
import { ActivityIndicator, ScrollView, StyleSheet, type NativeScrollEvent, type NativeSyntheticEvent, type ScrollViewInstance } from 'react-native';
import { channelNamed } from '../../ui/conversation/channel/channelKinds';
import { colors, spacing } from '../../ui/theme';
import type { RoomMessage } from '../history/roomSource';
import { roomAuthors } from './authors/roomAuthors';
import { messageTime } from './time/messageTime';

type Props = {
  roomId: string;
  messages: readonly RoomMessage[];
  /** Okamžik, ke kterému se počítá „dnes“ a dny v týdnu nad bublinami. */
  now: Date;
  /** Načítají se starší zprávy (nahoře se točí kolečko). */
  loadingOlder: boolean;
  /** Ťuknutí nebo posun k nejstarší zprávě: dočti starší. */
  onReachTop: () => void;
};

/** Jak blízko horního okraje se starší zprávy začnou dočítat, a kdy je historie „dole“. */
const EDGE = 80;

/**
 * Historie místnosti od nejstarší zprávy nahoře po nejnovější dole (17a): každá zpráva je
 * bublina svého autora s kanálem a časem. Po otevření stojí dole u nejnovější; když dojedeš
 * nahoru, dočtou se starší a pohled zůstane na místě.
 */
export function RoomMessages({ roomId, messages, now, loadingOlder, onReachTop }: Props) {
  const scroll = useRef<ScrollViewInstance>(null);
  const atBottom = useRef(true);
  const onScroll = ({ nativeEvent }: NativeSyntheticEvent<NativeScrollEvent>) => {
    const { contentOffset, contentSize, layoutMeasurement } = nativeEvent;
    atBottom.current = contentSize.height - layoutMeasurement.height - contentOffset.y < EDGE;
    if (contentOffset.y < EDGE) onReachTop();
  };

  return (
    <ScrollView
      ref={scroll}
      contentContainerStyle={styles.content}
      maintainVisibleContentPosition={{ minIndexForVisible: 0 }}
      scrollEventThrottle={16}
      onScroll={onScroll}
      onContentSizeChange={() => {
        if (atBottom.current) scroll.current?.scrollToEnd({ animated: false });
      }}
    >
      {loadingOlder ? <ActivityIndicator accessibilityLabel="Načítám starší zprávy" color={colors.text.ink} /> : null}
      {messages.map((message) => (
        <Fragment key={message.id}>
          {roomAuthors[message.author_kind](message, {
            roomId,
            stamp: { time: messageTime(new Date(message.created_at), now), channel: channelNamed(message.channel) },
          })}
        </Fragment>
      ))}
    </ScrollView>
  );
}

const styles = StyleSheet.create({
  content: { flexGrow: 1, justifyContent: 'flex-end', gap: spacing.m, paddingTop: spacing.xs, paddingBottom: spacing.m, paddingHorizontal: spacing.l },
});
