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
 * ve všech stavech úhrady (k úhradě, po splatnosti, zaplaceno), „Ukázat další“, prázdný stav, načítání a chyba.
 * Detail dokladu ukazuje `detail/DocumentDetail.stories.tsx`.
 */
const noop = () => undefined;

const invoice = (id: number, title: string, subtitle: string, status: string): RecordRow => ({ address: `invoices/${id}`, kind: 'invoices', title, subtitle, date: null, status, initial: null, origin: null, job: null });

const rows = [
  invoice(4, 'Faktura 2026000042', 'Svoboda, 15 130 Kč, zbývá 15 130 Kč, splatnost 2026-11-12', 'payable'),
  invoice(3, 'Faktura 2026000041', 'Novák, 2 375 Kč, zbývá 2 375 Kč, splatnost 2026-10-22', 'overdue'),
  invoice(2, 'Faktura 2026000038', 'Malý, 4 800 Kč', 'paid'),
];

const settled: RecordsState = { rows: null, count: null, loading: false, failure: null, retry: noop, hasMore: false, moreFailed: false, loadMore: noop };

const sectionOf = (records: RecordsState): DrawerSectionModule => ({ ...documentsSection, Content: () => <DocumentsList records={records} onOpen={noop} /> });

const meta = {
  title: 'Obrazovky/Šuplík · přihrádka Doklady',
  component: DrawerSectionView,
  parameters: { layout: 'fullscreen' },
  args: { companyId: 'storybook', question: idleQuestion, onBack: noop, section: sectionOf({ ...settled, rows, count: rows.length }) },
} satisfies Meta<typeof DrawerSectionView>;

export default meta;

type Story = StoryObj<typeof meta>;

const storyOf = (name: string, records: RecordsState): Story => ({ name, args: { section: sectionOf(records) } });

export const Invoices: Story = { name: 'Faktury podle stavu úhrady' };
export const Empty = storyOf('Bez dokladů', { ...settled, rows: [], count: 0 });
export const LoadingMore = storyOf('Načítá další', { ...settled, rows, hasMore: true, loading: true });
export const MoreFailed = storyOf('Další stránka spadla', { ...settled, rows, hasMore: true, moreFailed: true });
export const Loading = storyOf('Načítá', { ...settled, loading: true });
export const Failed = storyOf('Chyba čtení', { ...settled, failure: networkFailure.message });
