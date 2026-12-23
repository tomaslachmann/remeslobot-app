import { useRouter } from 'expo-router';
import { useEffect, useMemo, type ReactNode } from 'react';
import { StyleSheet, Text, View } from 'react-native';
import { calendarDay, dateOf, spokenDate } from '@/time/calendar/calendarDates';
import { RowGroup } from '@/ui/drawer/rowGroup/RowGroup';
import { useLeaveOnce } from '@/ui/screen/useLeaveOnce';
import { colors, spacing, typography } from '@/ui/theme';
import { drawerTexts } from '../../drawerTexts';
import { RecordList } from '../../records/list/RecordList';
import type { RecordsState } from '../../records/useRecords';
import { useDrawer } from '../../source/useDrawer';
import type { DrawerSectionContentProps } from '../drawerSection';
import { stepFilterOf } from './kinds/stepKinds';
import { StepEntry } from './row/StepEntry';
import { logDays } from './silence/logDays';
import { SilentDayRow } from './silence/SilentDayRow';
import { useSilentDays, type SilentDay } from './silence/useSilentDays';
import { stepLogTexts } from './stepLogTexts';
import { useSteps, type DrawerStep, type LoggedStep } from './useSteps';

/**
 * Obsah přihrádky Co udělala Bára (#291, návrh 11h): kroky od nejnovějšího podle zvoleného druhu.
 * Ťuknutí na krok vede tam, kde se stal: do místnosti zákazníka, krok bez zákazníka do rozhovoru
 * s Bárou; jen jednou, druhé ťuknutí už nic nepošle. Ve „Vše“ je u dne i mlčení složené za den (#197). Dnešek pozná podle dneška firmy ze vstupu do
 * šuplíku, ne podle hodin telefonu.
 */
export function StepLogContent({ companyId, view }: DrawerSectionContentProps) {
  const router = useRouter();
  const once = useLeaveOnce();
  const { drawer } = useDrawer(companyId);
  const kind = stepFilterOf(view);
  const steps = useSteps(companyId, kind);
  const silence = useSilence(useSilentDays(companyId), steps);
  const openRoom = (roomId: string | null) =>
    once(() => (roomId === null ? router.dismissTo('/') : router.navigate({ pathname: '/(app)/companies/[company]/rooms/[room]', params: { company: companyId, room: roomId } })))();

  return (
    <StepLogList
      records={steps}
      // Mlčení není krok žádného druhu: je jen ve „Vše“.
      silent={kind === null ? silence : noSilence}
      today={drawer?.today ?? null}
      entry={(step) => <StepEntry key={step.id} companyId={companyId} step={step} onOpen={({ room_id }) => openRoom(room_id)} />}
      onOpenRoom={openRoom}
    />
  );
}

/**
 * Dny s mlčením pro deník: dočítá další stránky, dokud nesahají aspoň tak daleko jako načtené kroky (po načtení
 * všech kroků až do konce), ať den, kdy parťák jen mlčel, mezi kroky nechybí. Dokud mlčení nepřišlo, je prázdné.
 */
function useSilence(silence: RecordsState<SilentDay>, steps: RecordsState<LoggedStep>): readonly SilentDay[] {
  const days = silence.rows ?? [];
  const oldestStep = steps.rows === null || steps.rows.length === 0 ? null : dateOf(steps.rows[steps.rows.length - 1].at);
  const reaches = days.length > 0 && oldestStep !== null && steps.hasMore && days[days.length - 1].date < oldestStep;
  const { hasMore, loading, moreFailed, loadMore } = silence;
  useEffect(() => {
    if (steps.rows !== null && hasMore && !loading && !moreFailed && !reaches) loadMore();
  }, [steps.rows, hasMore, loading, moreFailed, reaches, loadMore]);

  return days;
}

type ListProps = {
  records: RecordsState<LoggedStep>;
  /** Dny, kdy parťák zvažoval (mlčení složené za den, #197); bez nich deník ukáže jen kroky. */
  silent?: readonly SilentDay[];
  /** Dnešek firmy; `null`, dokud nepřišel, pak má každý den datum. */
  today: string | null;
  /** Řádek kroku s klíčem (`StepEntry`, ve Storybooku `StepEntryView`). */
  entry: (step: DrawerStep) => ReactNode;
  /** Ťuknutí na mlčení u zákazníka: do jeho místnosti. */
  onOpenRoom?: (roomId: string) => void;
};

const nowhere = () => undefined;
const noSilence: readonly SilentDay[] = [];

/**
 * Deník nad daty odkudkoli (přihrádka, Storybook): nad kroky každého dne jeho nadpis s počtem kroků
 * dne („Dnes · 11 kroků“, „čtvrtek 5. listopadu · 3 kroky“), pod ním skupina řádků: nejdřív mlčení dne
 * („Zvažovala 6×, mlčela 4×“), pak kroky. Den, kdy parťák jen mlčel, má nadpis bez počtu. Stránky a stav
 * čtení drží `RecordList`; deník je prázdný, až když nemá krok ani mlčení.
 */
export function StepLogList({ records, silent = noSilence, today, entry, onOpenRoom = nowhere }: ListProps) {
  const days = useMemo(() => (records.rows === null ? null : logDays(records.rows, silent, !records.hasMore)), [records.rows, records.hasMore, silent]);

  return (
    <RecordList records={{ ...records, rows: days }} empty={drawerTexts.sections.stepLog.empty} texts={stepLogTexts}>
      {(ofLog) =>
        ofLog.map(({ date, count, steps, silence }) => (
          <View key={date} style={styles.day}>
            <Text accessibilityRole="header" style={styles.heading}>
              {stepLogTexts.day(date === today ? stepLogTexts.today : spokenDate(calendarDay(date)), count)}
            </Text>
            <RowGroup>
              {silence === null ? null : <SilentDayRow day={silence} onOpen={onOpenRoom} />}
              {steps.map(entry)}
            </RowGroup>
          </View>
        ))
      }
    </RecordList>
  );
}

const styles = StyleSheet.create({
  day: { gap: spacing.s },
  // Nadpis dne nad skupinou kroků (11h „Dnes · 11 kroků“): 13, polotučně, šedě.
  heading: { ...typography.footnote, fontWeight: '600', color: colors.text.gray },
});
