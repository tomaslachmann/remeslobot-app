import { useRouter } from 'expo-router';
import { StyleSheet, Text, View } from 'react-native';
import { calendarDay, spokenDate } from '@/conversation/blocks/calendar/calendarDates';
import { dayTileOf } from '@/conversation/blocks/calendar/dayTile';
import { AskBar } from '@/ui/bar/AskBar';
import { Button } from '@/ui/controls/button/Button';
import { DayRow } from '@/ui/drawer/dayRow/DayRow';
import { EmptyState } from '@/ui/drawer/emptyState/EmptyState';
import { RowGroup } from '@/ui/drawer/rowGroup/RowGroup';
import { BottomSheet } from '@/ui/sheet/BottomSheet';
import { colors, spacing, typography } from '@/ui/theme';
import { drawerTexts } from '../drawerTexts';
import { useDrawer, type DrawerState } from '../source/useDrawer';
import { DrawerStatus } from '../status/DrawerStatus';

const noop = () => undefined;

/**
 * Vstup do šuplíku (#878, návrh 10a): spodní list přes rozhovor s posledními dny a cestou do
 * celého šuplíku. Celý šuplík list nahradí (`replace`), „Zpět k Báře“ z něj tak vede rovnou do
 * rozhovoru a list nezůstane viset nad ním.
 */
export function DrawerEntryScreen({ companyId }: { companyId: string }) {
  const router = useRouter();
  const state = useDrawer(companyId);

  return (
    <DrawerEntryView
      state={state}
      onClose={() => router.back()}
      onOpenWhole={() => router.replace({ pathname: '/(app)/companies/[company]/drawer/all', params: { company: companyId } })}
      // TODO(#290): ťuknutí na den otevře detail dne.
      onOpenDay={noop}
    />
  );
}

type ViewProps = {
  state: DrawerState;
  onClose: () => void;
  onOpenWhole: () => void;
  onOpenDay: (date: string) => void;
};

/**
 * Podoba vstupu nad daty odkudkoli (obrazovka, Storybook). Řádek dne je nadpis ze serveru
 * („Dnes · 11 věcí“), aplikace ho neskládá; dnešek pozná podle dneška firmy z odpovědi, ne podle
 * hodin telefonu. TODO(#290): věta dne pod nadpisem. Lišta hledání je zatím v klidu a nic nepřijme.
 * TODO(#849): hledání přes Báru.
 */
export function DrawerEntryView({ state, onClose, onOpenWhole, onOpenDay }: ViewProps) {
  const { drawer } = state;

  return (
    <BottomSheet visible title={drawerTexts.title} onClose={onClose}>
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

                return <DayRow key={date} when={when} dayName={tile.label} dayNumber={tile.number} spokenDate={spokenDate(day)} title={line} onPress={() => onOpenDay(date)} />;
              })}
            </RowGroup>
          )}
        </View>
      ) : null}
      <Button label={drawerTexts.openWhole} variant="secondary" onPress={onOpenWhole} />
      <AskBar kind="search" text="" disabled onChangeText={noop} onSend={noop} onMicrophonePress={noop} onCancelRecording={noop} onLockRecording={noop} />
    </BottomSheet>
  );
}

const styles = StyleSheet.create({
  days: { gap: spacing.sm },
  heading: { ...typography.sectionTitle, color: colors.text.ink },
});
