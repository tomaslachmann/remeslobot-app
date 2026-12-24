import { useRouter } from 'expo-router';
import { useState, type ReactNode } from 'react';
import { StyleSheet, Text, View } from 'react-native';
import { openProtocolLabel } from '@/handover/handoverTexts';
import { protocolHref } from '@/handover/protocolHref';
import { Button } from '@/ui/controls/button/Button';
import { ChapterSteps } from '@/ui/drawer/chapter/open/ChapterSteps';
import { PageHeader } from '@/ui/headers/page/PageHeader';
import { HeaderPill } from '@/ui/headers/pill/HeaderPill';
import { Badge } from '@/ui/status/badge/Badge';
import { colors, spacing, typography } from '@/ui/theme';
import { drawerTexts } from '../../../drawerTexts';
import type { RecordOrigin } from '../../../records/row/recordOrigin';
import { useRecordExits, type RecordBack } from '../../../records/detail/useRecordExits';
import { Papers } from '../../../records/papers/Papers';
import { MemorySection, useMemories } from '../../../records/memories/MemorySection';
import { useOpenRecord } from '../../../records/row/useOpenRecord';
import type { RecordRow } from '../../../records/recordSource';
import type { RecordsState } from '../../../records/useRecords';
import { useLeaveOnce } from '@/ui/screen/useLeaveOnce';
import { DrawerPage } from '../../../page/DrawerPage';
import { ReadStatus } from '../../../status/DrawerStatus';
import { jobsSection } from '../jobsSection';
import { jobBadge } from '../sentence/jobBadge';
import { JobCosts } from './balance/JobCosts';
import { WorkBalanceTile } from './balance/WorkBalanceTile';
import { JobMoneyTiles } from './money/JobMoneyTiles';
import { dayOf } from '@/time/calendar/dayOf';
import { useJob, type Job, type JobState } from './useJob';
import { JobDocuments } from './documents/JobDocuments';
import { useJobDocuments, type JobDocumentsState } from './documents/useJobDocuments';
import { jobSteps } from './jobSteps';

const texts = drawerTexts.jobs.detail;

/**
 * Detail zakázky `jobId` firmy `companyId` (#914, návrh 25b). „Zakázky“ vede do přihrádky Zakázky
 * vždycky: je-li pod detailem, zásobník se k ní vrátí, jinak (detail otevřený odkazem zvenku) ji
 * detail nahradí. Otevřel-li detail výsledek hledání (`origin`), vede pilulka „Hledání“ zpátky na
 * výsledek s odpovědí Báry. „Do místnosti“ otevře místnost zákazníka zúženou na tuhle zakázku; z místnosti
 * se jde zpět sem. Odejít jde jen jednou, druhé ťuknutí už nic nepošle.
 */
export function JobDetailScreen({ companyId, jobId, origin }: { companyId: string; jobId: string; origin?: RecordOrigin | undefined }) {
  const state = useJob(companyId, jobId);
  // K zakázce patří i to, co Bára ví o jejím zákazníkovi (filtr zakázky v `memories`), jedním čtením.
  const memories = useMemories(companyId, { 'filters[job_id]': jobId });
  const documents = useJobDocuments(companyId, jobId);
  const once = useLeaveOnce();
  const openDocument = useOpenRecord(companyId, once, 'job');
  const router = useRouter();
  const openProtocol = (protocol: string) => once(() => router.navigate(protocolHref(companyId, protocol)))();
  const [now] = useState(() => new Date());
  const { back, openRoom } = useRecordExits(companyId, origin, jobsSection, texts.back);

  return <JobDetailView state={state} memories={memories} costs={<JobCosts companyId={companyId} jobId={jobId} />} documents={documents} papers={<Papers companyId={companyId} filters={{ 'filters[job_id]': jobId }} now={now} />} onOpenDocument={openDocument} onOpenProtocol={openProtocol} now={now} back={back} onOpenRoom={(room) => openRoom(room, jobId)} />;
}

type ViewProps = {
  state: JobState;
  /** Co si Bára pamatuje o zakázce a jejím zákazníkovi. */
  memories: RecordsState;
  /** Náklady zakázky; vykreslí se jen u zakázky s `work_balance`, ostatním se výpis ani nečte. */
  costs: ReactNode;
  /** Nabídky a faktury zakázky; faktury dávají i kroky. */
  documents: JobDocumentsState;
  /** Dokumenty zakázky (#2286); bez dokumentů nekreslí nic. */
  papers: ReactNode;
  /** Ťuknutí na řádek dokladu otevře jeho detail. */
  onOpenDocument: (row: RecordRow) => void;
  /** Otevře předávací protokol zakázky (#280). */
  onOpenProtocol: (protocolId: string) => void;
  /** Kdy se detail otevřel: data z jiného roku, než je letošní, nesou i rok. */
  now: Date;
  /** Pilulka zpět; kam vede, určuje obrazovka. */
  back: RecordBack;
  /** Otevře místnost zákazníka `roomId` zúženou na tuhle zakázku. */
  onOpenRoom: (roomId: string) => void;
};

/**
 * Podoba detailu nad daty odkudkoli (obrazovka, Storybook): pilulka zpět do Zakázek, nad názvem
 * odznak s datem založení, název, zákazník s místem, kroky (starší návštěvy, které server neposlal,
 * řekne řádek nad nimi), „Co si pamatuju“, když si Bára o zakázce nebo jejím zákazníkovi něco
 * pamatuje (zakladatel 11. 11. 2026: „Zakázka i její zákazník“), a dole „Do místnosti“. Detail se
 * jen čte, krok je tlačítko do rozhovoru.
 * Dokud zakázka nepřišla, je vidět jen pilulka zpět a stav čtení. „Do místnosti“ je dole na palec
 * a jen u zakázky, jejíž zákazník místnost má (`room_id`); dokud zákazník nenapsal, není kam jít.
 *
 * Odznak říká totéž co karta v přihrádce: větu stavu, nebo slovo stavu u uzavřené zakázky a tam,
 * kde žádná věta neplatí (rozhodnutí manažera k #949, otázka 3 zůstává otevřená).
 * „Zbývá na práci“ a náklady (#1548) jsou nad kroky, jen když server pošle `work_balance` (vlastník).
 * Dlaždice „Nabídka“ a „Zaplaceno“ (#1526, návrh 25b) jsou hned pod hlavičkou, jen když server pošle `money` (vlastník).
 * Předávací protokol (#280) otevře tlačítko nad kroky, jen když ho zakázka má: k podpisu, nebo podepsaný ke čtení.
 * Doklady zakázky (nabídky, faktury) jsou pod kroky a kroky z dokladů mezi nimi (`jobSteps`, #292); TODO(#940): fotky v tomtéž oddílu. Pod doklady jsou dokumenty (#2286).
 */
export function JobDetailView({ state, memories, costs, documents, papers, onOpenDocument, onOpenProtocol, now, back, onOpenRoom }: ViewProps) {
  const { data: job, loading, failure, retry } = state;
  const roomId = job?.room_id ?? null;
  const protocol = job?.handover_protocol ?? null;

  return (
    <DrawerPage {...(roomId === null ? {} : { bar: <Button label={openRoomLabel(job)} icon="usersThree" variant="secondary" onPress={() => onOpenRoom(roomId)} /> })}>
      {job === null ? (
        <View style={styles.pill}>
          <HeaderPill kind="back" {...back} />
        </View>
      ) : (
        <PageHeader above={<StatusLine job={job} year={now.getFullYear()} />} title={job.title} {...leadOf(job)} back={back} />
      )}
      <ReadStatus loaded={job !== null} loading={loading} failure={failure} retry={retry} loadingLabel={texts.loading} />
      {job === null ? null : (
        <>
          {job.money === null ? null : <JobMoneyTiles money={job.money} />}
          {protocol === null ? null : <Button label={openProtocolLabel(protocol.signed)} variant="secondary" onPress={() => onOpenProtocol(protocol.id)} />}
          <JobBody job={job} year={now.getFullYear()} costs={costs} documents={documents} onOpenDocument={onOpenDocument} onOpenRoom={roomId === null ? undefined : () => onOpenRoom(roomId)} />
          {papers}
          <MemorySection records={memories} now={now} />
        </>
      )}
    </DrawerPage>
  );
}

/** „Do místnosti s Horákovou“ (návrh 25b); zákazník bez tvaru jména od modelu zůstane u „Do místnosti“. */
function openRoomLabel(job: Job | null): string {
  const instrumental = job?.customer.name_forms?.instrumental;
  return instrumental === undefined ? texts.openRoom : texts.openRoomWith(instrumental);
}

/** Zákazník a místo zakázky jednou řádkou („Jana Horáková · Na Ořechovce 14“); co zakázka nemá, v ní není. */
function leadOf({ customer, job_site_address }: Job): { lead?: string } {
  const parts = [customer.name, job_site_address].filter((part) => part !== null);

  return parts.length === 0 ? {} : { lead: parts.join(' · ') };
}

/**
 * Odznak nad názvem s datem založení („Probíhá · od 29. 10.“, návrh 25b); čtečka obojí přečte
 * jedním prvkem před názvem. Stav, který aplikace nezná (novější server), odznak nemá.
 */
function StatusLine({ job, year }: { job: Job; year: number }) {
  const badge = jobBadge(job.status, job);
  const since = job.created_at === null ? undefined : texts.since(dayOf(job.created_at, year));
  const spoken = [badge?.text, since].filter((part) => part !== undefined);

  return spoken.length === 0 ? null : (
    <View accessible accessibilityLabel={spoken.join(', ')} style={styles.status}>
      {badge === undefined ? null : <Badge kind={badge.kind} text={badge.text} />}
      {since === undefined ? null : <Text style={styles.note}>{since}</Text>}
    </View>
  );
}

/**
 * Zbývá na práci a náklady (jen vlastník, jinak `work_balance` chybí), pod nimi kroky zakázky; starší návštěvy,
 * které server neposlal, řekne řádek nad nimi.
 */
function JobBody({ job, year, costs, documents, onOpenDocument, onOpenRoom }: { job: Job; year: number; costs: ReactNode; documents: JobDocumentsState; onOpenDocument: (row: RecordRow) => void; onOpenRoom: (() => void) | undefined }) {
  const steps = jobSteps(job, { quotes: documents.quotes.rows ?? [], invoices: documents.invoices.rows ?? [] }, year, onOpenRoom);
  const older = job.visits_count - job.visits.length;

  return (
    <>
      {job.work_balance === null ? null : (
        <>
          <WorkBalanceTile balance={job.work_balance} />
          {costs}
        </>
      )}
      {steps.length === 0 ? null : (
        <>
          <Text accessibilityRole="header" style={styles.heading}>
            {texts.steps}
          </Text>
          {older > 0 ? <Text style={styles.note}>{texts.olderVisits(older)}</Text> : null}
          <ChapterSteps steps={steps} />
        </>
      )}
      <JobDocuments documents={documents} onOpen={onOpenDocument} />
    </>
  );
}

const styles = StyleSheet.create({
  pill: { alignItems: 'flex-start' },
  status: { flexDirection: 'row', flexWrap: 'wrap', alignItems: 'center', gap: spacing.s },
  note: { ...typography.footnote, color: colors.text.gray },
  heading: { ...typography.sectionTitle, color: colors.text.ink },
});
