import { ActivityIndicator, StyleSheet, View } from 'react-native';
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
import { ContactRefusedNotice } from '@/people/contactRefusal/ContactRefusedNotice';
import { mapHint, openMap } from '@/places/map/openMap';
import { RoomComposer } from './composer/RoomComposer';
import type { ComposerState } from './composer/useRoomComposer';
import { jobOfOption, jobOptions, optionOfJob } from './header/jobFilter';
import { roomContext, roomPerson, roomSite } from './header/roomPerson';
import type { RoomHistoryState } from './history/useRoomHistory';
import { RoomMessages } from './messages/RoomMessages';
import { roomTexts } from './roomTexts';

type Props = {
  state: RoomHistoryState;
  composer: ComposerState;
  now: Date;
  onBack: () => void;
  onNarrow: (jobId: string | null) => void;
  onOlder: () => void;
  onRetry: () => void;
};

/**
 * Místnost se zákazníkem (17a „Rozhovor tří · všechno“): podklad v barvě člověka, hlavička
 * s pilulkou Báry, filtr zakázek a historie, ve které je u každé zprávy autor a kanál. Pod hlavičkou
 * je trvale vidět zákaz kontaktu (#1038): zákazník nechce zprávy od Báry.
 * Bez signálu zůstanou poslední data, řekne to lišta (27d, ADR 0043; `useRoomHistory`); jiná chyba
 * řekne, co se stalo.
 * Pod historií je psaní zákazníkovi (17b). Klávesnice ho nesmí zakrýt: `behavior` platí na obou
 * systémech, aplikace je na Androidu edge-to-edge a okno se pro klávesnici nezmenšuje (Expo,
 * Keyboard handling); hlavička navigace nad místností není, posun pod lištou „nejsi online“ řeší
 * `ScreenKeyboardAvoidingView`.
 */
export function RoomView({ state, composer, now, onBack, onNarrow, onOlder, onRetry }: Props) {
  const { room, jobId, messages, loading, failure } = state;
  const back = { label: roomTexts.back, title: roomTexts.assistantName, onPress: onBack };
  const site = room ? roomSite(room, jobId) : null;

  return (
    <View style={styles.screen}>
      {room ? <RoomWash personId={roomPerson(room).personId} /> : null}
      <SafeAreaView edges={['top', 'left', 'right', 'bottom']} style={styles.fill}>
        {room ? (
          <RoomHeader back={back} person={roomPerson(room)} context={roomContext(room, jobId)} />
        ) : (
          <View style={styles.bare}>
            <HeaderPill kind="bara" {...back} />
          </View>
        )}
        {room?.person?.contact_refused === true ? (
          <View style={styles.refusal}>
            <ContactRefusedNotice person={room.person} />
          </View>
        ) : null}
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
        <ScreenKeyboardAvoidingView behavior="padding" style={styles.fill}>
          {messages === null ? (
            <View style={styles.center}>{loading ? <ActivityIndicator accessibilityLabel={roomTexts.loading} color={colors.text.ink} size="large" /> : null}</View>
          ) : messages.length === 0 ? (
            <View style={styles.empty}>
              <EmptyState {...(jobId === null ? roomTexts.empty : roomTexts.emptyJob)} />
            </View>
          ) : (
            <RoomMessages roomId={state.room?.id ?? ''} messages={messages} now={now} loadingOlder={loading} onReachTop={onOlder} undoPhases={composer.undoPhases} sending={composer.sending} sent={composer.sent} onUndo={composer.undo} />
          )}
          {room ? <RoomComposer room={room} composer={composer} /> : null}
        </ScreenKeyboardAvoidingView>
      </SafeAreaView>
    </View>
  );
}

const styles = StyleSheet.create({
  screen: { flex: 1, backgroundColor: colors.fill.paper },
  fill: { flex: 1 },
  bare: { alignItems: 'flex-start', paddingTop: spacing.xxs, paddingBottom: spacing.s, paddingHorizontal: spacing.l },
  refusal: { paddingHorizontal: spacing.l, paddingBottom: spacing.s },
  filter: { paddingHorizontal: spacing.l, paddingBottom: spacing.s },
  site: { paddingHorizontal: spacing.l, paddingBottom: spacing.s, alignItems: 'flex-start' },
  failure: { paddingHorizontal: spacing.l, paddingBottom: spacing.s, gap: spacing.s, alignItems: 'flex-start' },
  center: { flex: 1, alignItems: 'center', justifyContent: 'center' },
  empty: { flex: 1, justifyContent: 'flex-end', padding: spacing.l },
});
