import { useRouter } from 'expo-router';
import { Button } from '@/ui/controls/button/Button';
import { EmptyState } from '@/ui/drawer/emptyState/EmptyState';
import { ListRow } from '@/ui/drawer/listRow/ListRow';
import { RowGroup } from '@/ui/drawer/rowGroup/RowGroup';
import { useLeaveOnce } from '@/ui/screen/useLeaveOnce';
import { InfoStrip } from '@/ui/status/strip/InfoStrip';
import { drawerTexts } from '../../drawerTexts';
import { recordId, type RecordRow } from '../../records/recordSource';
import { useRecords, type RecordsState } from '../../records/useRecords';
import { ReadStatus } from '../../status/DrawerStatus';
import type { DrawerSectionContentProps } from '../drawerSection';

/** Druh záznamu zakázek a hodnoty jeho filtru `state` z kontraktu (#912); jsou to i volby přepínače. */
const KIND = 'jobs';
export const JOBS_OPEN = 'open';
export const JOBS_CLOSED = 'closed';

const texts = drawerTexts.jobs;

/** Slovo ke stavu; stav, který aplikace nezná (novější server), slovo nemá a řádek i detail zůstanou bez něj. */
const statusWords: ReadonlyMap<string, string> = new Map(Object.entries(texts.status));
export const jobStatusWord = (status: string) => statusWords.get(status);

/**
 * Obsah přihrádky Zakázky (#913): rozdělané, nebo hotové zakázky podle přepínače. Hotové jsou
 * i ztracené a zrušené, dělí je server filtrem `state` (rozhodnutí zakladatele 10. 11. 2026).
 * Ťuknutí na řádek otevře detail zakázky (#914); jen jednou, druhé ťuknutí druhý detail neotevře.
 */
export function JobsContent({ companyId, view }: DrawerSectionContentProps) {
  const router = useRouter();
  const once = useLeaveOnce();
  const closed = view === JOBS_CLOSED;
  const records = useRecords(companyId, KIND, { 'filters[state]': closed ? JOBS_CLOSED : JOBS_OPEN });
  const openJob = (address: string) =>
    once(() => router.navigate({ pathname: '/(app)/companies/[company]/drawer/jobs/[job]', params: { company: companyId, job: recordId(address) } }))();

  return <JobsList records={records} empty={closed ? texts.emptyClosed : drawerTexts.sections.jobs.empty} onOpen={openJob} />;
}

type ListProps = {
  records: RecordsState;
  /** Co Bára řekne, když v pohledu žádná zakázka není. */
  empty: { readonly title: string; readonly message: string };
  /** Ťuknutí na řádek: otevře detail zakázky s adresou `address`. */
  onOpen: (address: string) => void;
};

/**
 * Seznam zakázek nad daty odkudkoli (přihrádka, Storybook), v pořadí ze serveru: řadí se podle
 * data, nikdy podle důležitosti. Řádek nese název, zákazníka s místem a vpravo slovo stavu
 * (rozhodnutí zakladatele 10. 11. 2026: „Teď slovo stavu“) a je tlačítko do detailu zakázky. Další stránku načte tlačítko pod
 * seznamem, ne skryté gesto; dokud běží jakékoli čtení, tlačítko pracuje a další ťuknutí nepustí.
 * Když další stránka spadne, Bára to řekne přímo u tlačítka (čtečce se věta ohlásí) a tlačítko
 * „Zkusit znovu“ načte tutéž stránku; co už je vidět, zůstává.
 *
 * TODO(#929): z návrhu 11c tu zatím není věta stavu v odznaku místo šedého slova, avatar
 * s iniciálou zákazníka, ukazatel průběhu ani podtitul s detaily (výměra, nabídka).
 */
export function JobsList({ records, empty, onOpen }: ListProps) {
  const { rows, loading, failure, retry, hasMore, moreFailed, loadMore } = records;

  return (
    <>
      <ReadStatus loaded={rows !== null} loading={loading} failure={failure} retry={retry} loadingLabel={texts.loading} />
      {rows === null ? null : rows.length === 0 ? <EmptyState {...empty} /> : <RowGroup>{rows.map((row) => jobRow(row, onOpen))}</RowGroup>}
      {moreFailed ? <InfoStrip kind="warning" message={texts.moreFailed} /> : null}
      {hasMore ? <Button label={moreFailed ? drawerTexts.retry : texts.more} variant="secondary" size="M" busy={loading} onPress={loadMore} /> : null}
    </>
  );
}

function jobRow({ address, title, subtitle, status }: RecordRow, onOpen: ListProps['onOpen']) {
  const word = status === null ? undefined : jobStatusWord(status);

  return (
    <ListRow
      key={address}
      title={title}
      {...(subtitle === null ? {} : { subtitle })}
      {...(word === undefined ? {} : { trailing: { kind: 'value', text: word } })}
      onPress={() => onOpen(address)}
    />
  );
}
