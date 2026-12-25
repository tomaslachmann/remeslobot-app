import type { Meta, StoryObj } from '@storybook/react-native';
import { StoryPage, StorySection } from '@/ui/stories/StorySection';
import { ProposalCard, type ProposalState } from '@/conversation/proposals/conversationProposals';
import type { ProposalOf } from '@/conversation/proposals/proposalModule';
import { base } from './proposalSamples';

/** Karta zprávy s volbami „příště se neptat“ (#489); volby se ukážou po ťuknutí na šipku vedle „Schválit“. */
const reply = (id: string, scopes: readonly ('customer' | 'everyone')[]): ProposalOf<'approval'> => ({
  ...base,
  id,
  type: 'approval',
  payload: { text: 'Můžu to Novákovi poslat?', command: { type: 'customer_reply', input: { initiated_by: 'reply', reply: { text: 'Dobrý den, v pátek v osm to stihnu.' } } } },
  answer_options: [{ decision: 'approve' }, { decision: 'decline' }, ...scopes.map((scope) => ({ decision: 'approve', allow: { area: 'messages', for: scope } }))],
});

const withCustomer = reply('p-allow-customer', ['customer', 'everyone']);
const withoutCustomer = reply('p-allow-everyone', ['everyone']);

const idle: ProposalState = { busy: null, failure: null, outcome: null };
const noop = () => undefined;

const Shown = ({ proposal }: { proposal: ProposalOf<'approval'> }) => <ProposalCard proposal={proposal} state={idle} arriving={false} onChoose={noop} onOpenRoom={noop} />;

const meta = { title: 'Rozhovor/Příště se neptat', component: ProposalCard, args: { proposal: withCustomer, state: idle, arriving: false, onChoose: noop, onOpenRoom: noop } } satisfies Meta<typeof ProposalCard>;

export default meta;

type Story = StoryObj<typeof meta>;

export const Cards: Story = {
  name: 'Celá karta',
  render: () => (
    <StoryPage>
      <StorySection title="U zákazníka i u všech" layout="column">
        <Shown proposal={withCustomer} />
      </StorySection>
      <StorySection title="Bez zákazníka" layout="column">
        <Shown proposal={withoutCustomer} />
      </StorySection>
    </StoryPage>
  ),
};
