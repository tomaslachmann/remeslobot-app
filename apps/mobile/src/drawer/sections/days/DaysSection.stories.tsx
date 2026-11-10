import type { Meta, StoryObj } from '@storybook/react-native';
import type { RecordsState } from '../../records/useRecords';
import { idleQuestion } from '../../search/ask/idleQuestion';
import { DrawerSectionView } from '../../section/DrawerSectionScreen';
import type { DrawerDay } from '../../source/drawerSource';
import type { DrawerSectionModule } from '../drawerSection';
import { DaysList } from './DaysContent';
import { daysSection } from './daysSection';

/**
 * Přihrádka Dny (#290, návrh 11e) v kostře přihrádky nad daty v paměti, bez serveru: dny od
 * nejnovějšího s dneškem, další stránka, prázdný stav, načítání a chyba.
 */
const noop = () => undefined;

const days: DrawerDay[] = [
  { date: '2026-11-09', things: 11, line: 'Dnes · 11 věcí' },
  { date: '2026-11-05', things: 9, line: 'čtvrtek · 9 věcí' },
  { date: '2026-11-04', things: 6, line: 'středa · 6 věcí' },
  { date: '2026-11-03', things: 1, line: 'úterý · 1 věc' },
];

const settled = { count: null, loading: false, failure: null, retry: noop, hasMore: false, moreFailed: false, loadMore: noop } satisfies Partial<RecordsState<DrawerDay>>;

const sectionOf = (records: RecordsState<DrawerDay>): DrawerSectionModule => ({
  ...daysSection,
  Content: function StoryContent() {
    return <DaysList records={records} today="2026-11-09" />;
  },
});

const meta = {
  title: 'Obrazovky/Šuplík · přihrádka Dny',
  component: DrawerSectionView,
  parameters: { layout: 'fullscreen' },
  args: { companyId: 'storybook', question: idleQuestion, onBack: noop, section: sectionOf({ ...settled, rows: days }) },
} satisfies Meta<typeof DrawerSectionView>;

export default meta;

type Story = StoryObj<typeof meta>;

const storyOf = (name: string, records: RecordsState<DrawerDay>): Story => ({ name, args: { section: sectionOf(records) } });

export const Days: Story = { name: 'Dny od nejnovějšího' };
export const More = storyOf('S další stránkou', { ...settled, rows: days.slice(0, 2), hasMore: true });
export const Empty = storyOf('Bez dnů', { ...settled, rows: [] });
export const Loading = storyOf('Načítá', { ...settled, rows: null, loading: true });
