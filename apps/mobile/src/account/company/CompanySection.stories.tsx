import type { Meta, StoryObj } from '@storybook/react-native';
import { networkFailure } from '@/api/rejection';
import { CompanyView } from './CompanySection';
import { registered, toldByHand } from './companyFixtures';
import type { CompanyDetails, CompanyRead } from './useCompanyDetails';

/**
 * Oddíl Firma v Účtu (#1560) nad daty v paměti, bez serveru a navigace: firma z registru s účty,
 * firma řečená ručně bez účtu (prázdný stav), načítání a chyba. Jen ke čtení, „Změnit“ otevře rozhovor s Bárou.
 */
const noop = () => undefined;

const read = (details: CompanyDetails | null, extra: Partial<CompanyRead> = {}): CompanyRead => ({ details, loading: false, failure: null, retry: noop, ...extra });

const meta = { title: 'Účet/Oddíl Firma', component: CompanyView, args: { read: read(registered), onChange: noop } } satisfies Meta<typeof CompanyView>;

export default meta;

type Story = StoryObj<typeof meta>;

export const FromRegister: Story = { name: 'Z registru, dva účty' };
export const ToldByHand: Story = { name: 'Řečeno ručně, bez účtu', args: { read: read(toldByHand) } };
export const Loading: Story = { name: 'Načítá se', args: { read: read(null, { loading: true }) } };
export const Failed: Story = { name: 'Chyba načtení', args: { read: read(null, { failure: networkFailure.message }) } };
