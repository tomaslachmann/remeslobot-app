import { useRouter } from 'expo-router';
import { ScrollView, StyleSheet, Text, View } from 'react-native';
import { SafeAreaView } from 'react-native-safe-area-context';
// TODO(#889): kalendářní pomůcky do sdíleného modulu mimo rozhovor.
import { calendarDay, dateOf, rangeTitle, shortDate } from '@/conversation/blocks/calendar/calendarDates';
import { Button } from '@/ui/controls/button/Button';
import { ChapterStepRow } from '@/ui/drawer/chapter/open/ChapterStepRow';
import type { ChapterStep } from '@/ui/drawer/chapter/open/stepStates';
import { PageHeader } from '@/ui/headers/page/PageHeader';
import { HeaderPill } from '@/ui/headers/pill/HeaderPill';
import { useLeaveOnce } from '@/ui/screen/useLeaveOnce';
import { colors, radii, shadows, spacing, typography } from '@/ui/theme';
import { drawerTexts } from '../../../drawerTexts';
import { ReadStatus } from '../../../status/DrawerStatus';
import { jobStatusWord } from '../JobsContent';
import { jobsSection } from '../jobsSection';
import { useJob, type Job, type JobState } from './useJob';

const texts = drawerTexts.jobs.detail;

/**
 * Detail zakázky `jobId` firmy `companyId` (#914, návrh 25b). „Zakázky“ vede do přihrádky Zakázky
 * vždycky: je-li pod detailem, zásobník se k ní vrátí, jinak (detail otevřený odkazem zvenku) ji
 * detail nahradí. „Do místnosti“ otevře místnost zákazníka zúženou na tuhle zakázku; z místnosti
 * se jde zpět sem. Odejít jde jen jednou, druhé ťuknutí už nic nepošle.
 */
export function JobDetailScreen({ companyId, jobId }: { companyId: string; jobId: string }) {
  const router = useRouter();
  const once = useLeaveOnce();
  const state = useJob(companyId, jobId);

  return (
    <JobDetailView
      state={state}
      onBack={once(() => router.dismissTo({ pathname: '/(app)/companies/[company]/drawer/sections/[section]', params: { company: companyId, section: jobsSection.name } }))}
      onOpenRoom={(room) => once(() => router.navigate({ pathname: '/(app)/companies/[company]/rooms/[room]', params: { company: companyId, room, job: jobId } }))()}
    />
  );
}

type ViewProps = {
  state: JobState;
  onBack: () => void;
  /** Otevře místnost zákazníka `roomId` zúženou na tuhle zakázku. */
  onOpenRoom: (roomId: string) => void;
};

/**
 * Podoba detailu nad daty odkudkoli (obrazovka, Storybook): pilulka zpět do Zakázek, název,
 * zákazník s místem, stav slovem s datem založení, kroky a dole „Do místnosti“. Detail se jen čte.
 * Dokud zakázka nepřišla, je vidět jen pilulka zpět a stav čtení. „Do místnosti“ je dole na palec
 * a jen u zakázky, jejíž zákazník místnost má (`room_id`); dokud zákazník nenapsal, není kam jít.
 *
 * Stav je slovo jako v řádku přihrádky (rozhodnutí zakladatele 10. 11. 2026: „Teď slovo stavu“).
 * TODO(#929): odznak a věta stavu z návrhu místo slova.
 * TODO(#293): dlaždice „Nabídka“ a „Zaplaceno“ pod hlavičkou (návrh 25b), až detail ponese peníze.
 * TODO(#292): „Doklady a fotky“ pod kroky (návrh 25b), až detail ponese doklady zakázky.
 * TODO(#285): co si Bára k zakázce pamatuje.
 */
export function JobDetailView({ state, onBack, onOpenRoom }: ViewProps) {
  const { job, loading, failure, retry } = state;
  const back = { label: texts.back, title: jobsSection.title, onPress: onBack };
  const roomId = job?.room_id ?? null;

  return (
    <View style={styles.screen}>
      <SafeAreaView edges={['top', 'left', 'right', 'bottom']} style={styles.fill}>
        <ScrollView style={styles.fill} contentContainerStyle={styles.content}>
          {job === null ? (
            <View style={styles.pill}>
              <HeaderPill kind="back" {...back} />
            </View>
          ) : (
            <PageHeader title={job.title} {...leadOf(job)} back={back} />
          )}
          <ReadStatus loaded={job !== null} loading={loading} failure={failure} retry={retry} loadingLabel={texts.loading} />
          {job === null ? null : <JobBody job={job} />}
        </ScrollView>
        {roomId === null ? null : (
          <View style={styles.bar}>
            <Button label={texts.openRoom} icon="usersThree" onPress={() => onOpenRoom(roomId)} />
          </View>
        )}
      </SafeAreaView>
    </View>
  );
}

/** Zákazník a místo zakázky jednou řádkou („Jana Horáková · Na Ořechovce 14“); co zakázka nemá, v ní není. */
function leadOf({ customer, job_site_address }: Job): { lead?: string } {
  const parts = [customer.name, job_site_address].filter((part) => part !== null);

  return parts.length === 0 ? {} : { lead: parts.join(' · ') };
}

/** Stav zakázky a její kroky. Stav, který aplikace nezná (novější server), slovo nemá. */
function JobBody({ job }: { job: Job }) {
  const status = [jobStatusWord(job.status), job.created_at === null ? undefined : texts.since(dayOf(job.created_at))].filter((part) => part !== undefined);
  const steps = stepsOf(job);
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
          <View style={styles.card}>
            {steps.map(({ key, ...step }) => (
              <ChapterStepRow key={key} {...step} />
            ))}
          </View>
          {older > 0 ? <Text style={styles.note}>{texts.moreVisits(older)}</Text> : null}
        </>
      )}
    </>
  );
}

/**
 * Kroky zakázky od nejstaršího, jak je čte kapitola. Z dat dnes jdou jen proběhlé návštěvy toho,
 * kdo čte (server je posílá od nejnovější, nejvýš dvacet): každá je hotový krok se dnem, vícedenní
 * s rozsahem dnů v čase firmy.
 *
 * TODO(#292): kroky z dokladů (nabídka odeslána, faktura) a čekající kroky z návrhu 25b.
 * TODO(#596): čí návštěvy smí kdo vidět, rozhodnou role; TODO(#297): omezení zpracování.
 */
function stepsOf({ visits }: Job): readonly (ChapterStep & { key: string })[] {
  return [...visits].reverse().map(({ address, starts_at, ends_at }) => ({
    key: address,
    state: 'done',
    label: texts.visit,
    note: dateOf(starts_at) === dateOf(ends_at) ? dayOf(starts_at) : rangeTitle(dateOf(starts_at), dateOf(ends_at)),
  }));
}

/** Den okamžiku v čase firmy číslem („29. 10.“). */
const dayOf = (instant: string) => shortDate(calendarDay(dateOf(instant)));

const styles = StyleSheet.create({
  screen: { flex: 1, backgroundColor: colors.fill.paper },
  fill: { flex: 1 },
  content: { paddingTop: spacing.xxs, paddingHorizontal: spacing.l, paddingBottom: spacing.l, gap: spacing.m },
  pill: { alignItems: 'flex-start' },
  status: { flexDirection: 'row', flexWrap: 'wrap', alignItems: 'baseline', gap: spacing.s },
  statusWord: { ...typography.calloutStrong, color: colors.text.ink },
  note: { ...typography.footnote, color: colors.text.gray },
  heading: { ...typography.sectionTitle, color: colors.text.ink },
  card: {
    padding: spacing.l,
    gap: spacing.m,
    borderWidth: 1,
    borderColor: colors.line.divider,
    borderRadius: radii.card,
    backgroundColor: colors.fill.paper,
    boxShadow: [shadows.card],
  },
  bar: { paddingHorizontal: spacing.l, paddingBottom: spacing.s },
});
