import type { Meta, StoryObj } from '@storybook/react-native';
import { StoryPage, StorySection } from '@/ui/stories/StorySection';
import { ProposalCard, type ProposalState } from '@/conversation/proposals/conversationProposals';
import type { ProposalOf } from '@/conversation/proposals/proposalModule';
import { proposalTexts } from '@/conversation/proposals/proposalTexts';

const question = (id: string, text: string): ProposalOf<'question'> => ({
  id,
  type: 'question',
  status: 'pending',
  payload: { kind: 'text', text },
  appointments: [],
  answer_options: [{ option: 'Ano' }, { option: 'Ne' }],
  free_text_field: 'text',
  requires_signature: false,
  created_at: '2026-11-07T09:00:00Z',
  room_id: null,
  turn_id: null,
});

const replaced = question('p-replaced', 'Mám mu to potvrdit na pátek?');
const successor = question('p-successor', 'Teď chce radši pondělí. Potvrdit?');

const idle: ProposalState = { busy: null, failure: null, outcome: null };
const noop = () => undefined;

const meta = { title: 'Rozhovor/Nahrazená otázka', component: ProposalCard, args: { proposal: replaced, state: idle, arriving: false, onChoose: noop, onOpenRoom: noop } } satisfies Meta<typeof ProposalCard>;

export default meta;

type Story = StoryObj<typeof meta>;

/** Odpověď přišla pozdě: ve dni zůstane stopa a pod ní čeká nástupce (#397, #171). */
export const ReplacedQuestion: Story = {
  name: 'Stopa a nástupce',
  render: () => (
    <StoryPage>
      <StorySection title="Pozdní odpověď na nahrazenou otázku" layout="column">
        <ProposalCard proposal={replaced} state={{ ...idle, outcome: proposalTexts.replaced }} arriving={false} onChoose={noop} onOpenRoom={noop} />
        <ProposalCard proposal={successor} state={idle} arriving={false} onChoose={noop} onOpenRoom={noop} />
      </StorySection>
    </StoryPage>
  ),
};
