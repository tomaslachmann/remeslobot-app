import type { Meta, StoryObj } from '@storybook/react-native';
import { networkFailure } from '@/api/rejection';
import { hajek, nothingYet, told } from './settingsFixtures';
import { SettingsView } from './SettingsSection';
import type { AccountSettings, NameForms, SettingsRead } from './useAccountSettings';

/**
 * Oddíl Nastavení v Účtu (#1062) nad daty v paměti, bez serveru a navigace: řemeslník, který o sobě řekl
 * všechno, nový člověk bez údajů, načítání a chyba. Jen ke čtení, „Změnit“ otevře rozhovor s Bárou.
 */
const noop = () => undefined;

const read = (settings: AccountSettings | null, nameForms: NameForms | null, extra: Partial<SettingsRead> = {}): SettingsRead => ({ settings, nameForms, loading: false, failure: null, retry: noop, ...extra });

const meta = { title: 'Účet/Oddíl Nastavení', component: SettingsView, args: { read: read(told, hajek), onChange: noop } } satisfies Meta<typeof SettingsView>;

export default meta;

type Story = StoryObj<typeof meta>;

export const Told: Story = { name: 'Vyplněné' };
export const NothingYet: Story = { name: 'Zatím nic neřekl', args: { read: read(nothingYet, null) } };
export const Loading: Story = { name: 'Načítá se', args: { read: read(null, null, { loading: true }) } };
export const Failed: Story = { name: 'Chyba načtení', args: { read: read(null, null, { failure: networkFailure.message }) } };
