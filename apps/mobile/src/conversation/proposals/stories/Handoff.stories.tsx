import type { Meta, StoryObj } from '@storybook/react-native';
import { StoryPage, StorySection } from '../../../ui/stories/StorySection';
import { ProposalCard, type ProposalState } from '../conversationProposals';
import type { CustomerMessage, ProposalOf } from '../proposalModule';

/** Předání z výpisu; `customer_message` jen když ho server pošle. */
const handoff = (id: string, message?: CustomerMessage): ProposalOf<'question'> => ({
  id,
  type: 'question',
  status: 'pending',
  payload: { kind: 'handoff', reason: 'retries_exhausted', after_input_id: 'i-1', last_input_id: 'i-2', pending_tools: [], customer_notified: true },
  appointments: [],
  answer_options: [],
  free_text_field: 'text',
  requires_signature: false,
  created_at: '2026-11-07T09:00:00Z',
  room_id: 'r-1',
  turn_id: null,
  ...(message ? { customer_message: message } : {}),
});

/** Dlouhý mail, který server zkrátil na 500 znaků. */
const longText = `${'Dobrý den, podlaha v chodbě se u vchodových dveří zvedá a mezi lamelami jsou škvíry. '.repeat(6)}`.slice(0, 500);

const named = handoff('p-handoff-named', { customer: 'Jana Horáková', customer_short: 'Horáková', text: 'Kape mi baterie pod umyvadlem a voda teče do skříňky. Můžete se na to podívat ještě tento týden?', truncated: false });
const nameless = handoff('p-handoff-nameless', { customer: null, text: 'Kdy přijedete?', truncated: false });
const empty = handoff('p-handoff-empty', { customer: 'Petr Dvořák', customer_short: 'Dvořák', text: '', truncated: false });
const truncated = handoff('p-handoff-truncated', { customer: 'Jana Horáková', customer_short: 'Horáková', text: longText, truncated: true });
const without = handoff('p-handoff-without');

const idle: ProposalState = { busy: null, failure: null, outcome: null };
const noop = () => undefined;

const Shown = ({ proposal }: { proposal: ProposalOf<'question'> }) => <ProposalCard proposal={proposal} state={idle} arriving={false} onChoose={noop} />;

const meta = { title: 'Rozhovor/Předání', component: ProposalCard, args: { proposal: named, state: idle, arriving: false, onChoose: noop } } satisfies Meta<typeof ProposalCard>;

export default meta;

type Story = StoryObj<typeof meta>;

/** Karta předání: kdo a co chtěl (#645, #171), podle citátu zprávy z 20a. */
export const CustomerMessages: Story = {
  name: 'Kdo a co chtěl',
  render: () => (
    <StoryPage>
      <StorySection title="Se jménem" layout="column">
        <Shown proposal={named} />
      </StorySection>
      <StorySection title="Zákazník bez jména" layout="column">
        <Shown proposal={nameless} />
      </StorySection>
      <StorySection title="Prázdná zpráva · jen jméno" layout="column">
        <Shown proposal={empty} />
      </StorySection>
      <StorySection title="Zkrácená zpráva · 500 znaků" layout="column">
        <Shown proposal={truncated} />
      </StorySection>
      <StorySection title="Bez zprávy · jen věta" layout="column">
        <Shown proposal={without} />
      </StorySection>
    </StoryPage>
  ),
};
