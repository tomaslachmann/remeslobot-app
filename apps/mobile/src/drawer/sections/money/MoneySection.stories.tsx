import type { Meta, StoryObj } from '@storybook/react-native';
import { networkFailure } from '@/api/rejection';
import { idleQuestion } from '../../search/ask/idleQuestion';
import { DrawerSectionView } from '../../section/DrawerSectionScreen';
import type { DrawerRead } from '../../source/useDrawerRead';
import type { DrawerSectionModule } from '../drawerSection';
import { money, noMoney } from './moneyFixtures';
import { MoneyView } from './MoneyContent';
import { moneySection } from './moneySection';
import type { DrawerMoney } from './MoneyContent';

/**
 * Přihrádka Peníze (#1526, návrh 10c) v kostře přihrádky nad daty v paměti, bez serveru a navigace: souhrn měsíce,
 * kdo dluží (po splatnosti i ve splatnosti, částečně zaplacená faktura), naposledy zaplaceno („řekl jsi“, „z banky“),
 * nikdo nedluží, prázdný stav, načítání a chyba.
 */
const noop = () => undefined;
const now = new Date();

const read = (data: DrawerMoney | null, extra: Partial<DrawerRead<DrawerMoney>> = {}): DrawerRead<DrawerMoney> => ({ data, loading: false, failure: null, retry: noop, ...extra });

const sectionOf = (state: DrawerRead<DrawerMoney>, gender: 'female' | 'male' | null = null): DrawerSectionModule => ({
  ...moneySection,
  Content: function StoryContent() {
    return <MoneyView read={state} gender={gender} now={now} onOpen={noop} />;
  },
});

const meta = {
  title: 'Obrazovky/Šuplík · přihrádka Peníze',
  component: DrawerSectionView,
  parameters: { layout: 'fullscreen' },
  args: { companyId: 'storybook', question: idleQuestion, onBack: noop, section: sectionOf(read(money)) },
} satisfies Meta<typeof DrawerSectionView>;

export default meta;

type Story = StoryObj<typeof meta>;

const storyOf = (name: string, state: DrawerRead<DrawerMoney>, gender: 'female' | 'male' | null = null): Story => ({ name, args: { section: sectionOf(state, gender) } });

export const Month: Story = { name: 'Měsíc s dluhy a platbami' };
export const Female = storyOf('Účet v ženském rodě („řekla jsi“)', read(money), 'female');
export const Partly = storyOf('Částečně zaplacená faktura, odběratel bez jména', read({ ...money, debtors: [{ ...money.debtors[1], buyer: null, outstanding: 500000 }] }));
export const NobodyOwes = storyOf('Nikdo nedluží', read({ ...money, debtors: [] }));
export const Empty = storyOf('Bez faktur a plateb', read(noMoney));
export const Loading = storyOf('Načítá', read(null, { loading: true }));
export const Failed = storyOf('Chyba čtení', read(null, { failure: networkFailure.message }));
