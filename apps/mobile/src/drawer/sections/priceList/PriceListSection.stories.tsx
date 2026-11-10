import type { Meta, StoryObj } from '@storybook/react-native';
import { networkFailure } from '@/api/rejection';
import type { RecordRow } from '../../records/recordSource';
import type { RecordsState } from '../../records/useRecords';
import { idleQuestion } from '../../search/ask/idleQuestion';
import { DrawerSectionView } from '../../section/DrawerSectionScreen';
import type { DrawerSectionModule } from '../drawerSection';
import { PriceListItems } from './PriceListContent';
import { priceListSection } from './priceListSection';

/**
 * Přihrádka Ceník (#294, návrh 10c, 10d, 33) v kostře přihrádky nad daty v paměti, bez serveru:
 * položky s cenou, nepotvrzená se slovem stavu, prázdný stav, načítání a chyba.
 */
const noop = () => undefined;

const item = (id: string, title: string, subtitle: string, status: 'confirmed' | 'unconfirmed'): RecordRow => ({
  address: `price_list/0192f0c1-7a3e-7000-8000-00000000000${id}`,
  kind: 'price_list',
  title,
  subtitle,
  date: null,
  status,
  initial: null,
  origin: null,
  job: null,
});

const items = [
  item('1', 'Pokládka vinylu', '350 Kč/m²', 'confirmed'),
  item('2', 'Lišty', '120 Kč/m', 'confirmed'),
  item('3', 'Vyrovnání podkladu', '180 Kč/m²', 'unconfirmed'),
  item('4', 'Práce', '650 Kč/h', 'confirmed'),
];

const settled = { count: null, loading: false, failure: null, retry: noop, hasMore: false, moreFailed: false, loadMore: noop } satisfies Partial<RecordsState>;

const sectionOf = (records: RecordsState): DrawerSectionModule => ({
  ...priceListSection,
  Content: function StoryContent() {
    return <PriceListItems records={records} />;
  },
});

const meta = {
  title: 'Obrazovky/Šuplík · přihrádka Ceník',
  component: DrawerSectionView,
  parameters: { layout: 'fullscreen' },
  args: { companyId: 'storybook', question: idleQuestion, onBack: noop, section: sectionOf({ ...settled, rows: items }) },
} satisfies Meta<typeof DrawerSectionView>;

export default meta;

type Story = StoryObj<typeof meta>;

const storyOf = (name: string, records: RecordsState): Story => ({ name, args: { section: sectionOf(records) } });

export const PriceList: Story = { name: 'Potvrzené a nepotvrzená položka' };
export const More = storyOf('S další stránkou', { ...settled, rows: items.slice(0, 2), hasMore: true });
export const Empty = storyOf('Prázdný ceník', { ...settled, rows: [] });
export const Loading = storyOf('Načítá', { ...settled, rows: null, loading: true });
export const Failed = storyOf('Chyba čtení', { ...settled, rows: null, failure: networkFailure.message });
