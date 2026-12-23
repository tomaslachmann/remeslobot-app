import { ActivityIndicator, ScrollView, StyleSheet, useWindowDimensions, View } from 'react-native';
import { SafeAreaView } from 'react-native-safe-area-context';
import { Button } from '@/ui/controls/button/Button';
import { FilterPills } from '@/ui/controls/filterPills/FilterPills';
import { EmptyState } from '@/ui/drawer/emptyState/EmptyState';
import { HeaderPill } from '@/ui/headers/pill/HeaderPill';
import { RoomHeader } from '@/ui/headers/room/RoomHeader';
import { RoomWash } from '@/ui/headers/room/RoomWash';
import { ScreenKeyboardAvoidingView } from '@/ui/screen/ScreenKeyboardAvoidingView';
import { InfoStrip } from '@/ui/status/strip/InfoStrip';
import { colors, spacing } from '@/ui/theme';
import { useAssistant } from '@/ui/identity/assistant/assistantIdentity';
import { ContactRefusedNotice } from '@/people/contactRefusal/ContactRefusedNotice';
import { mapHint, openMap } from '@/places/map/openMap';
import { AssignmentPanel } from './assignment/AssignmentPanel';
import { UnassignPanel } from './assignment/unassign/UnassignPanel';
import type { UnassignState } from './assignment/unassign/useRoomUnassign';
import type { AssignmentState } from './assignment/useRoomAssignment';
import { RoomComposer } from './composer/RoomComposer';
import type { ComposerState } from './composer/useRoomComposer';
import { jobOfOption, jobOptions, optionOfJob } from './header/jobFilter';
import { roomContext, roomPerson, roomSite } from './header/roomPerson';
import type { RoomHistoryState } from './history/useRoomHistory';
import { RoomMessages } from './messages/RoomMessages';
import { ReplyModeSwitch } from './replyMode/ReplyModeSwitch';
import type { ReplyModeState } from './replyMode/useRoomReplyMode';
import { roomTexts } from './roomTexts';

/** Kolik z výšky okna zůstane vždy historii, ať je vidět aspoň poslední zpráva. */
const HISTORY_MIN_SHARE = 0.16;

type Props = {
  state: RoomHistoryState;
  composer: ComposerState;
  /** Přiřazení místnosti bez člověka a věta po něm (#477). */
  assignment: AssignmentState;
  /** Vrácení chybného přiřazení (#479). */
  unassign: UnassignState;
  /** „Mluvím jen já“ (#184); bez něj (místnost bez člověka, ukázky) se přepínač neukáže. */
  replyMode?: ReplyModeState | null;
  /** Otevřeno k psaní („Napíšu sám“ z karty): pole pro zprávu má hned kurzor. */
  writing?: boolean;
  now: Date;
  onBack: () => void;
  onNarrow: (jobId: string | null) => void;
  onOlder: () => void;
  onRetry: () => void;
  /** Jak otevřít jinou místnost (vrácenou); `null`, když je to tahle. */
  openRoom: (roomId: string) => (() => void) | null;
};

/**
 * Místnost se zákazníkem (17a „Rozhovor tří · všechno“): podklad v barvě člověka, hlavička
 * s pilulkou Báry, v místnosti bez člověka volba přiřazení (#477), po přiřazení jeho vrácení (#479), přepínač „Mluvím jen já“ (#184), filtr zakázek a historie, ve které je u každé zprávy autor a kanál. Pod hlavičkou
 * je jediný proužek se zákazem kontaktu (#1038): zákazník nechce zprávy od Báry; když jde psát, i že od řemeslníka odejde.
 * Bez signálu zůstanou poslední data, řekne to lišta (27d, ADR 0043; `useRoomHistory`); jiná chyba
 * řekne, co se stalo.
 * Hlavička, pruhy a přepínač nad historií jsou v posuvném bloku, který se při nedostatku místa (velké písmo, klávesnice)
 * stlačí jako první; historie si drží `HISTORY_MIN_SHARE` výšky a psaní je vždy celé.
 * Pod historií je psaní zákazníkovi (17b). Klávesnice ho nesmí zakrýt: `behavior` platí na obou
 * systémech, aplikace je na Androidu edge-to-edge a okno se pro klávesnici nezmenšuje (Expo,
 * Keyboard handling); hlavička navigace nad místností není, posun pod lištou „nejsi online“ řeší
 * `ScreenKeyboardAvoidingView`.
 */
export function RoomView({ state, composer, assignment, unassign, replyMode = null, writing = false, now, onBack, onNarrow, onOlder, onRetry, openRoom }: Props) {
  const { room, jobId, messages, loading, failure } = state;
  const assistant = useAssistant();
  const { height } = useWindowDimensions();
  const back = { label: roomTexts.back(assistant), title: assistant.name, onPress: onBack };
  const site = room ? roomSite(room, jobId) : null;

  return (
    <View style={styles.screen}>
      {room ? <RoomWash personId={roomPerson(room).personId} /> : null}
      <SafeAreaView edges={['top', 'left', 'right', 'bottom']} style={styles.fill}>
        <ScreenKeyboardAvoidingView behavior="padding" style={styles.fill}>
          <ScrollView style={styles.top} keyboardShouldPersistTaps="handled">
            {room ? (
              <RoomHeader back={back} person={roomPerson(room)} context={roomContext(room, jobId, assistant)} />
            ) : (
              <View style={styles.bare}>
                <HeaderPill kind="bara" {...back} />
              </View>
            )}
            <ContactRefusedNotice person={room?.person} sendable={composer.offered.length > 0} style={styles.refusal} />
            {room ? <AssignmentPanel unassigned={room.person === null} assignment={assignment} now={now} /> : null}
            {room ? <UnassignPanel rooms={room.assigned_rooms ?? []} unassign={unassign} now={now} openRoom={openRoom} /> : null}
            {replyMode ? <ReplyModeSwitch replyMode={replyMode} /> : null}
            {room && room.jobs.length > 0 ? (
              <View style={styles.filter}>
                <FilterPills label={roomTexts.filter} options={jobOptions(room)} value={optionOfJob(jobId)} onChange={(value) => onNarrow(jobOfOption(value))} />
              </View>
            ) : null}
            {site ? (
              <View style={styles.site}>
                <Button label={site.label} variant="secondary" size="M" icon="navigate" accessibilityHint={mapHint} onPress={() => void openMap(site.address)} />
              </View>
            ) : null}
            {failure ? (
              <View style={styles.failure}>
                <InfoStrip kind="warning" message={failure.message} />
                <Button label={roomTexts.retry} variant="secondary" size="S" busy={loading} onPress={onRetry} />
              </View>
            ) : null}
          </ScrollView>
          <View style={[styles.fill, { minHeight: height * HISTORY_MIN_SHARE }]}>
            {messages === null ? (
              <View style={styles.center}>{loading ? <ActivityIndicator accessibilityLabel={roomTexts.loading} color={colors.text.ink} size="large" /> : null}</View>
            ) : messages.length === 0 ? (
              <View style={styles.empty}>
                <EmptyState {...(jobId === null ? roomTexts.empty : roomTexts.emptyJob)} />
              </View>
            ) : (
              <RoomMessages roomId={state.room?.id ?? ''} messages={messages} now={now} loadingOlder={loading} onReachTop={onOlder} undoPhases={composer.undoPhases} sending={composer.sending} sent={composer.sent} onUndo={composer.undo} />
            )}
          </View>
          {room ? <RoomComposer room={room} composer={composer} writing={writing} /> : null}
        </ScreenKeyboardAvoidingView>
      </SafeAreaView>
    </View>
  );
}

const styles = StyleSheet.create({
  screen: { flex: 1, backgroundColor: colors.fill.paper },
  fill: { flex: 1 },
  top: { flexGrow: 0 },
  bare: { alignItems: 'flex-start', paddingTop: spacing.xxs, paddingBottom: spacing.s, paddingHorizontal: spacing.l },
  refusal: { paddingHorizontal: spacing.l, paddingBottom: spacing.s },
  filter: { paddingHorizontal: spacing.l, paddingBottom: spacing.s },
  site: { paddingHorizontal: spacing.l, paddingBottom: spacing.s, alignItems: 'flex-start' },
  failure: { paddingHorizontal: spacing.l, paddingBottom: spacing.s, gap: spacing.s, alignItems: 'flex-start' },
  center: { flex: 1, alignItems: 'center', justifyContent: 'center' },
  empty: { flex: 1, justifyContent: 'flex-end', padding: spacing.l },
});
