import { useRouter } from 'expo-router';
import { Platform, StyleSheet, Text, View } from 'react-native';
import { offlineMessage } from '@/connectivity/offlineTexts';
import { useOnline } from '@/connectivity/useOnline';
// TODO(#889): kalendářní pomůcky do sdíleného modulu mimo rozhovor.
import { calendarDay, spokenDate } from '@/conversation/blocks/calendar/calendarDates';
import { dayTileOf } from '@/conversation/blocks/calendar/dayTile';
import { AskBar } from '@/ui/bar/AskBar';
import { Button } from '@/ui/controls/button/Button';
import { DayRow } from '@/ui/drawer/dayRow/DayRow';
import { EmptyState } from '@/ui/drawer/emptyState/EmptyState';
import { RowGroup } from '@/ui/drawer/rowGroup/RowGroup';
import { useLeaveOnce } from '@/ui/screen/useLeaveOnce';
import { SheetSurface } from '@/ui/sheet/SheetSurface';
import { InfoStrip } from '@/ui/status/strip/InfoStrip';
import { colors, spacing, typography } from '@/ui/theme';
import { drawerTexts } from '../drawerTexts';
import { useDrawer, type DrawerState } from '../source/useDrawer';
import { DrawerStatus } from '../status/DrawerStatus';

const noop = () => undefined;

/**
 * Vstup do šuplíku (#878, návrh 10a): spodní list přes rozhovor s posledními dny a cestou do
 * celého šuplíku. Modální je trasa sama (průhledná, `(app)/_layout`), obrazovka proto kreslí jen
 * povrch listu, ne další `Modal`; systémové Zpět na Androidu řeší zásobník. Celý šuplík list
 * nahradí (`replace`), „Zpět k Báře“ z něj tak vede rovnou do rozhovoru a list nezůstane viset
 * nad ním. Odejít jde jen jednou: druhé ťuknutí už druhé `back` ani `replace` nepošle.
 */
export function DrawerEntryScreen({ companyId }: { companyId: string }) {
  const router = useRouter();
  const state = useDrawer(companyId);
  const online = useOnline();
  const once = useLeaveOnce();

  // Na iOS je lišta „nejsi online“ pod ztmavením listu a čtečka ji přeskočí, řekne to tedy list.
  // Na Androidu zůstává lišta nad průhlednou trasou vidět a TalkBack ji přečte, list by větu řekl podruhé.
  const offline = !online && Platform.OS === 'ios';

  // TODO(#290): ťuknutí na den otevře detail dne (`onOpenDay`).
  return (
    <DrawerEntryView
      state={state}
      offline={offline}
      onClose={once(() => router.back())}
      onOpenWhole={once(() => router.replace({ pathname: '/(app)/companies/[company]/drawer/all', params: { company: companyId } }))}
    />
  );
}

type ViewProps = {
  state: DrawerState;
  /** Aplikace není online a lišta „nejsi online“ je pod ztmavením (iOS), řekne to tedy list. Na Androidu lišta vidět zůstává. */
  offline?: boolean;
  onClose: () => void;
  onOpenWhole: () => void;
  /** Bez něj řádek dne není tlačítko, jen se čte. */
  onOpenDay?: (date: string) => void;
};

/**
 * Podoba vstupu nad daty odkudkoli (obrazovka, Storybook): povrch listu, který vyplní místo, které
 * dostane. Řádek dne je nadpis ze serveru („Dnes · 11 věcí“), aplikace ho neskládá; dnešek pozná
 * podle dneška firmy z odpovědi, ne podle hodin telefonu. Bez signálu to list na iOS řekne sám, pokud
 * už o neúspěchu nemluví chyba čtení. TODO(#290): věta dne pod nadpisem. Lišta hledání je zatím
 * v klidu a nic nepřijme. TODO(#849): hledání přes Báru.
 */
export function DrawerEntryView({ state, offline = false, onClose, onOpenWhole, onOpenDay }: ViewProps) {
  const { drawer } = state;

  return (
    <SheetSurface title={drawerTexts.title} onClose={onClose}>
      {offline && state.failure === null ? <InfoStrip kind="warning" message={offlineMessage} /> : null}
      <DrawerStatus state={state} />
      {drawer ? (
        <View style={styles.days}>
          <Text accessibilityRole="header" style={styles.heading}>
            {drawerTexts.recentDays}
          </Text>
          {drawer.recent_days.length === 0 ? (
            <EmptyState {...drawerTexts.noDays} />
          ) : (
            <RowGroup>
              {drawer.recent_days.map(({ date, line }) => {
                const day = calendarDay(date);
                const { when, tile } = dayTileOf(day, drawer.today);

                return <DayRow key={date} when={when} dayName={tile.label} dayNumber={tile.number} spokenDate={spokenDate(day)} title={line} onPress={onOpenDay && (() => onOpenDay(date))} />;
              })}
            </RowGroup>
          )}
        </View>
      ) : null}
      <Button label={drawerTexts.openWhole} variant="secondary" onPress={onOpenWhole} />
      <AskBar kind="search" text="" disabled onChangeText={noop} onSend={noop} onMicrophonePress={noop} onCancelRecording={noop} onLockRecording={noop} />
    </SheetSurface>
  );
}

const styles = StyleSheet.create({
  days: { gap: spacing.sm },
  heading: { ...typography.sectionTitle, color: colors.text.ink },
});
