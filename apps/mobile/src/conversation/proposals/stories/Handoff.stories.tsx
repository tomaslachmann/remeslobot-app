import type { Meta, StoryObj } from '@storybook/react-native';
import { StoryPage, StorySection } from '@/ui/stories/StorySection';
import { ProposalCard, type ProposalState } from '@/conversation/proposals/conversationProposals';
import type { CustomerMessage, ProposalOf } from '@/conversation/proposals/proposalModule';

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

/** Okamžik přijetí před `minutes` minutami, ať příběh ukáže „dnes“ i za měsíc. */
const minutesAgo = (minutes: number) => new Date(Date.now() - minutes * 60_000).toISOString();

/** Kanál a čas zprávy, jak je server posílá vždy. */
const received = { channel: 'sms', received_at: minutesAgo(25) };

/** Dlouhý mail, který server zkrátil na 500 znaků. */
const longText = `${'Dobrý den, podlaha v chodbě se u vchodových dveří zvedá a mezi lamelami jsou škvíry. '.repeat(6)}`.slice(0, 500);

const named = handoff('p-handoff-named', { customer: 'Jana Horáková', customer_short: 'Horáková', text: 'Kape mi baterie pod umyvadlem a voda teče do skříňky. Můžete se na to podívat ještě tento týden?', truncated: false, ...received });
const nameless = handoff('p-handoff-nameless', { customer: null, text: 'Kdy přijedete?', truncated: false, ...received });
const empty = handoff('p-handoff-empty', { customer: 'Petr Dvořák', customer_short: 'Dvořák', text: '', truncated: false, ...received });
const truncated = handoff('p-handoff-truncated', { customer: 'Jana Horáková', customer_short: 'Horáková', text: longText, truncated: true, ...received });
const lastWeek = handoff('p-handoff-last-week', { customer: 'Jana Horáková', customer_short: 'Horáková', text: 'Ještě k té baterii.', truncated: false, channel: 'email', received_at: minutesAgo(3 * 24 * 60) });
const older = handoff('p-handoff-older', { customer: 'Jana Horáková', customer_short: 'Horáková', text: 'Ještě k té baterii.', truncated: false, channel: 'storefront', received_at: minutesAgo(20 * 24 * 60) });
const unknownChannel = handoff('p-handoff-unknown-channel', { customer: 'Petr Dvořák', customer_short: 'Dvořák', text: 'Dobrý den.', truncated: false, ...received, channel: 'holub' });
const without = handoff('p-handoff-without');

const idle: ProposalState = { busy: null, failure: null, outcome: null };
const noop = () => undefined;

const Shown = ({ proposal }: { proposal: ProposalOf<'question'> }) => <ProposalCard proposal={proposal} state={idle} arriving={false} onChoose={noop} onOpenRoom={noop} />;

const meta = { title: 'Rozhovor/Předání', component: ProposalCard, args: { proposal: named, state: idle, arriving: false, onChoose: noop, onOpenRoom: noop } } satisfies Meta<typeof ProposalCard>;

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
      <StorySection title="Do týdne · den a čas" layout="column">
        <Shown proposal={lastWeek} />
      </StorySection>
      <StorySection title="Starší · datum" layout="column">
        <Shown proposal={older} />
      </StorySection>
      <StorySection title="Neznámý kanál · jen čas" layout="column">
        <Shown proposal={unknownChannel} />
      </StorySection>
      <StorySection title="Bez zprávy · jen věta" layout="column">
        <Shown proposal={without} />
      </StorySection>
    </StoryPage>
  ),
};
