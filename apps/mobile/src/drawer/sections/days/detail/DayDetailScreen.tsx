import { StyleSheet, View } from 'react-native';
import { calendarDay, dayTitle } from '@/time/calendar/calendarDates';
import { EmptyState } from '@/ui/drawer/emptyState/EmptyState';
import { TimelineRow } from '@/ui/drawer/timeline/TimelineRow';
import { PageHeader } from '@/ui/headers/page/PageHeader';
import { useAssistant } from '@/ui/identity/assistant/assistantIdentity';
import { spacing } from '@/ui/theme';
import { drawerTexts } from '../../../drawerTexts';
import { DrawerPage } from '../../../page/DrawerPage';
import { useRecordExits, type RecordBack } from '../../../records/detail/useRecordExits';
import type { RecordOrigin } from '../../../records/row/recordOrigin';
import { ReadStatus } from '../../../status/DrawerStatus';
import { daysSection } from '../daysSection';
import { dayTimeline } from './dayTimeline';
import { useDay, type DayState } from './useDay';

const texts = drawerTexts.days.detail;

/**
 * Detail dne `date` firmy `companyId` (#290, návrh 25a). „Dny“ vede do přihrádky Dny vždycky:
 * je-li pod detailem, zásobník se k ní vrátí, jinak (detail otevřený ze vstupu nebo odkazem) ji
 * detail nahradí. Otevřel-li detail výsledek hledání (`origin`), vede pilulka „Hledání“ zpátky na
 * výsledek. Odejít jde jen jednou, druhé ťuknutí už nic nepošle.
 */
export function DayDetailScreen({ companyId, date, origin }: { companyId: string; date: string; origin?: RecordOrigin | undefined }) {
  const state = useDay(companyId, date);
  const { back } = useRecordExits(companyId, origin, daysSection, texts.back);

  return <DayDetailView date={date} state={state} back={back} />;
}

type ViewProps = {
  /** Den, který se čte (`2026-11-05`); nadpis je z něj, hned a bez čekání na server. */
  date: string;
  state: DayState;
  /** Pilulka zpět; kam vede, určuje obrazovka. */
  back: RecordBack;
};

/**
 * Podoba detailu nad daty odkudkoli (obrazovka, Storybook): pilulka zpět, datum slovy, řádek
 * „11 věcí · 2 zastávky“ a osa dne jen ke čtení, zastávky řemeslníka tmavě a Bářiny kroky světle.
 * Položky osy nikam nevedou: rozhovor má jen dnešek, na minulý den trasu zatím nemá (otázka
 * k #290 v PR).
 */
export function DayDetailView({ date, state, back }: ViewProps) {
  const { data: day, loading, failure, retry } = state;
  const assistant = useAssistant();
  const items = day === null ? [] : dayTimeline(day, assistant);

  return (
    <DrawerPage>
      <PageHeader title={dayTitle(calendarDay(date))} {...(day === null ? {} : { lead: `${texts.things(day.day.things)} · ${texts.stops(day.stops.length)}` })} back={back} />
      <ReadStatus loaded={day !== null} loading={loading} failure={failure} retry={retry} loadingLabel={texts.loading} />
      {day === null ? null : items.length === 0 ? (
        <EmptyState title={texts.empty.title} message={texts.empty.message(assistant)} />
      ) : (
        <View style={styles.timeline}>
          {items.map(({ key, tone, time, title, note }) => (
            <TimelineRow key={key} tone={tone} time={time} title={title} note={note} />
          ))}
        </View>
      )}
    </DrawerPage>
  );
}

const styles = StyleSheet.create({
  timeline: { gap: spacing.s },
});
