import { useRouter } from 'expo-router';
import { useState } from 'react';
import { StyleSheet, Text, View } from 'react-native';
import { Button } from '@/ui/controls/button/Button';
import { ChapterSteps } from '@/ui/drawer/chapter/open/ChapterSteps';
import type { ChapterStep } from '@/ui/drawer/chapter/open/stepStates';
import { PageHeader } from '@/ui/headers/page/PageHeader';
import { HeaderPill } from '@/ui/headers/pill/HeaderPill';
import { useLeaveOnce } from '@/ui/screen/useLeaveOnce';
import { colors, spacing, typography } from '@/ui/theme';
import { drawerTexts } from '../../../drawerTexts';
import type { RecordOrigin } from '../../../records/row/recordOrigin';
import { useRecordBack, type RecordBack } from '../../../records/row/useRecordBack';
import { DrawerPage } from '../../../page/DrawerPage';
import { ReadStatus } from '../../../status/DrawerStatus';
import { jobsSection } from '../jobsSection';
import { jobStatusWord } from '../status/jobStatusWord';
import { dayOf, daysOf } from './jobDates';
import { useJob, type Job, type JobState } from './useJob';

const texts = drawerTexts.jobs.detail;

/**
 * Detail zakázky `jobId` firmy `companyId` (#914, návrh 25b). „Zakázky“ vede do přihrádky Zakázky
 * vždycky: je-li pod detailem, zásobník se k ní vrátí, jinak (detail otevřený odkazem zvenku) ji
 * detail nahradí. Otevřel-li detail výsledek hledání (`origin`), vede pilulka „Hledání“ zpátky na
 * výsledek s odpovědí Báry. „Do místnosti“ otevře místnost zákazníka zúženou na tuhle zakázku; z místnosti
 * se jde zpět sem. Odejít jde jen jednou, druhé ťuknutí už nic nepošle.
 */
export function JobDetailScreen({ companyId, jobId, origin }: { companyId: string; jobId: string; origin?: RecordOrigin | undefined }) {
  const router = useRouter();
  const once = useLeaveOnce();
  const state = useJob(companyId, jobId);
  const [now] = useState(() => new Date());
  const back = useRecordBack(origin, once, {
    label: texts.back,
    title: jobsSection.title,
    leave: () => router.dismissTo({ pathname: '/(app)/companies/[company]/drawer/sections/[section]', params: { company: companyId, section: jobsSection.name } }),
  });

  return (
    <JobDetailView
      state={state}
      now={now}
      back={back}
      onOpenRoom={(room) => once(() => router.navigate({ pathname: '/(app)/companies/[company]/rooms/[room]', params: { company: companyId, room, job: jobId } }))()}
    />
  );
}

type ViewProps = {
  state: JobState;
  /** Kdy se detail otevřel: data z jiného roku, než je letošní, nesou i rok. */
  now: Date;
  /** Pilulka zpět; kam vede, určuje obrazovka. */
  back: RecordBack;
  /** Otevře místnost zákazníka `roomId` zúženou na tuhle zakázku. */
  onOpenRoom: (roomId: string) => void;
};

/**
 * Podoba detailu nad daty odkudkoli (obrazovka, Storybook): pilulka zpět do Zakázek, název,
 * zákazník s místem, stav slovem s datem založení, kroky (starší návštěvy, které server neposlal,
 * řekne řádek nad nimi) a dole „Do místnosti“. Detail se jen čte, krok je tlačítko do rozhovoru.
 * Dokud zakázka nepřišla, je vidět jen pilulka zpět a stav čtení. „Do místnosti“ je dole na palec
 * a jen u zakázky, jejíž zákazník místnost má (`room_id`); dokud zákazník nenapsal, není kam jít.
 *
 * Stav je slovo jako v řádku přihrádky (rozhodnutí zakladatele 10. 11. 2026: „Teď slovo stavu“).
 * TODO(#950): odznak a věta stavu nad názvem (návrh 25b) místo slova; čeká na data z #949.
 * TODO(#293): dlaždice „Nabídka“ a „Zaplaceno“ pod hlavičkou (návrh 25b), až detail ponese peníze.
 * TODO(#292): „Doklady a fotky“ pod kroky (návrh 25b), až detail ponese doklady zakázky; TODO(#940): fotky v tomtéž oddílu.
 * TODO(#285): co si Bára k zakázce pamatuje.
 */
export function JobDetailView({ state, now, back, onOpenRoom }: ViewProps) {
  const { job, loading, failure, retry } = state;
  const roomId = job?.room_id ?? null;

  return (
    <DrawerPage {...(roomId === null ? {} : { bar: <Button label={texts.openRoom} icon="usersThree" variant="secondary" onPress={() => onOpenRoom(roomId)} /> })}>
      {job === null ? (
        <View style={styles.pill}>
          <HeaderPill kind="back" {...back} />
        </View>
      ) : (
        <PageHeader title={job.title} {...leadOf(job)} back={back} />
      )}
      <ReadStatus loaded={job !== null} loading={loading} failure={failure} retry={retry} loadingLabel={texts.loading} />
      {job === null ? null : <JobBody job={job} year={now.getFullYear()} onOpenRoom={roomId === null ? undefined : () => onOpenRoom(roomId)} />}
    </DrawerPage>
  );
}

/** Zákazník a místo zakázky jednou řádkou („Jana Horáková · Na Ořechovce 14“); co zakázka nemá, v ní není. */
function leadOf({ customer, job_site_address }: Job): { lead?: string } {
  const parts = [customer.name, job_site_address].filter((part) => part !== null);

  return parts.length === 0 ? {} : { lead: parts.join(' · ') };
}

/** Stav zakázky a její kroky. Stav, který aplikace nezná (novější server), slovo nemá. */
function JobBody({ job, year, onOpenRoom }: { job: Job; year: number; onOpenRoom: (() => void) | undefined }) {
  const status = [jobStatusWord(job.status), job.created_at === null ? undefined : texts.since(dayOf(job.created_at, year))].filter((part) => part !== undefined);
  const steps = stepsOf(job, year, onOpenRoom);
  const older = job.visits_count - job.visits.length;

  return (
    <>
      {status.length === 0 ? null : (
        <View accessible accessibilityLabel={status.join(', ')} style={styles.status}>
          {status.map((part, index) => (
            <Text key={part} style={index === 0 ? styles.statusWord : styles.note}>
              {part}
            </Text>
          ))}
        </View>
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
    </>
  );
}

/**
 * Kroky zakázky od nejstaršího, jak je čte kapitola. Z dat dnes jdou jen proběhlé návštěvy toho,
 * kdo čte (server je posílá od nejnovější, nejvýš dvacet): každá je hotový krok se dnem, vícedenní
 * s rozsahem dnů v čase firmy; rok jen u dne z jiného roku než `year`.
 *
 * TODO(#292): kroky z dokladů (nabídka odeslána, faktura) a čekající kroky z návrhu 25b.
 * Ťuknutí na krok (návrh 25) otevře rozhovor u té věci: dnes u návštěvy místnost zákazníka zúženou na zakázku,
 * tutéž cestu jako „Do místnosti“. Zakázka bez místnosti má kroky jen čtené, ne tlačítka.
 * TODO(#596): čí návštěvy smí kdo vidět, rozhodnou role; TODO(#297): omezení zpracování.
 */
function stepsOf({ visits }: Job, year: number, onOpenRoom: (() => void) | undefined): readonly ChapterStep[] {
  return [...visits].reverse().map(({ starts_at, ends_at }) => ({
    state: 'done',
    label: texts.visit,
    note: daysOf(starts_at, ends_at, year),
    ...(onOpenRoom === undefined ? {} : { onPress: onOpenRoom }),
  }));
}

const styles = StyleSheet.create({
  pill: { alignItems: 'flex-start' },
  status: { flexDirection: 'row', flexWrap: 'wrap', alignItems: 'baseline', gap: spacing.s },
  statusWord: { ...typography.calloutStrong, color: colors.text.ink },
  note: { ...typography.footnote, color: colors.text.gray },
  heading: { ...typography.sectionTitle, color: colors.text.ink },
});
