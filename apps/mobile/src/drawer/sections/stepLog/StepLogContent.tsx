import { useRouter } from 'expo-router';
import type { ReactNode } from 'react';
import { StyleSheet, Text, View } from 'react-native';
import { calendarDay, dateOf, spokenDate } from '@/conversation/blocks/calendar/calendarDates';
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
import { stepLogTexts } from './stepLogTexts';
import { useSteps, type DrawerStep, type LoggedStep } from './useSteps';

/**
 * Obsah přihrádky Co udělala Bára (#291, návrh 11h): kroky od nejnovějšího podle zvoleného druhu.
 * Ťuknutí na krok vede tam, kde se stal: do místnosti zákazníka, krok bez zákazníka do rozhovoru
 * s Bárou; jen jednou, druhé ťuknutí už nic nepošle. Dnešek pozná podle dneška firmy ze vstupu do
 * šuplíku, ne podle hodin telefonu.
 */
export function StepLogContent({ companyId, view }: DrawerSectionContentProps) {
  const router = useRouter();
  const once = useLeaveOnce();
  const { drawer } = useDrawer(companyId);
  const open = ({ room_id }: DrawerStep) =>
    once(() => (room_id === null ? router.dismissTo('/') : router.navigate({ pathname: '/(app)/companies/[company]/rooms/[room]', params: { company: companyId, room: room_id } })))();

  return <StepLogList records={useSteps(companyId, stepFilterOf(view))} today={drawer?.today ?? null} entry={(step) => <StepEntry key={step.id} companyId={companyId} step={step} onOpen={open} />} />;
}

type ListProps = {
  records: RecordsState<LoggedStep>;
  /** Dnešek firmy; `null`, dokud nepřišel, pak má každý den datum. */
  today: string | null;
  /** Řádek kroku s klíčem (`StepEntry`, ve Storybooku `StepEntryView`). */
  entry: (step: DrawerStep) => ReactNode;
};

type Day = { readonly date: string; readonly count: number | null; readonly steps: DrawerStep[] };

/**
 * Kroky v pořadí ze serveru po dnech firmy, ve kterých se staly; aplikace je nepřeskládá. Počet dne
 * je ze serveru za celý den, ne počet načtených kroků.
 */
function byDay(steps: readonly LoggedStep[]): readonly Day[] {
  const days: Day[] = [];
  for (const step of steps) {
    const date = dateOf(step.at);
    const last = days.length === 0 ? undefined : days[days.length - 1];
    if (last?.date === date) last.steps.push(step);
    else days.push({ date, count: step.dayCount, steps: [step] });
  }

  return days;
}

/**
 * Deník nad daty odkudkoli (přihrádka, Storybook): nad kroky každého dne jeho nadpis s počtem kroků
 * dne („Dnes · 11 kroků“, „čtvrtek 5. listopadu · 3 kroky“), pod ním skupina řádků. Stránky a stav
 * čtení drží `RecordList`.
 */
export function StepLogList({ records, today, entry }: ListProps) {
  return (
    <RecordList records={records} empty={drawerTexts.sections.stepLog.empty} texts={stepLogTexts}>
      {(steps) =>
        byDay(steps).map(({ date, count, steps: ofDay }) => (
          <View key={date} style={styles.day}>
            <Text accessibilityRole="header" style={styles.heading}>
              {stepLogTexts.day(date === today ? stepLogTexts.today : spokenDate(calendarDay(date)), count)}
            </Text>
            <RowGroup>{ofDay.map(entry)}</RowGroup>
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
