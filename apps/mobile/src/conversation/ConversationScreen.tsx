import { useIsFocused, useRouter } from 'expo-router';
import { useCallback, useEffect, useMemo, useState } from 'react';
import { ActivityIndicator, FlatList, Keyboard, Platform, Pressable, StyleSheet, Text, View } from 'react-native';
import { SafeAreaView } from 'react-native-safe-area-context';
import { AccountDeletionStrip } from '@/account/deletion/AccountDeletionStrip';
import { OpenDocumentPdf } from '@/documents/pdf/OpenDocumentPdf';
import { PhoneContactName } from '@/contacts/name/PhoneContactName';
import type { DrawerSectionName } from '@/drawer/sections/drawerSection';
import { detailHref } from '@/calendar/detail/detailKinds';
import type { DetailRequest } from '@/calendar/detail/detailModule';
import { personHref } from '@/drawer/sections/people/personHref';
import { ProtocolLink } from '@/conversation/blocks/kinds/handoverProtocol/ProtocolLink';
import { protocolHref } from '@/handover/protocolHref';
import { OpenPaperPdf } from '@/documents/pdf/OpenPaperPdf';
import { withOrigin } from '@/drawer/records/row/recordOrigin';
import type { PhonePhoto } from '@/photos/PhonePhotos';
import { useServices } from '@/services/ServicesContext';
import { useAssistantRefresh } from '@/session/assistant/SessionAssistant';
import { useAssistant } from '@/ui/identity/assistant/assistantIdentity';
import { useReaderGender } from '@/session/useReaderGender';
import { useStartAtNewest } from '@/room/messages/scroll/useStartAtNewest';
import { AskBar } from '@/ui/bar/AskBar';
import { Button } from '@/ui/controls/button/Button';
import { PinnedCard } from '@/ui/conversation/pinnedCard/PinnedCard';
import { ConversationHeader } from '@/ui/headers/conversation/ConversationHeader';
import { Aura } from '@/ui/identity/aura/Aura';
import { ScreenKeyboardAvoidingView } from '@/ui/screen/ScreenKeyboardAvoidingView';
import { InfoStrip } from '@/ui/status/strip/InfoStrip';
import { colors, minimumTouchTarget, spacing, textColorStyle, typography } from '@/ui/theme';
import { absenceTexts } from './absence/absenceTexts';
import { useAbsence } from './absence/useAbsence';
import { AttachedPhoto } from './composer/photo/AttachedPhoto';
import { PhotoSheet } from './composer/photo/PhotoSheet';
import { usePhotoAttachment } from './composer/photo/usePhotoAttachment';
import { useComposer } from './composer/useComposer';
import { conversationTexts } from './conversationTexts';
import { useFailuresInView } from './failures/useFailuresInView';
import { useOpenWhenShown } from './pinned/useOpenWhenShown';
import { PIN_INSET, usePinnedCard } from './pinned/usePinnedCard';
import type { RoomOpening } from './proposals/conversationProposals';
import { issuedDocumentsOf } from './proposals/issued/issuedDocuments';
import { AttachedCard } from './proposals/reply/AttachedCard';
import { useCardReply } from './proposals/reply/useCardReply';
import { SignatureSheet } from './proposals/signature/SignatureSheet';
import { useSignatureConfirmation } from './proposals/signature/useSignatureConfirmation';
import { useSignaturePrompt, useSignatureSignals } from './proposals/signature/useSignaturePrompt';
import { useProposals } from './proposals/useProposals';
import { isSpeaking } from './rows/cardReveal';
import { conversationRows, proposalRowKey, shownProposals, type ConversationRow } from './rows/conversationRows';
import { renderRow } from './rows/renderRow';
import { useCardReveal } from './rows/useCardReveal';
import { useSentenceAnnouncement } from './rows/useSentenceAnnouncement';
import { useQuickReplies } from './quickReplies/useQuickReplies';
import { seenViewability, useReportSeen } from './seen/useReportSeen';
import { readAloudBlocked } from './speech/readAloudBlocked';
import { useSpeech } from './speech/useSpeech';
import { VoicePanel } from './speech/VoicePanel';
import { placeThinking, showsThinking } from './thinking/placeThinking';
import { useConversation } from './useConversation';

const noop = () => undefined;

/** Odeslání, které začalo (ne `false`), oznámí `started`; seznam podle toho sjede dolů. */
const sendCounted =
  (send: (text: string, photo: PhonePhoto | null) => Promise<boolean> | false, started: () => void) =>
  (text: string, photo: PhonePhoto | null) => {
    const delivery = send(text, photo);
    if (delivery !== false) started();

    return delivery;
  };

type Props = { userId: string; companyId: string };

/**
 * Rozhovor s Bárou, hlavní obrazovka (#171): věta o změnách, záznamy dne, karty návrhů, průběžně
 * psaná odpověď a lišta pro psaní. Co Bára říká právě teď, se objevuje po slovech. Seznam stojí dole u nejnovějšího a čtenáře, který odjel výš, nestrhne.
 * Pilulka Šuplík otevře vstup do šuplíku (#878). TODO(#282): mikrofon.
 */
export function ConversationScreen({ userId, companyId }: Props) {
  // Jiný účet nebo firma je jiný rozhovor: stav prvního (vyřízené návrhy, věty, ohlášení) do něj nepatří.
  return <Conversation key={`${userId}:${companyId}`} userId={userId} companyId={companyId} />;
}

function Conversation({ userId, companyId }: Props) {
  // Místnost rozhovor překryje, ale Stack ho nechá připojený: co se děje pod ní, čtenář nevidí ani neslyší.
  const focused = useIsFocused();
  const signals = useSignatureSignals(focused);
  const { pages, draft, settledSeq, newestSeq, endedTurns, liveTurns, thinking, forgotten, loading, error, clearSendError, explainBusy, send, seen, refreshToday, supersededToday, retry, loadOlder } = useConversation(userId, companyId, signals.note);
  const speech = useSpeech(companyId, focused, refreshToday);
  const speechBlocked = readAloudBlocked(pages ?? []);
  // Funkce v useState se zavolá jen jednou: aura se nepřepočítává při každém písmenu.
  const [now] = useState(() => new Date());
  // Po každém odeslání (lišta, rychlá odpověď, „Shrň mi den“ z karty uprostřed historie) seznam sjede k odpovědi.
  const [sent, setSent] = useState(0);
  const startAtNewest = useStartAtNewest<ConversationRow>(noop, { sent, followsKeyboard: false });
  // Věty, které už Bára dořekla: po návratu do seznamu se nepřehrávají znovu a koule už mlčí.
  const [said, setSaid] = useState<ReadonlyMap<string, string>>(new Map());
  const onSpoken = useCallback((key: string, spoken: string) => setSaid((current) => new Map(current).set(key, spoken.trim())), []);
  const reader = useReaderGender();
  const { proposals, isNew, cards, noteShown, error: proposalsError } = useProposals(userId, companyId, newestSeq, pages?.[0]?.date ?? null, focused, supersededToday, refreshToday, forgotten, reader);
  // Karta, ke které se odpovídá (7j): text z lišty je odpověď na ni, jinak zpráva Báře.
  const attachment = usePhotoAttachment(useServices().photos);
  const reply = useCardReply(proposals, cards, attachment.photo !== null);
  // Schválení s podpisem zařízení nejdřív otevře potvrzovací list (#1784).
  const signature = useSignatureConfirmation(cards);
  // Server požádal o podpis karty (#1811): list se otevře sám, jen když je rozhovor na popředí.
  useSignaturePrompt({ signals, proposals, choose: signature.cards.choose, pending: signature.pending, reader, focused });
  const { shownText, waiting, onChangeText, submit, sendText, sendingPhoto } = useComposer(sendCounted(reply.send ?? send, () => {
    // Každá odeslaná zpráva (lišta, rychlá odpověď, „Ukončit“ i odpověď na kartu) umlčí čtení.
    speech.stop();
    setSent((count) => count + 1);
  }), attachment, clearSendError, explainBusy);
  const quickReplies = useQuickReplies(sendText, reply.attached);
  // Pruh nepřítomnosti (#1608): „Ukončit“ pošle Báře zprávu stejnou cestou jako lišta.
  const { absence, ending, end } = useAbsence(pages?.[0], { ended: endedTurns, live: liveTurns }, sendText, refreshToday);
  const assistant = useAssistant();
  const allRows = useMemo(
    () => (pages ? placeThinking(conversationRows(pages, draft, settledSeq, proposals, isNew, liveTurns, assistant), pages, thinking) : []),
    [pages, draft, settledSeq, proposals, isNew, liveTurns, thinking, assistant],
  );
  // Dořečená věta smazaného tahu v paměti nezůstane; klíč je `tah:pořadí`, mimo tah ID záznamu. Pozdní odpověď
  // smazaného tahu, která řádek s textem má, si ji nechá, jinak by „mluvila“ pořád.
  const gone = [...said.keys()].filter((key) => forgotten.has(key.split(':')[0] ?? key) && !allRows.some((row) => row.key === key && row.text !== ''));
  if (gone.length > 0) setSaid(new Map([...said].filter(([key]) => !gone.includes(key))));
  const { rows, seenLimit, announcedCards } = useCardReveal(allRows, said, endedTurns, thinking.round?.turnId ?? null);
  const reportSeen = useReportSeen(seen, rows, seenLimit, focused);
  // Seznam je do dojetí k nejnovějšímu skrytý i čtečce.
  const pinned = usePinnedCard({ rows, stateOf: cards.stateOf, list: startAtNewest.ref, settled: !startAtNewest.accessibilityElementsHidden, focused });
  const { onViewableItemsChanged: notePinned } = pinned;
  const onViewableItemsChanged = useCallback(
    (viewable: { viewableItems: readonly { item: ConversationRow }[] }) => {
      reportSeen(viewable);
      notePinned(viewable);
    },
    [notePinned, reportSeen],
  );
  const speaking = (row: ConversationRow) => isSpeaking(row, said);
  // Předání po neúspěšném tahu odkazuje na karty, které tah založil (#1726): vede jen na kartu, která je v načteném rozhovoru.
  const cardLinks = {
    has: (proposalId: string) => rows.some(({ key }) => key === proposalRowKey(proposalId)),
    open: (proposalId: string) => pinned.goToRow(proposalRowKey(proposalId)),
  };
  // Doklady, které karty načtených dnů vystavily (#1508): pod stopou karty nebo na jejím místě „Otevřít PDF“.
  const issued = useMemo(() => issuedDocumentsOf(pages ?? []), [pages]);
  const issuedPdf = (proposalId: string) => {
    const document = issued.get(proposalId);

    return document === undefined ? null : <OpenDocumentPdf companyId={companyId} documentId={document.id} title={document.title} />;
  };
  const contactName = (phone: string) => <PhoneContactName phone={phone} companyId={companyId} />;
  const thinkingNow = showsThinking(rows);
  const quietState = thinkingNow ? 'thinkingBelow' : 'silent';
  // Věta z bloku (rychlá odpověď, „Shrň mi den“) teď odejít nesmí ani tehdy, když Bára přemýšlí; psát do lišty jde dál.
  const replyActions = { ...quickReplies, busy: quickReplies.busy || thinkingNow };
  const router = useRouter();
  // `navigate`, ne `push`: druhé ťuknutí rukavicí neotevře tutéž místnost podruhé a „Zpět k Báře“ vede rovnou sem.
  // „Napíšu sám“ z karty (#184) otevře tutéž místnost s `write=1`: pole pro zprávu má hned kurzor.
  const openRoom = (room: string, opening?: RoomOpening) =>
    router.navigate({ pathname: '/(app)/companies/[company]/rooms/[room]', params: { company: companyId, room, ...(opening?.writing ? { write: '1' } : {}) } });
  const openSection = (section: DrawerSectionName) =>
    router.navigate({ pathname: '/(app)/companies/[company]/drawer/sections/[section]', params: { company: companyId, section } });
  const openPerson = (person: string) => router.navigate(personHref(companyId, person));
  const protocolLink = (protocol: string) => <ProtocolLink companyId={companyId} protocolId={protocol} onOpen={() => router.navigate(withOrigin(protocolHref(companyId, protocol), 'conversation'))} />;
  const paperPdf = (paper: string, title: string) => <OpenPaperPdf companyId={companyId} paperId={paper} title={title} />;
  // Detail po klepnutí na kalendář je list přes rozhovor; `navigate` jako u místnosti, druhé ťuknutí rukavicí ho neotevře podruhé.
  const openDetail = (request: DetailRequest) => router.navigate(detailHref(companyId, request));
  // List šuplíku vyjede přes rozhovor: vytažená klávesnice by zůstala trčet nad ním, proto ji pilulka zavře.
  const openDrawer = () => {
    Keyboard.dismiss();
    router.navigate({ pathname: '/(app)/companies/[company]/drawer', params: { company: companyId } });
  };
  // Klávesnice by zůstala trčet nad listem jako u šuplíku; čtení nahlas by šlo do focení.
  const openCamera = () => {
    speech.stop();
    Keyboard.dismiss();
    attachment.open();
  };
  const openCardWhenShown = useOpenWhenShown(cardLinks);
  useSentenceAnnouncement(rows, announcedCards, focused);
  // Parťák si ve svém tahu mohl změnit jméno (výběr dvojice): po tahu se načte znovu (#457).
  useAssistantRefresh(endedTurns);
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
            baraState={rows.some(speaking) ? 'speaking' : quietState}
            action={{ kind: 'drawer', label: conversationTexts.drawer, onPress: openDrawer }}
            subtitle={absence ? absenceTexts.subtitle(absence) : undefined}
          />
          {absence ? (
            <View style={styles.absence}>
              <InfoStrip
                kind="absence"
                message={absenceTexts.strip(absence)}
                action={{ label: absenceTexts.end, accessibilityLabel: absenceTexts.endLabel, hint: absenceTexts.endHint(assistant), disabled: ending, onPress: () => void end() }}
              />
            </View>
          ) : null}
          <AccountDeletionStrip companyId={companyId} focused={focused} onCard={openCardWhenShown} />
          {pages === null ? (
            <View style={styles.center}>
              {loading ? (
                <ActivityIndicator accessibilityLabel={conversationTexts.loading} color={colors.text.inkSoft} />
              ) : (
                <Button label={conversationTexts.retry} variant="secondary" size="S" onPress={retry} />
              )}
            </View>
          ) : (
            <View style={styles.fill}>
              {pinned.card && pinned.message !== null ? (
                <View style={styles.pinned} onLayout={pinned.onPinLayout}>
                  <PinnedCard message={pinned.message} hint={conversationTexts.pinnedCard.hint} onPress={pinned.goToCard} />
                </View>
              ) : null}
              <FlatList
                {...startAtNewest}
                onScrollBeginDrag={() => {
                  startAtNewest.onScrollBeginDrag();
                  pinned.stopGoingToCard();
                }}
                style={[styles.fill, startAtNewest.style]}
                data={rows}
                keyExtractor={(row) => row.key}
                renderItem={({ item }) => renderRow(item, speaking(item), { readAloud: speech.read, readAloudBlocked: speechBlocked, onSpoken, proposals: signature.cards, openRoom, openSection, openPerson, protocolLink, paperPdf, openDetail, anchorCard: pinned.anchorCard, reader, replyAttachment: reply.attachmentOf, cardLinks, quickReplies: replyActions, issuedPdf, contactName })}
                extraData={replyActions.busy}
                ListHeaderComponent={
                  previous ? (
                    <Pressable accessibilityRole="button" onPress={loadOlder} style={styles.previous}>
                      <Text style={styles.previousLine}>{previous.line}</Text>
                    </Pressable>
                  ) : undefined
                }
                contentContainerStyle={[styles.rows, pinned.card && { paddingTop: pinned.clearance }]}
                keyboardShouldPersistTaps="handled"
                maintainVisibleContentPosition={{ minIndexForVisible: 0 }}
                viewabilityConfig={seenViewability}
                onViewableItemsChanged={onViewableItemsChanged}
                onScrollToIndexFailed={pinned.onScrollToIndexFailed}
              />
            </View>
          )}
          {problem ? (
            <View style={styles.error}>
              <InfoStrip kind="warning" message={problem} />
            </View>
          ) : null}
          <View style={styles.bar}>
            <VoicePanel state={speech.state} blocked={speechBlocked} stop={speech.stop} />
            {reply.attached ? <AttachedCard onDetach={reply.detach} disabled={reply.busy} /> : null}
            {attachment.photo ? <AttachedPhoto photo={attachment.photo} sending={sendingPhoto} beforeCard={reply.refused} onRemove={attachment.remove} /> : null}
            <AskBar
              kind="conversation"
              voice="idle"
              text={shownText}
              disabled={waiting}
              onChangeText={(text) => {
                speech.stop();
                onChangeText(text);
              }}
              onSend={() => void submit()}
              attached={attachment.photo !== null}
              onCamera={attachment.available && attachment.photo === null && !reply.attached ? openCamera : undefined}
              onMicrophonePress={speech.stop}
              onCancelRecording={noop}
              onLockRecording={noop}
            />
          </View>
        </ScreenKeyboardAvoidingView>
      </SafeAreaView>
      <PhotoSheet visible={attachment.choosing} problem={attachment.problem} onChoose={(origin) => void attachment.choose(origin)} onClose={attachment.close} />
      <SignatureSheet proposal={signature.pending} reader={reader} method={signature.method} onConfirm={signature.confirm} onClose={signature.close} />
    </View>
  );
}

const styles = StyleSheet.create({
  screen: { flex: 1, backgroundColor: colors.fill.paper },
  fill: { flex: 1 },
  center: { flex: 1, alignItems: 'center', justifyContent: 'center' },
  rows: { padding: spacing.l, gap: spacing.m },
  // Nad seznamem, ne v něm: objevení ani zmizení nepohne tím, co řemeslník čte. Před seznamem v pořadí čtečky.
  pinned: { position: 'absolute', top: PIN_INSET, left: spacing.l, right: spacing.l, zIndex: 1 },
  previous: { alignSelf: 'center', justifyContent: 'center', minHeight: minimumTouchTarget },
  previousLine: { ...typography.callout, ...textColorStyle(colors.text.inkSoft) },
  absence: { paddingHorizontal: spacing.l, paddingBottom: spacing.s },
  error: { paddingHorizontal: spacing.l, paddingBottom: spacing.s },
  bar: { paddingHorizontal: spacing.l, paddingBottom: spacing.s, gap: spacing.s },
});
