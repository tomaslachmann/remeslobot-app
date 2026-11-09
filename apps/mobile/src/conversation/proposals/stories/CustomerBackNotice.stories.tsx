import type { Meta, StoryObj } from '@storybook/react-native';
import { ProposalCard, type ProposalState } from '@/conversation/proposals/conversationProposals';
import type { CustomerMessage, ProposalOf } from '@/conversation/proposals/proposalModule';
import { StoryPage, StorySection } from '@/ui/stories/StorySection';

/** Oznámení z výpisu; `customer_message` jen když ho server pošle. */
const notice = (id: string, message?: CustomerMessage, customer?: ProposalOf<'notice'>['customer']): ProposalOf<'notice'> => ({
  id,
  type: 'notice',
  status: 'pending',
  payload: { text: 'Zákazník se znovu ozval.' },
  appointments: [],
  answer_options: [{ acknowledged: true }],
  free_text_field: null,
  requires_signature: false,
  created_at: '2026-11-07T09:00:00Z',
  room_id: 'r-1',
  turn_id: null,
  ...(customer ? { customer } : {}),
  ...(message ? { customer_message: message } : {}),
});

const received = { channel: 'sms', received_at: new Date(Date.now() - 25 * 60_000).toISOString() };
const person = { id: 'c-1', name: null, short_name: null, initial: null, name_forms: null, identifier: '+420 731 000 111' };

const named = notice('p-back-named', { customer: 'Jana Nováková', customer_short: 'Nováková', text: 'Prosím Vás, ozve se mi někdo ohledně té podlahy?', truncated: false, ...received });
const nameless = notice('p-back-nameless', { customer: null, text: 'Kdy přijedete?', truncated: false, ...received }, person);
const hidden = notice('p-back-hidden', { customer: null, text: 'Vzkaz: ozvěte se.', truncated: false, ...received, channel: 'phone' });
const withoutMessage = notice('p-back-without');

const idle: ProposalState = { busy: null, failure: null, outcome: null };
const noop = () => undefined;

const Shown = ({ proposal }: { proposal: ProposalOf<'notice'> }) => <ProposalCard proposal={proposal} state={idle} arriving={false} onChoose={noop} onOpenRoom={noop} />;

const meta = { title: 'Rozhovor/Znovu se ozval', component: ProposalCard, args: { proposal: named, state: idle, arriving: false, onChoose: noop, onOpenRoom: noop } } satisfies Meta<typeof ProposalCard>;

export default meta;

type Story = StoryObj<typeof meta>;

/** Oznámení řekne, kdo se znovu ozval a co napsal (#856). */
export const WhoAndWhat: Story = {
  name: 'Kdo a co',
  render: () => (
    <StoryPage>
      <StorySection title="Se jménem" layout="column">
        <Shown proposal={named} />
      </StorySection>
      <StorySection title="Bez jména · číslo" layout="column">
        <Shown proposal={nameless} />
      </StorySection>
      <StorySection title="Skryté číslo" layout="column">
        <Shown proposal={hidden} />
      </StorySection>
      <StorySection title="Bez zprávy · tichá varianta" layout="column">
        <Shown proposal={withoutMessage} />
      </StorySection>
    </StoryPage>
  ),
};
