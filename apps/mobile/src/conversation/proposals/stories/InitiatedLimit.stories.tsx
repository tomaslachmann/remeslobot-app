import type { Meta, StoryObj } from '@storybook/react-native';
import { StoryPage, StorySection } from '@/ui/stories/StorySection';
import { ProposalCard, type ProposalState } from '@/conversation/proposals/conversationProposals';
import type { OpenProposal, ProposalOf } from '@/conversation/proposals/proposalModule';
import { proposalTexts } from '@/conversation/proposals/proposalTexts';

const card = { id: 'p-limit', type: 'question', status: 'pending', appointments: [] as OpenProposal['appointments'], free_text_field: 'text', requires_signature: false, created_at: '2026-11-07T09:00:00Z', room_id: 'r-1', turn_id: null } as const;

/** Otázka ke stažené zprávě: možnosti posílá server, text zprávy nese až karta založená po #685. */
const asked = (text?: string): ProposalOf<'question'> => ({
  ...card,
  payload: { kind: 'initiated_limit', local_date: '2026-11-06', limit: 3, withdrawal: { message_id: 'm-1', attempt: 1, ...(text === undefined ? {} : { text }) } },
  answer_options: [{ option: 'send_anyway' }, { option: 'do_not_send' }],
});

const question = asked('Dobrý den, zítra v 8:00 dorazí technik na výměnu baterie.');
const withoutMessage = asked();
const longMessage = asked('Dobrý den, posílám souhrn domluvené práce, termín i co je potřeba připravit předem. '.repeat(8));

/** Otázka založená před #682: bez odkazu na zprávu a bez možností. */
const legacy: ProposalOf<'question'> = { ...card, payload: { kind: 'initiated_limit', local_date: '2026-11-06', limit: 3 }, answer_options: [] };

const idle: ProposalState = { busy: null, failure: null, outcome: null };
const noop = () => undefined;
const { sendAnyway, doNotSend } = proposalTexts.initiatedLimit;

const Shown = ({ proposal = question, state = idle }: { proposal?: ProposalOf<'question'>; state?: ProposalState }) => <ProposalCard proposal={proposal} state={state} arriving={false} onChoose={noop} onOpenRoom={noop} />;

const meta = { title: 'Rozhovor/Strop zpráv', component: ProposalCard, args: { proposal: question, state: idle, arriving: false, onChoose: noop, onOpenRoom: noop } } satisfies Meta<typeof ProposalCard>;

export default meta;

type Story = StoryObj<typeof meta>;

/** Otázka s možnostmi ze serveru, její stavy a starší karta bez možností. */
export const Cards: Story = {
  name: 'Karty',
  render: () => (
    <StoryPage>
      <StorySection title="Poslat i tak, nebo neposílat · s textem zprávy" layout="column">
        <Shown />
      </StorySection>
      <StorySection title="Dlouhý text se zalomí celý" layout="column">
        <Shown proposal={longMessage} />
      </StorySection>
      <StorySection title="Bez textu zprávy · založená před #685" layout="column">
        <Shown proposal={withoutMessage} />
      </StorySection>
      <StorySection title="Odesílá se" layout="column">
        <Shown state={{ ...idle, busy: sendAnyway }} />
      </StorySection>
      <StorySection title="Neprošlo, ťuknutí to zkusí znovu" layout="column">
        <Shown state={{ ...idle, failure: 'Nepodařilo se spojit se serverem.' }} />
      </StorySection>
      <StorySection title="Stopa po „Poslat i tak“" layout="column">
        <Shown state={{ ...idle, outcome: proposalTexts.answered(sendAnyway) }} />
      </StorySection>
      <StorySection title="Stopa po „Neposílat“" layout="column">
        <Shown state={{ ...idle, outcome: proposalTexts.answered(doNotSend) }} />
      </StorySection>
      <StorySection title="Starší karta · bez možností" layout="column">
        <Shown proposal={legacy} />
      </StorySection>
    </StoryPage>
  ),
};
