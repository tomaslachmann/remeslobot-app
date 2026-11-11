import type { Meta, StoryObj } from '@storybook/react-native';
import { networkFailure } from '@/api/rejection';
import { drawerTexts } from '../../drawerTexts';
import type { RecordRow } from '../../records/recordSource';
import type { RecordsState } from '../../records/useRecords';
import { idleQuestion } from '../../search/ask/idleQuestion';
import { DrawerSectionView } from '../../section/DrawerSectionScreen';
import type { DrawerSectionContentProps, DrawerSectionModule } from '../drawerSection';
import { PeopleList } from './PeopleContent';
import { peopleSection } from './peopleSection';
import { PEOPLE_CUSTOMERS, PEOPLE_OTHERS, peopleViews } from './views/peopleViews';

/**
 * Přihrádka Lidé (#288, návrh 11a) v kostře přihrádky nad daty v paměti, bez serveru a navigace:
 * přepínač Zákazníci / Ostatní s počty, lidé pod písmeny s avatarem, člověk bez iniciály od
 * modelu, prázdné stavy, načítání a chyba.
 */
const noop = () => undefined;

const person = (id: string, title: string, initial: string | null, subtitle: string | null = null): RecordRow => ({
  address: `people/0192f0c1-7a3e-7000-8000-00000000000${id}`,
  kind: 'people',
  title,
  subtitle,
  date: null,
  status: null,
  initial,
  origin: null,
  job: null,
});

const customers = [
  person('1', 'Jan Dvořák', 'D', '+420 777 000 001'),
  person('2', 'Jana Horáková', 'H', '+420 777 123 456'),
  person('3', 'Ondřej Chalupa', 'Ch'),
  person('4', 'Eva Kučerová', 'K', 'eva@kucerova.cz'),
  person('5', 'Tomáš Malý', 'M'),
  person('6', 'Pavel Novák', 'N'),
  person('7', '+420 731 000 222', null),
];
const others = [person('8', 'Ing. Benešová', 'B'), person('9', 'Podlahy Kubín', 'P'), person('a', 'Tonda Liška', 'L')];

const settled = { count: null, loading: false, failure: null, retry: noop, hasMore: false, moreFailed: false, loadMore: noop } satisfies Partial<RecordsState>;

/** Přihrádka Lidé, kde pohled Zákazníci ukazuje `shown` a Ostatní `rest`; přepínač říká počty z nich. */
const sectionOf = (shown: RecordsState, rest: RecordsState): DrawerSectionModule => ({
  ...peopleSection,
  toggle: { label: drawerTexts.people.toggle, useOptions: () => peopleViews.options({ [PEOPLE_CUSTOMERS]: shown.rows?.length ?? null, [PEOPLE_OTHERS]: rest.rows?.length ?? null }) },
  Content: function StoryContent({ view }: DrawerSectionContentProps) {
    const isOthers = view === PEOPLE_OTHERS;

    return <PeopleList records={isOthers ? rest : shown} empty={isOthers ? drawerTexts.people.emptyOthers : drawerTexts.sections.people.empty} onOpen={noop} />;
  },
});

const meta = {
  title: 'Obrazovky/Šuplík · přihrádka Lidé',
  component: DrawerSectionView,
  parameters: { layout: 'fullscreen' },
  args: { companyId: 'storybook', question: idleQuestion, onBack: noop, section: sectionOf({ ...settled, rows: customers }, { ...settled, rows: others }) },
} satisfies Meta<typeof DrawerSectionView>;

export default meta;

type Story = StoryObj<typeof meta>;

const storyOf = (name: string, shown: RecordsState, rest: RecordsState = shown): Story => ({ name, args: { section: sectionOf(shown, rest) } });

export const People: Story = { name: 'Zákazníci a ostatní' };
export const More = storyOf('S další stránkou', { ...settled, rows: customers.slice(0, 3), hasMore: true }, { ...settled, rows: others });
export const Empty = storyOf('Nikdo', { ...settled, rows: [] });
export const Loading = storyOf('Načítá', { ...settled, rows: null, loading: true });
export const Failed = storyOf('Chyba čtení', { ...settled, rows: null, failure: networkFailure.message });
