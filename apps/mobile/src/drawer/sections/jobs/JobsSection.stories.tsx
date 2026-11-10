import type { Meta, StoryObj } from '@storybook/react-native';
import { useState } from 'react';
import { networkFailure } from '@/api/rejection';
import { drawerTexts } from '../../drawerTexts';
import { idleQuestion } from '../../search/ask/idleQuestion';
import type { RecordRow } from '../../records/recordSource';
import type { RecordsState } from '../../records/useRecords';
import { DrawerSectionView } from '../../section/DrawerSectionScreen';
import type { DrawerSectionContentProps } from '../drawerSection';
import { JOBS_CLOSED, JobsList } from './JobsContent';
import { jobsSection } from './jobsSection';

/**
 * Přihrádka Zakázky (#913, návrh 11c) v kostře přihrádky nad daty v paměti, bez serveru a navigace:
 * přepínač Rozdělané / Hotové, řádky se slovem stavu, „Ukázat další“, prázdné stavy, načítání
 * a chyba. Řádky jsou tlačítka, detail zakázky ale otevírá až navigace; ukazuje ho
 * `detail/JobDetail.stories.tsx`.
 */
const noop = () => undefined;

const job = (id: number, title: string, status: string, subtitle: string | null = null): RecordRow => ({ address: `jobs/${id}`, kind: 'jobs', title, subtitle, date: null, status });

const open = [
  job(1, 'Pokládka vinylu', 'in_progress', 'Svoboda, Bubeneč'),
  job(2, 'Podlaha 2026', 'quoted', 'Horáková'),
  job(3, 'Obhlídka kuchyně', 'enquiry', 'Kučerová'),
  job(4, 'Podlaha v chodbě', 'agreed', 'Dvořák, Dejvice'),
];
const closed = [job(5, 'Koupelna', 'completed', 'Malý'), job(6, 'Terasa', 'lost', 'Novák, Řevnice'), job(7, 'Plot', 'cancelled')];
const older = [job(8, 'Schodiště', 'completed', 'Černá'), job(9, 'Kuchyňská linka', 'completed', 'Veselý, Smíchov')];

const settled = { loading: false, failure: null, retry: noop, hasMore: false, moreFailed: false, loadMore: noop } satisfies Partial<RecordsState>;

/** Obsah nad pevným stavem: `states` říká, co vidí každý pohled. */
const contentOf = (states: { open: RecordsState; closed: RecordsState }) =>
  function StoryContent({ view }: DrawerSectionContentProps) {
    const isClosed = view === JOBS_CLOSED;

    return <JobsList records={isClosed ? states.closed : states.open} empty={isClosed ? drawerTexts.jobs.emptyClosed : drawerTexts.sections.jobs.empty} onOpen={noop} />;
  };

/** Hotové mají druhou stránku, kterou „Ukázat další“ přidá. */
function PagedContent({ view }: DrawerSectionContentProps) {
  const [all, setAll] = useState(false);
  const isClosed = view === JOBS_CLOSED;
  const records: RecordsState = isClosed ? { ...settled, rows: all ? [...closed, ...older] : closed, hasMore: !all, loadMore: () => setAll(true) } : { ...settled, rows: open };

  return <JobsList records={records} empty={drawerTexts.sections.jobs.empty} onOpen={noop} />;
}

const sameInBoth = (records: RecordsState) => contentOf({ open: records, closed: records });

const meta = {
  title: 'Obrazovky/Šuplík · přihrádka Zakázky',
  component: DrawerSectionView,
  parameters: { layout: 'fullscreen' },
  args: { companyId: 'storybook', question: idleQuestion, onBack: noop, section: { ...jobsSection, Content: PagedContent } },
} satisfies Meta<typeof DrawerSectionView>;

export default meta;

type Story = StoryObj<typeof meta>;

const storyOf = (name: string, records: RecordsState): Story => ({ name, args: { section: { ...jobsSection, Content: sameInBoth(records) } } });

export const Jobs: Story = { name: 'Rozdělané a hotové' };
export const Empty = storyOf('Bez zakázek', { ...settled, rows: [] });
export const LoadingMore = storyOf('Načítá další', { ...settled, rows: open, hasMore: true, loading: true });
export const MoreFailed = storyOf('Další stránka spadla', { ...settled, rows: open, hasMore: true, moreFailed: true });
export const Loading = storyOf('Načítá', { ...settled, rows: null, loading: true });
export const Failed = storyOf('Chyba čtení', { ...settled, rows: null, failure: networkFailure.message });
