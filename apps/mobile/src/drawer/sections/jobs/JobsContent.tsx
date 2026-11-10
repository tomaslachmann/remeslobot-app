import { RowGroup } from '@/ui/drawer/rowGroup/RowGroup';
import { useLeaveOnce } from '@/ui/screen/useLeaveOnce';
import { drawerTexts } from '../../drawerTexts';
import { RecordList } from '../../records/list/RecordList';
import type { RecordRow } from '../../records/recordSource';
import { RecordListRow } from '../../records/row/RecordListRow';
import { useOpenRecord } from '../../records/row/useOpenRecord';
import type { RecordsState } from '../../records/useRecords';
import type { DrawerSectionContentProps } from '../drawerSection';
import { JOBS_CLOSED, JOBS_OPEN, jobViews } from './views/jobViews';

const texts = drawerTexts.jobs;

/**
 * Obsah přihrádky Zakázky (#913): rozdělané, nebo hotové zakázky podle přepínače. Hotové jsou
 * i ztracené a zrušené, dělí je server filtrem `state` (rozhodnutí zakladatele 10. 11. 2026).
 * Ťuknutí na řádek otevře detail zakázky (#914); jen jednou, druhé ťuknutí druhý detail neotevře.
 */
export function JobsContent({ companyId, view }: DrawerSectionContentProps) {
  const openJob = useOpenRecord(companyId, useLeaveOnce());
  const closed = view === JOBS_CLOSED;
  const records = jobViews.useRecords(companyId, closed ? JOBS_CLOSED : JOBS_OPEN);

  return <JobsList records={records} empty={closed ? texts.emptyClosed : drawerTexts.sections.jobs.empty} onOpen={openJob} />;
}

type ListProps = {
  records: RecordsState;
  /** Co Bára řekne, když v pohledu žádná zakázka není. */
  empty: { readonly title: string; readonly message: string };
  /** Ťuknutí na řádek: otevře detail zakázky `row`. */
  onOpen: (row: RecordRow) => void;
};

/**
 * Seznam zakázek nad daty odkudkoli (přihrádka, Storybook), v pořadí ze serveru: řadí se podle
 * data, nikdy podle důležitosti. Řádek nese název, zákazníka s místem a vpravo slovo stavu
 * (rozhodnutí zakladatele 10. 11. 2026: „Teď slovo stavu“) a je tlačítko do detailu zakázky; obojí
 * dává druh záznamu z registru (`RecordListRow`). Stránky a stav čtení drží `RecordList`.
 *
 * TODO(#950): z návrhu 11c tu zatím není věta stavu v odznaku místo šedého slova, avatar
 * s iniciálou zákazníka, ukazatel průběhu ani podtitul s detaily (výměra, nabídka); data k nim
 * kontrakt nenese (#949).
 */
export function JobsList({ records, empty, onOpen }: ListProps) {
  return (
    <RecordList records={records} empty={empty} texts={texts}>
      {(rows) => <RowGroup>{rows.map((row) => <RecordListRow key={row.address} row={row} onOpen={onOpen} />)}</RowGroup>}
    </RecordList>
  );
}
