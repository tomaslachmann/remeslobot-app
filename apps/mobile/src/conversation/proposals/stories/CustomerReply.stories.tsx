import type { Meta, StoryObj } from '@storybook/react-native';
import { StoryPage, StorySection } from '@/ui/stories/StorySection';
import { ProposalCard, type ProposalState } from '@/conversation/proposals/conversationProposals';
import type { CustomerMessage, ProposalOf } from '@/conversation/proposals/proposalModule';

const SENTENCE = 'Zákazníkovi bych odpověděla takhle. Můžu to poslat?';

/** Odpověď ke schválení z výpisu; `customer_message` jen když ho server pošle. */
const reply = (id: string, message?: CustomerMessage): ProposalOf<'approval'> => ({
  id,
  type: 'approval',
  status: 'pending',
  payload: { text: SENTENCE, command: { type: 'customer_reply', input: { initiated_by: 'reply', reply: { text: 'Dobrý den, v pátek v osm to stihnu.' }, reply_to_input_id: 'i-1' } } },
  appointments: [],
  answer_options: [{ decision: 'approve' }, { decision: 'decline' }],
  free_text_field: null,
  requires_signature: false,
  created_at: '2026-11-07T09:00:00Z',
  room_id: 'r-1',
  turn_id: null,
  ...(message ? { customer_message: message } : {}),
});

const said: CustomerMessage = { customer: 'Jana Horáková', customer_short: 'Horáková', text: 'Dobrý den, stihli byste mi položit podlahu ještě tenhle týden?', truncated: false, channel: 'storefront', received_at: new Date(Date.now() - 25 * 60_000).toISOString() };

const quoted = reply('p-reply-quoted', said);
const shortened = reply('p-reply-shortened', { ...said, channel: 'sms', text: `${'Dobrý den, podlaha v chodbě se u vchodových dveří zvedá. '.repeat(9)}`.slice(0, 500), truncated: true });
const without = reply('p-reply-without');

const idle: ProposalState = { busy: null, failure: null, outcome: null };
const noop = () => undefined;

const Shown = ({ proposal }: { proposal: ProposalOf<'approval'> }) => <ProposalCard proposal={proposal} state={idle} arriving={false} onChoose={noop} onOpenRoom={noop} />;

const meta = { title: 'Rozhovor/Odpověď ke schválení', component: ProposalCard, args: { proposal: quoted, state: idle, arriving: false, onChoose: noop, onOpenRoom: noop } } satisfies Meta<typeof ProposalCard>;

export default meta;

type Story = StoryObj<typeof meta>;

/** Nad návrhem Báry je vidět, na co odpovídá (#801). */
export const CustomerReply: Story = {
  name: 'Se slovy zákazníka',
  render: () => (
    <StoryPage>
      <StorySection title="Zpráva z výlohy" layout="column">
        <Shown proposal={quoted} />
      </StorySection>
      <StorySection title="Zkrácená SMS" layout="column">
        <Shown proposal={shortened} />
      </StorySection>
      <StorySection title="Bez dohledatelné zprávy" layout="column">
        <Shown proposal={without} />
      </StorySection>
    </StoryPage>
  ),
};
