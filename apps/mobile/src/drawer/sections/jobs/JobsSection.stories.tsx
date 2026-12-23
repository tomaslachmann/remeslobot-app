import type { Meta, StoryObj } from '@storybook/react-native';
import { useState } from 'react';
import { networkFailure } from '@/api/rejection';
import { drawerTexts } from '../../drawerTexts';
import { idleQuestion } from '../../search/ask/idleQuestion';
import type { RecordRow } from '../../records/recordSource';
import type { RecordsState } from '../../records/useRecords';
import { DrawerSectionView } from '../../section/DrawerSectionScreen';
import type { DrawerSectionContentProps, DrawerSectionModule } from '../drawerSection';
import { JobsList } from './JobsContent';
import { jobsSection } from './jobsSection';
import { JOBS_CLOSED, JOBS_OPEN, jobViews } from './views/jobViews';

/**
 * Přihrádka Zakázky (#913, #950, návrh 11c) v kostře přihrádky nad daty v paměti, bez serveru
 * a navigace: přepínač Rozdělané / Hotové s počty, karty ve všech stavech (každá věta stavu, slovo
 * stavu, průběh, ztlumená nabídka, uzavřené), „Ukázat další“, prázdné stavy, načítání a chyba.
 * Karty jsou tlačítka, detail zakázky ale otevírá až navigace; ukazuje ho `detail/JobDetail.stories.tsx`.
 */
const noop = () => undefined;

/** Dnešek firmy v příbězích: úterý 10. 11. 2026. */
const TODAY = '2026-11-10';

type Glance = NonNullable<RecordRow['job']>;
type Customer = Glance['customer'];

/** Zákazník s tvary krátkého jména od modelu; `accusative` je i tvar, kterým věta stavu končí. */
const customer = (id: number, short_name: string, accusative: string): Customer => ({
  address: `people/${id}`,
  name: short_name,
  short_name,
  initial: short_name.charAt(0),
  name_forms: { genitive: accusative, dative: accusative, accusative, instrumental: accusative },
});
const svoboda = customer(11, 'Svoboda', 'Svobodu');
const horakova = customer(12, 'Horáková', 'Horákovou');
const kucerova = customer(13, 'Kučerová', 'Kučerovou');
const dvorak = customer(14, 'Dvořák', 'Dvořáka');
const glance = (person: Customer, rest: Partial<Glance> = {}): Glance => ({ customer: person, sentence: null, progress: null, quoted_at: null, muted: false, money: null, ...rest });

const job = (id: number, title: string, status: string, subtitle: string | null = null, data: Glance | null = null): RecordRow => ({ address: `jobs/${id}`, kind: 'jobs', title, subtitle, date: null, status, initial: null, origin: null, job: data });

const open = [
  job(1, 'Pokládka vinylu', 'in_progress', 'Svoboda, Bubeneč', glance(svoboda, { progress: { day: 2, days: 3, next_at: '2026-11-11T07:30:00+01:00' } })),
  job(2, 'Podlaha 2026', 'quoted', 'Horáková', glance(horakova, { sentence: 'waiting_on_customer', quoted_at: '2026-11-05T10:00:00+01:00', money: { currency: 'CZK', quote: { address: 'quotes/1', payable_hellers: 1_254_600, state: 'sent' }, paid_hellers: 0 } })),
  job(3, 'Obhlídka kuchyně', 'enquiry', 'Kučerová', glance(kucerova, { sentence: 'proposed' })),
  job(4, 'Podlaha', 'quoted', 'Dvořák', glance(dvorak, { sentence: 'waiting_on_customer', quoted_at: '2026-10-22T09:00:00+02:00', muted: true })),
  job(5, 'Podlaha v chodbě', 'agreed', 'Dvořák, Dejvice', glance(dvorak, { sentence: 'waiting_on_you', progress: { day: 0, days: 2, next_at: '2026-11-17T08:00:00+01:00' } })),
  job(6, 'Koupelna u Svobodů', 'in_progress', 'Svoboda', glance(svoboda, { progress: { day: 1, days: 1, next_at: '2026-11-10T13:00:00+01:00' } })),
  job(7, 'Schody na půdu', 'quoted', 'Kunc, Kladno', glance({ address: 'people/15', name: 'Kunc', short_name: null, initial: null, name_forms: null }, { sentence: 'waiting_on_customer' })),
];
const closed = [job(8, 'Koupelna', 'completed', 'Malý'), job(9, 'Terasa', 'lost', 'Novák, Řevnice'), job(10, 'Plot', 'cancelled')];
const older = [job(11, 'Schodiště', 'completed', 'Černá'), job(12, 'Kuchyňská linka', 'completed', 'Veselý, Smíchov')];

const settled = { count: null, loading: false, failure: null, retry: noop, hasMore: false, moreFailed: false, loadMore: noop } satisfies Partial<RecordsState>;

/** Obsah nad pevným stavem: `states` říká, co vidí každý pohled. */
const contentOf = (states: { open: RecordsState; closed: RecordsState }) =>
  function StoryContent({ view }: DrawerSectionContentProps) {
    const isClosed = view === JOBS_CLOSED;

    return <JobsList records={isClosed ? states.closed : states.open} today={TODAY} empty={isClosed ? drawerTexts.jobs.emptyClosed : drawerTexts.sections.jobs.empty} onOpen={noop} />;
  };

/** Hotové mají druhou stránku, kterou „Ukázat další“ přidá. */
function PagedContent({ view }: DrawerSectionContentProps) {
  const [all, setAll] = useState(false);
  const isClosed = view === JOBS_CLOSED;
  const records: RecordsState = isClosed ? { ...settled, rows: all ? [...closed, ...older] : closed, hasMore: !all, loadMore: () => setAll(true) } : { ...settled, rows: open };

  return <JobsList records={records} today={TODAY} empty={drawerTexts.sections.jobs.empty} onOpen={noop} />;
}

/** Rozdělané, dokud vstup do šuplíku nepřišel: pokračování práce má den a datum místo „zítra“. */
function TodaylessContent() {
  return <JobsList records={{ ...settled, rows: open }} today={null} empty={drawerTexts.sections.jobs.empty} onOpen={noop} />;
}

const sameInBoth = (records: RecordsState) => contentOf({ open: records, closed: records });

/** Přihrádka Zakázky nad obsahem `Content`; přepínač říká počty `openCount` a `closedCount` místo čtení ze serveru. */
const sectionOf = (Content: typeof PagedContent, openCount: number | null, closedCount: number | null): DrawerSectionModule => ({
  ...jobsSection,
  toggle: { label: drawerTexts.jobs.toggle, useOptions: () => jobViews.options({ [JOBS_OPEN]: openCount, [JOBS_CLOSED]: closedCount }) },
  Content,
});

const meta = {
  title: 'Obrazovky/Šuplík · přihrádka Zakázky',
  component: DrawerSectionView,
  parameters: { layout: 'fullscreen' },
  args: { companyId: 'storybook', question: idleQuestion, onBack: noop, section: sectionOf(PagedContent, open.length, closed.length + older.length) },
} satisfies Meta<typeof DrawerSectionView>;

export default meta;

type Story = StoryObj<typeof meta>;

/** Příběh, kde oba pohledy ukazují totéž; počet v přepínači je, jen když řádky přišly. */
const storyOf = (name: string, records: RecordsState): Story => {
  const count = records.rows?.length ?? null;

  return { name, args: { section: sectionOf(sameInBoth(records), count, count) } };
};

export const Jobs: Story = { name: 'Rozdělané a hotové' };
export const WithoutToday: Story = { name: 'Dnešek firmy ještě nepřišel', args: { section: sectionOf(TodaylessContent, open.length, null) } };
export const Empty = storyOf('Bez zakázek', { ...settled, rows: [] });
export const LoadingMore = storyOf('Načítá další', { ...settled, rows: open, hasMore: true, loading: true });
export const MoreFailed = storyOf('Další stránka spadla', { ...settled, rows: open, hasMore: true, moreFailed: true });
export const Loading = storyOf('Načítá', { ...settled, rows: null, loading: true });
export const Failed = storyOf('Chyba čtení', { ...settled, rows: null, failure: networkFailure.message });
