import type { Meta, StoryObj } from '@storybook/react-native';
import { StoryPage, StorySection } from '@/ui/stories/StorySection';
import { ProposalCard, type ProposalState } from '@/conversation/proposals/conversationProposals';
import type { ProposalOf } from '@/conversation/proposals/proposalModule';
import { proposalTexts } from '@/conversation/proposals/proposalTexts';
import { base } from './proposalSamples';
import { defaultAssistant } from '@/ui/identity/assistant/assistantIdentity';

/** Nabídka kalendáře (#1635): „Povolit“ je jen v sestavení aplikace s nativním modulem kalendáře, bez něj je jen „Teď ne“. */
const calendar: ProposalOf<'question'> = {
  ...base,
  id: 'p-access',
  type: 'question',
  payload: {
    kind: 'access_offer',
    access: 'calendar',
    text: 'Termíny pak domluvím jen do volna.',
    sees: 'Bára uvidí jen, kdy máš v kalendáři telefonu obsazeno. Názvy, místa ani popisy událostí neuvidí.',
  },
  answer_options: [{ option: 'allow' }, { option: 'not_now' }],
};

/** Oznámení (#304): „Povolit“ je jen v sestavení aplikace s nativním modulem oznámení. */
const notifications: ProposalOf<'question'> = {
  ...calendar,
  id: 'p-access-notifications',
  payload: { kind: 'access_offer', access: 'notifications', text: 'Dám ti vědět, když se někdo ozve.', sees: 'Pošlu ti oznámení, když od tebe budu něco potřebovat nebo pro tebe budu mít zprávu. Bez oznámení to uvidíš, až otevřeš aplikaci.' },
};

const idle: ProposalState = { busy: null, failure: null, outcome: null };
const noop = () => undefined;

const Shown = ({ proposal, state = idle }: { proposal: ProposalOf<'question'>; state?: ProposalState }) => (
  <ProposalCard proposal={proposal} state={state} arriving={false} onChoose={noop} onOpenRoom={noop} />
);

const meta = { title: 'Rozhovor/Nabídka přístupu', component: ProposalCard, args: { proposal: calendar, state: idle, arriving: false, onChoose: noop, onOpenRoom: noop } } satisfies Meta<typeof ProposalCard>;

export default meta;

type Story = StoryObj<typeof meta>;

export const Kinds: Story = {
  name: 'Druhy přístupu',
  render: () => (
    <StoryPage>
      <StorySection title="Kalendář" layout="column">
        <Shown proposal={calendar} />
      </StorySection>
      <StorySection title="Oznámení" layout="column">
        <Shown proposal={notifications} />
      </StorySection>
    </StoryPage>
  ),
};

export const DeniedBySystem: Story = {
  name: 'Telefon oprávnění nedal',
  render: () => (
    <StoryPage>
      <StorySection title="Zamítnuto systémem · odkaz do nastavení" layout="column">
        <Shown proposal={calendar} state={{ ...idle, failure: proposalTexts.accessOffer.denied(defaultAssistant) }} />
      </StorySection>
    </StoryPage>
  ),
};
