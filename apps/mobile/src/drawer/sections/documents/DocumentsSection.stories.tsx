import type { Meta, StoryObj } from '@storybook/react-native';
import { networkFailure } from '@/api/rejection';
import { idleQuestion } from '../../search/ask/idleQuestion';
import type { RecordRow } from '../../records/recordSource';
import type { RecordsState } from '../../records/useRecords';
import { DrawerSectionView } from '../../section/DrawerSectionScreen';
import type { DrawerSectionModule } from '../drawerSection';
import { DocumentsList } from './DocumentsContent';
import { documentsSection } from './documentsSection';

/**
 * Přihrádka Doklady (#292, návrh 11d) v kostře přihrádky nad daty v paměti, bez serveru a navigace: faktury
 * ve všech stavech úhrady (k úhradě, po splatnosti, zaplaceno) a nabídky s platností (platí do, skončila, koncept) s datem slovy po měsících, „Ukázat další“, prázdný stav, načítání a chyba.
 * Detail dokladu ukazuje `detail/DocumentDetail.stories.tsx`.
 */
const noop = () => undefined;

/** Rok dnešku: dny letošního roku řádek říká bez roku, ze starších s rokem. */
const YEAR = new Date().getFullYear();

type RowDate = NonNullable<RecordRow['document']>['date'];

/** Řádek dokladu jako od serveru: `subtitle` je pro Báru, podtitulek v aplikaci se skládá ze `document` (věta a datum zvlášť). */
const documentRow = (kind: 'invoices' | 'quotes', id: number, title: string, summary: string, date: RowDate, status: string, created: string | null = null): RecordRow => ({
  address: `${kind}/${id}`,
  kind,
  title,
  subtitle: summary,
  date: created,
  status,
  initial: null,
  origin: null,
  job: null,
  document: { summary, date },
});

const rows = [
  documentRow('invoices', 4, 'Faktura 2026000042', 'Svoboda, 15 130 Kč, zbývá 15 130 Kč', { kind: 'due', day: `${YEAR}-11-12` }, 'payable', '2026-11-09T10:00:00+01:00'),
  documentRow('quotes', 6, 'Nabídka: Pokládka vinylu', 'Dvořák, 24 200 Kč', { kind: 'valid_until', day: `${YEAR}-12-03` }, 'sent', '2026-11-03T10:00:00+01:00'),
  documentRow('invoices', 3, 'Faktura 2026000041', 'Novák, 2 375 Kč, zbývá 2 375 Kč', { kind: 'due', day: '2025-10-22' }, 'overdue', '2026-10-22T10:00:00+01:00'),
  documentRow('quotes', 5, 'Nabídka: Koupelna', 'Malý, 80 000 Kč', { kind: 'lapsed', day: `${YEAR}-10-30` }, 'sent', '2026-10-05T10:00:00+01:00'),
  documentRow('quotes', 7, 'Nabídka: Okna', 'Kubín, 9 000 Kč', null, 'draft', '2026-09-12T10:00:00+01:00'),
  documentRow('invoices', 2, 'Faktura 2026000038', 'Malý, 4 800 Kč', null, 'paid', '2026-09-02T10:00:00+01:00'),
];

const settled: RecordsState = { rows: null, count: null, loading: false, failure: null, retry: noop, hasMore: false, moreFailed: false, loadMore: noop };

const sectionOf = (records: RecordsState): DrawerSectionModule => ({ ...documentsSection, Content: () => <DocumentsList records={records} empty={documentsSection.empty} onOpen={noop} /> });

const meta = {
  title: 'Obrazovky/Šuplík · přihrádka Doklady',
  component: DrawerSectionView,
  parameters: { layout: 'fullscreen' },
  args: { companyId: 'storybook', question: idleQuestion, onBack: noop, section: sectionOf({ ...settled, rows, count: rows.length }) },
} satisfies Meta<typeof DrawerSectionView>;

export default meta;

type Story = StoryObj<typeof meta>;

const storyOf = (name: string, records: RecordsState): Story => ({ name, args: { section: sectionOf(records) } });

export const Invoices: Story = { name: 'Faktury a nabídky s datem slovy' };
export const Empty = storyOf('Bez dokladů', { ...settled, rows: [], count: 0 });
export const LoadingMore = storyOf('Načítá další', { ...settled, rows, hasMore: true, loading: true });
export const MoreFailed = storyOf('Další stránka spadla', { ...settled, rows, hasMore: true, moreFailed: true });
export const Loading = storyOf('Načítá', { ...settled, loading: true });
export const Failed = storyOf('Chyba čtení', { ...settled, failure: networkFailure.message });
