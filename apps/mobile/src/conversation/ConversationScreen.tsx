import { useIsFocused, useRouter } from 'expo-router';
import { useCallback, useEffect, useMemo, useState } from 'react';
import { ActivityIndicator, FlatList, Platform, Pressable, StyleSheet, Text, View } from 'react-native';
import { SafeAreaView } from 'react-native-safe-area-context';
import { useStartAtNewest } from '@/room/messages/scroll/useStartAtNewest';
import { AskBar } from '@/ui/bar/AskBar';
import { Button } from '@/ui/controls/button/Button';
import { ConversationHeader } from '@/ui/headers/conversation/ConversationHeader';
import { Aura } from '@/ui/identity/aura/Aura';
import { ScreenKeyboardAvoidingView } from '@/ui/screen/ScreenKeyboardAvoidingView';
import { InfoStrip } from '@/ui/status/strip/InfoStrip';
import { colors, minimumTouchTarget, spacing, textColorStyle, typography } from '@/ui/theme';
import { useComposer } from './composer/useComposer';
import { conversationTexts } from './conversationTexts';
import { useFailuresInView } from './failures/useFailuresInView';
import { useProposals } from './proposals/useProposals';
import { isSpeaking } from './rows/cardReveal';
import { conversationRows, renderRow, shownProposals, type ConversationRow } from './rows/conversationRows';
import { useCardReveal } from './rows/useCardReveal';
import { useSentenceAnnouncement } from './rows/useSentenceAnnouncement';
import { seenViewability, useReportSeen } from './seen/useReportSeen';
import { useConversation } from './useConversation';

const noop = () => undefined;

type Props = { userId: string; companyId: string };

/**
 * Rozhovor s Bárou, hlavní obrazovka (#171): věta o změnách, záznamy dne, karty návrhů, průběžně
 * psaná odpověď a lišta pro psaní. Co Bára říká právě teď, se objevuje po slovech. Seznam stojí dole u nejnovějšího a čtenáře, který odjel výš, nestrhne.
 * TODO(#282): mikrofon. TODO(#287): ťuknutí na pilulku otevře Šuplík.
 */
export function ConversationScreen({ userId, companyId }: Props) {
  // Jiný účet nebo firma je jiný rozhovor: stav prvního (vyřízené návrhy, věty, ohlášení) do něj nepatří.
  return <Conversation key={`${userId}:${companyId}`} userId={userId} companyId={companyId} />;
}

function Conversation({ userId, companyId }: Props) {
  // Místnost rozhovor překryje, ale Stack ho nechá připojený: co se děje pod ní, čtenář nevidí ani neslyší.
  const focused = useIsFocused();
  const { pages, draft, settledSeq, newestSeq, endedTurns, liveTurns, loading, error, clearSendError, send, seen, retry, loadOlder } = useConversation(userId, companyId);
  const { text, onChangeText, submit } = useComposer(send, clearSendError);
  // Funkce v useState se zavolá jen jednou: aura se nepřepočítává při každém písmenu.
  const [now] = useState(() => new Date());
  const startAtNewest = useStartAtNewest<ConversationRow>(noop);
  // Věty, které už Bára dořekla: po návratu do seznamu se nepřehrávají znovu a koule už mlčí.
  const [said, setSaid] = useState<ReadonlyMap<string, string>>(new Map());
  const onSpoken = useCallback((key: string, spoken: string) => setSaid((current) => new Map(current).set(key, spoken.trim())), []);
  const { proposals, isNew, cards, noteShown, error: proposalsError } = useProposals(userId, companyId, newestSeq, pages?.[0]?.date ?? null, focused);
  const allRows = useMemo(
    () => (pages ? conversationRows(pages, draft, settledSeq, proposals, isNew, liveTurns) : []),
    [pages, draft, settledSeq, proposals, isNew, liveTurns],
  );
  const { rows, seenLimit, announcedCards } = useCardReveal(allRows, said, endedTurns);
  const onViewableItemsChanged = useReportSeen(seen, rows, seenLimit, focused);
  const speaking = (row: ConversationRow) => isSpeaking(row, said);
  const router = useRouter();
  // `navigate`, ne `push`: druhé ťuknutí rukavicí neotevře tutéž místnost podruhé a „Zpět k Báře“ vede rovnou sem.
  const openRoom = (room: string) => router.navigate({ pathname: '/(app)/companies/[company]/rooms/[room]', params: { company: companyId, room } });
  useSentenceAnnouncement(rows, announcedCards, focused);
  useEffect(() => {
    if (focused) noteShown(shownProposals(rows));
  }, [focused, noteShown, rows]);

  const previous = pages?.at(-1)?.previous_day;
  const failure = error ?? proposalsError;
  const problem = useFailuresInView(failure === null ? [] : [['conversation', failure]], focused).get('conversation') ?? null;

  return (
    <View style={styles.screen}>
      <Aura at={now} />
      <SafeAreaView edges={['top', 'left', 'right', 'bottom']} style={styles.fill}>
        <ScreenKeyboardAvoidingView behavior={Platform.OS === 'ios' ? 'padding' : undefined} style={styles.fill}>
          <ConversationHeader
            baraState={rows.some(speaking) ? 'speaking' : 'silent'}
            action={{ kind: 'drawer', label: conversationTexts.drawer, onPress: noop }}
          />
          {pages === null ? (
            <View style={styles.center}>
              {loading ? (
                <ActivityIndicator accessibilityLabel={conversationTexts.loading} color={colors.text.inkSoft} />
              ) : (
                <Button label={conversationTexts.retry} variant="secondary" size="S" onPress={retry} />
              )}
            </View>
          ) : (
            <FlatList
              {...startAtNewest}
              style={[styles.fill, startAtNewest.style]}
              data={rows}
              keyExtractor={(row) => row.key}
              renderItem={({ item }) => renderRow(item, speaking(item), { onSpoken, proposals: cards, openRoom })}
              ListHeaderComponent={
                previous ? (
                  <Pressable accessibilityRole="button" onPress={loadOlder} style={styles.previous}>
                    <Text style={styles.previousLine}>{previous.line}</Text>
                  </Pressable>
                ) : undefined
              }
              contentContainerStyle={styles.rows}
              keyboardShouldPersistTaps="handled"
              maintainVisibleContentPosition={{ minIndexForVisible: 0 }}
              viewabilityConfig={seenViewability}
              onViewableItemsChanged={onViewableItemsChanged}
            />
          )}
          {problem ? (
            <View style={styles.error}>
              <InfoStrip kind="warning" message={problem} />
            </View>
          ) : null}
          <View style={styles.bar}>
            <AskBar
              kind="conversation"
              voice="idle"
              text={text}
              onChangeText={onChangeText}
              onSend={() => void submit()}
              onMicrophonePress={noop}
              onCancelRecording={noop}
              onLockRecording={noop}
            />
          </View>
        </ScreenKeyboardAvoidingView>
      </SafeAreaView>
    </View>
  );
}

const styles = StyleSheet.create({
  screen: { flex: 1, backgroundColor: colors.fill.paper },
  fill: { flex: 1 },
  center: { flex: 1, alignItems: 'center', justifyContent: 'center' },
  rows: { padding: spacing.l, gap: spacing.m },
  previous: { alignSelf: 'center', justifyContent: 'center', minHeight: minimumTouchTarget },
  previousLine: { ...typography.callout, ...textColorStyle(colors.text.inkSoft) },
  error: { paddingHorizontal: spacing.l, paddingBottom: spacing.s },
  bar: { paddingHorizontal: spacing.l, paddingBottom: spacing.s },
});
