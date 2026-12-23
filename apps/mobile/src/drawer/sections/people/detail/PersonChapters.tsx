import type { ComponentType } from 'react';
import { StyleSheet, Text } from 'react-native';
import { Chapter } from '@/ui/drawer/chapter/Chapter';
import { ListRow } from '@/ui/drawer/listRow/ListRow';
import { RowGroup } from '@/ui/drawer/rowGroup/RowGroup';
import { colors, typography } from '@/ui/theme';
import { drawerTexts } from '../../../drawerTexts';
import { ReadStatus } from '../../../status/DrawerStatus';
import { recordId } from '../../../records/recordSource';
import { paidLine, quoteLine } from '../../jobs/detail/money/jobMoneyLine';
import { useJob, type Job } from '../../jobs/detail/useJob';
import { visitSteps } from '../../jobs/detail/visitSteps';
import { jobStatusWord } from '../../jobs/status/jobStatusWord';
import type { Person } from './usePerson';

type PersonJob = Person['jobs'][number];

const texts = drawerTexts.people.detail;

/** Co dostane karta rozdělané kapitoly; `onOpenRoom` je `undefined`, když člověk místnost nemá. */
export type OpenChapterProps = { companyId: string; job: PersonJob; year: number; onOpenRoom: ((jobId: string) => void) | undefined };

type Props = {
  companyId: string;
  person: Person;
  /** Rok, kdy se detail otevřel: data z jiného roku nesou i rok. */
  year: number;
  /** Otevře místnost člověka zúženou na zakázku `jobId`; bez místnosti nic, kroky jsou jen čtené. */
  onOpenJobRoom: ((jobId: string) => void) | undefined;
  /** Karta rozdělané kapitoly: na obrazovce `OpenJobChapter` nad serverem, ve Storybooku nad daty v paměti. */
  OpenChapter: ComponentType<OpenChapterProps>;
};

/**
 * Kapitoly vztahu (návrh 11b, CONTEXT: kapitola = zakázka): nahoře rozdělané jako karty s kroky,
 * pod nimi hotové sbalené na řádek s místem a slovem stavu; obojí od nejnovější, jak je poslal
 * server. Co je rozdělané, říká server (`state`). Starší zakázky, které server neposlal, řekne
 * řádek pod nimi. Člověk bez zakázek kapitoly nemá.
 *
 * Hotová kapitola nese slovo stavu jako řádek přihrádky Zakázky (rozhodnutí zakladatele 10. 11.
 * 2026: „Teď slovo stavu“). Peníze zakázky (#1526) jsou stejné jako v detailu zakázky: u hotové v podtitulku za místem,
 * u rozdělané pod názvem karty; posílá je server jen vlastníkovi.
 */
export function PersonChapters({ companyId, person, year, onOpenJobRoom, OpenChapter }: Props) {
  const open = person.jobs.filter(({ state }) => state === 'open');
  const closed = person.jobs.filter(({ state }) => state !== 'open');
  const older = person.jobs_count - person.jobs.length;

  if (person.jobs.length === 0) return null;

  return (
    <>
      <Text accessibilityRole="header" style={styles.heading}>
        {texts.chapters}
      </Text>
      {open.map((job) => (
        <OpenChapter key={job.address} companyId={companyId} job={job} year={year} onOpenRoom={onOpenJobRoom} />
      ))}
      {closed.length === 0 ? null : (
        <RowGroup>
          {closed.map((job) => (
            <ClosedJobChapter key={job.address} job={job} />
          ))}
        </RowGroup>
      )}
      {older > 0 ? <Text style={styles.note}>{texts.olderJobs(older)}</Text> : null}
    </>
  );
}

/**
 * Rozdělaná zakázka nad serverem: kroky čte z detailu zakázky stejnou cestou a cache jako detail
 * zakázky (`useJob`); dokud nepřišly, karta je bez nich. Když se nenačtou, řekne to pod kartou
 * věta jako u každého čtení v Šuplíku a „Zkusit znovu“ je načte.
 */
export function OpenJobChapter(props: OpenChapterProps) {
  const { data, loading, failure, retry } = useJob(props.companyId, recordId(props.job.address));

  return (
    <>
      <OpenChapterCard {...props} visits={data?.visits ?? []} />
      <ReadStatus loaded loading={loading} failure={failure} retry={retry} loadingLabel={drawerTexts.jobs.detail.loading} />
    </>
  );
}

/** Rozdělaná zakázka jako karta s kroky (návrh 11b); ťuknutí na krok otevře místnost zúženou na tuhle zakázku. */
export function OpenChapterCard({ job, visits, year, onOpenRoom }: OpenChapterProps & { visits: Job['visits'] }) {
  const jobId = recordId(job.address);
  const steps = visitSteps({ visits }, year, onOpenRoom === undefined ? undefined : () => onOpenRoom(jobId));

  return <Chapter state="open" title={job.title} badge="inProgress" note={moneyWords(job) || undefined} steps={steps} />;
}

/** Nabídka a zaplaceno kapitoly v jedné řádce; prázdné, když je server neposlal nebo není co říct. */
function moneyWords({ money }: PersonJob): string {
  return (money === null ? [] : [quoteLine(money), paidLine(money)]).filter((part) => part !== undefined).join(' · ');
}

/** Hotová zakázka sbalená na řádek: název, místo s penězi a slovo stavu; stav, který aplikace nezná, slovo nemá. */
function ClosedJobChapter({ job }: { job: PersonJob }) {
  const word = jobStatusWord(job.status);
  const subtitle = [job.job_site_address, moneyWords(job)].filter(Boolean).join(' · ');

  return <ListRow title={job.title} {...(subtitle === '' ? {} : { subtitle })} {...(word === undefined ? {} : { trailing: { kind: 'value', text: word } })} />;
}

const styles = StyleSheet.create({
  heading: { ...typography.sectionTitle, color: colors.text.ink },
  note: { ...typography.footnote, color: colors.text.gray },
});
