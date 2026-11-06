import { useCallback, useMemo, useState } from 'react';
import { ActivityIndicator, FlatList, KeyboardAvoidingView, Platform, Pressable, StyleSheet, Text, View } from 'react-native';
import { SafeAreaView } from 'react-native-safe-area-context';
import { useStartAtNewest } from '../room/messages/scroll/useStartAtNewest';
import { useAnnouncement } from '../ui/accessibility/useAnnouncement';
import { AskBar } from '../ui/bar/AskBar';
import { Button } from '../ui/controls/button/Button';
import { ConversationHeader } from '../ui/headers/conversation/ConversationHeader';
import { Aura } from '../ui/identity/aura/Aura';
import { InfoStrip } from '../ui/status/strip/InfoStrip';
import { colors, minimumTouchTarget, spacing, textColorStyle, typography } from '../ui/theme';
import { conversationTexts } from './conversationTexts';
import { conversationRows, rowViews, type ConversationRow } from './rows/conversationRows';
import { seenViewability, useReportSeen } from './seen/useReportSeen';
import { useConversation } from './useConversation';

const noop = () => undefined;

type Props = { userId: string; companyId: string };

/**
 * Rozhovor s Bárou, hlavní obrazovka (#171): věta o změnách, záznamy dne, průběžně psaná odpověď
 * a lišta pro psaní. Co Bára říká právě teď, se objevuje po slovech. Seznam stojí dole u nejnovějšího a čtenáře, který odjel výš, nestrhne.
 * TODO(#282): mikrofon. TODO(#171): Šuplík v pilulce.
 */
export function ConversationScreen({ userId, companyId }: Props) {
  const { pages, draft, settledSeq, loading, error, clearSendError, send, seen, retry, loadOlder } = useConversation(userId, companyId);
  const [text, setText] = useState('');
  // Funkce v useState se zavolá jen jednou: aura se nepřepočítává při každém písmenu.
  const [now] = useState(() => new Date());
  const startAtNewest = useStartAtNewest<ConversationRow>(noop);
  const onViewableItemsChanged = useReportSeen(seen);
  useAnnouncement(error);
  // Věty, které už Bára dořekla: po návratu do seznamu se nepřehrávají znovu a koule už mlčí.
  const [said, setSaid] = useState<ReadonlyMap<string, string>>(new Map());
  const onSpoken = useCallback((key: string, spoken: string) => setSaid((current) => new Map(current).set(key, spoken.trim())), []);
  const rows = useMemo(() => (pages ? conversationRows(pages, draft, settledSeq) : []), [pages, draft, settledSeq]);
  const speaking = (row: ConversationRow) => row.arriving && said.get(row.key) !== row.text.trim();
  // VoiceOver nový text sám neohlásí; čtečka dostane celou hotovou větu.
  useAnnouncement(rows.findLast((row) => row.arriving && row.complete)?.text);

  async function submit() {
    const message = text.trim();
    if (message === '') return;
    setText('');
    // Neodeslaný text se vrátí do pole, další odeslání ho pošle se stejným ID. Co mezitím přibylo, zůstává.
    if (!(await send(message))) setText((current) => (current === '' ? message : `${message} ${current}`));
  }

  const previous = pages?.at(-1)?.previous_day;

  return (
    <View style={styles.screen}>
      <Aura at={now} />
      <SafeAreaView edges={['top', 'left', 'right', 'bottom']} style={styles.fill}>
        <KeyboardAvoidingView behavior={Platform.OS === 'ios' ? 'padding' : undefined} style={styles.fill}>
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
              renderItem={({ item }) => rowViews[item.author](item, speaking(item), onSpoken)}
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
          {error ? (
            <View style={styles.error}>
              <InfoStrip kind="warning" message={error} />
            </View>
          ) : null}
          <View style={styles.bar}>
            <AskBar
              kind="conversation"
              voice="idle"
              text={text}
              onChangeText={(value) => {
                setText(value);
                if (value === '') clearSendError();
              }}
              onSend={() => void submit()}
              onMicrophonePress={noop}
              onCancelRecording={noop}
              onLockRecording={noop}
            />
          </View>
        </KeyboardAvoidingView>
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
