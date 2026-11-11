import { StyleSheet, View } from 'react-native';
import { useLeaveOnce } from '@/ui/screen/useLeaveOnce';
import { spacing } from '@/ui/theme';
import { drawerTexts } from '../../drawerTexts';
import { RecordList } from '../../records/list/RecordList';
import type { RecordRow } from '../../records/recordSource';
import { useOpenRecord } from '../../records/row/useOpenRecord';
import type { RecordsState } from '../../records/useRecords';
import { useDrawer } from '../../source/useDrawer';
import type { DrawerSectionContentProps } from '../drawerSection';
import { JobCard } from './row/JobCard';
import { JOBS_CLOSED, JOBS_OPEN, jobViews } from './views/jobViews';

const texts = drawerTexts.jobs;

/**
 * Obsah přihrádky Zakázky (#913): rozdělané, nebo hotové zakázky podle přepínače. Hotové jsou
 * i ztracené a zrušené, dělí je server filtrem `state` (rozhodnutí zakladatele 10. 11. 2026).
 * Ťuknutí na kartu otevře detail zakázky (#914); jen jednou, druhé ťuknutí druhý detail neotevře.
 * „Dnes“ a „zítra“ u průběhu pozná podle dneška firmy ze vstupu do šuplíku, ne podle hodin telefonu.
 */
export function JobsContent({ companyId, view }: DrawerSectionContentProps) {
  const openJob = useOpenRecord(companyId, useLeaveOnce());
  const { drawer } = useDrawer(companyId);
  const closed = view === JOBS_CLOSED;
  const records = jobViews.useRecords(companyId, closed ? JOBS_CLOSED : JOBS_OPEN);

  return <JobsList records={records} today={drawer?.today ?? null} empty={closed ? texts.emptyClosed : drawerTexts.sections.jobs.empty} onOpen={openJob} />;
}

type ListProps = {
  records: RecordsState;
  /** Dnešek firmy; `null`, dokud nepřišel, pak má pokračování práce den a datum. */
  today: string | null;
  /** Co Bára řekne, když v pohledu žádná zakázka není. */
  empty: { readonly title: string; readonly message: string };
  /** Ťuknutí na kartu: otevře detail zakázky `row`. */
  onOpen: (row: RecordRow) => void;
};

/**
 * Seznam zakázek nad daty odkudkoli (přihrádka, Storybook), v pořadí ze serveru: řadí se podle
 * data, nikdy podle důležitosti. Každá zakázka je samostatná karta (návrh 11c, `JobCard`): avatar
 * zákazníka, název, podtitul, odznak s větou stavu a průběh. Stránky a stav čtení drží `RecordList`.
 */
export function JobsList({ records, today, empty, onOpen }: ListProps) {
  return (
    <RecordList records={records} empty={empty} texts={texts}>
      {(rows) => (
        <View style={styles.cards}>
          {rows.map((row) => (
            <JobCard key={row.address} row={row} today={today} onOpen={onOpen} />
          ))}
        </View>
      )}
    </RecordList>
  );
}

const styles = StyleSheet.create({ cards: { gap: spacing.ml } });
