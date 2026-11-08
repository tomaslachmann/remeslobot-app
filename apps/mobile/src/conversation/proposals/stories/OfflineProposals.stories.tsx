import type { Meta, StoryObj } from '@storybook/react-native';
import { onlineManager } from '@tanstack/react-query';
import { useEffect } from 'react';
import { ProposalCard, type ProposalState } from '@/conversation/proposals/conversationProposals';
import type { OpenProposal } from '@/conversation/proposals/proposalModule';
import { StoryPage, StorySection } from '@/ui/stories/StorySection';

const base = { status: 'pending', free_text_field: null, requires_signature: false, created_at: '2026-11-08T09:00:00Z', turn_id: null, appointments: [] as OpenProposal['appointments'] } as const;

const notice: OpenProposal = { ...base, room_id: 'r-1', id: 'p-notice', type: 'notice', payload: { text: 'Horáková poslala novou poptávku na podlahu do chodby.' }, answer_options: [{ acknowledged: true }] };
const question: OpenProposal = { ...base, room_id: null, id: 'p-question', type: 'question', payload: { kind: 'text', text: 'Dám jí devět, nebo čtyři?', options: ['V devět.', 'Ve čtyři.'] }, answer_options: [{ option: 'V devět.' }, { option: 'Ve čtyři.' }] };
const approval: OpenProposal = {
  ...base,
  room_id: 'r-1',
  id: 'p-approval',
  type: 'approval',
  payload: { command: { type: 'customer_reply', input: { reply: { text: 'Dobrý den, přijedu ve čtvrtek.' } } }, text: 'Pošlu jí tohle?' },
  answer_options: [{ decision: 'approve' }, { decision: 'decline' }],
};

const idle: ProposalState = { busy: null, failure: null, outcome: null };
const noop = () => undefined;

const Shown = ({ proposal }: { proposal: OpenProposal }) => <ProposalCard proposal={proposal} state={idle} arriving={false} onChoose={noop} onOpenRoom={noop} />;

/** Stav připojení je společný pro celou aplikaci: story ho po dobu zobrazení vypne. */
function OfflineCards() {
  useEffect(() => {
    onlineManager.setOnline(false);

    return () => onlineManager.setOnline(true);
  }, []);

  return (
    <StoryPage>
      <StorySection title="Oznámení s místností" layout="column">
        <Shown proposal={notice} />
      </StorySection>
      <StorySection title="Otázka větou" layout="column">
        <Shown proposal={question} />
      </StorySection>
      <StorySection title="Schválení" layout="column">
        <Shown proposal={approval} />
      </StorySection>
    </StoryPage>
  );
}

const meta = { title: 'Rozhovor/Návrhy bez signálu', component: ProposalCard, args: { proposal: notice, state: idle, arriving: false, onChoose: noop, onOpenRoom: noop } } satisfies Meta<typeof ProposalCard>;

export default meta;

type Story = StoryObj<typeof meta>;

/** Schválení i odpovědi jsou neaktivní, do místnosti se jít dá. */
export const Offline: Story = { name: 'Bez signálu', render: () => <OfflineCards /> };
