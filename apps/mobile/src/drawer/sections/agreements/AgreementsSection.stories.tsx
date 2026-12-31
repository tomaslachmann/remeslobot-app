import type { Meta, StoryObj } from '@storybook/react-native';
import { networkFailure } from '@/api/rejection';
import { idleQuestion } from '../../search/ask/idleQuestion';
import { DrawerSectionView } from '../../section/DrawerSectionScreen';
import type { DrawerRead } from '../../source/useDrawerRead';
import type { DrawerSectionModule } from '../drawerSection';
import { AgreementsView } from './AgreementsContent';
import { emptyAgreements, fullAgreements } from './agreementsFixtures';
import type { DrawerAgreements } from './agreementsParts';
import { agreementsSection } from './agreementsSection';

/**
 * Přihrádka Dohody (#295, návrh 33a, 33b) v kostře přihrádky nad daty v paměti, bez serveru: všech pět
 * oddílů s „Změnit“ u položek, nová firma s prázdnými stavy a bez „Čeká na tvoje ano“, načítání a chyba.
 */
const noop = () => undefined;
const now = new Date(2026, 10, 9, 8, 0);

const read = (data: DrawerAgreements | null, extra: Partial<DrawerRead<DrawerAgreements>> = {}): DrawerRead<DrawerAgreements> => ({ data, loading: false, failure: null, retry: noop, ...extra });

const sectionOf = (state: DrawerRead<DrawerAgreements>): DrawerSectionModule => ({
  ...agreementsSection,
  Content: function StoryContent() {
    return <AgreementsView read={state} onChange={noop} onEnd={noop} now={now} />;
  },
});

const meta = {
  title: 'Obrazovky/Šuplík · přihrádka Dohody',
  component: DrawerSectionView,
  parameters: { layout: 'fullscreen' },
  args: { companyId: 'storybook', question: idleQuestion, onBack: noop, section: sectionOf(read(fullAgreements)) },
} satisfies Meta<typeof DrawerSectionView>;

export default meta;

type Story = StoryObj<typeof meta>;

const storyOf = (name: string, state: DrawerRead<DrawerAgreements>): Story => ({ name, args: { section: sectionOf(state) } });

export const Full: Story = { name: 'Všech pět oddílů' };
export const NewCompany = storyOf('Nová firma · prázdné stavy, nic nečeká', read(emptyAgreements));
export const NotYet = storyOf('Povolení, které zatím nic nepovolí', read({ ...emptyAgreements, autonomy: [{ area: 'appointments', level: 'act', allows: false }] }));
export const Loading = storyOf('Načítá se', read(null, { loading: true }));
export const Failed = storyOf('Čtení spadlo', read(null, { failure: networkFailure.message }));
