import type { Meta, StoryObj } from '@storybook/react-native';
import { StoryPage, StorySection } from '@/ui/stories/StorySection';
import { ProposalCard, type ProposalState } from '@/conversation/proposals/conversationProposals';
import { quoteProposal, resendDocumentProposal } from './proposalSamples';

const idle: ProposalState = { busy: null, failure: null, outcome: null };
const noop = () => undefined;

const meta = {
  title: 'Rozhovor/Karta nabídky',
  component: ProposalCard,
  args: { proposal: quoteProposal(), state: idle, arriving: false, onChoose: noop, onOpenRoom: noop },
} satisfies Meta<typeof ProposalCard>;

export default meta;

type Story = StoryObj<typeof meta>;

/**
 * Karty „Poslat nabídku?“ (#1531, #1532) a „Poslat znovu?“ z tvaru vstupu `send_quote` a `resend_document`: položky
 * se sazbou, rekapitulace DPH a částka z náhledu karty (`DocumentCardPreview` na serveru). Totéž ukáže potvrzovací list
 * před podpisem. Odhad sazby je označený a schválení vypne.
 */
export const States: Story = {
  name: 'Stavy',
  render: () => (
    <StoryPage>
      <StorySection title="Poslat nabídku · schválit podpisem" layout="column">
        <ProposalCard proposal={quoteProposal()} state={idle} arriving={false} onChoose={noop} onOpenRoom={noop} />
      </StorySection>
      <StorySection title="Poslat nabídku · sazba je odhad, schválení vypnuté" layout="column">
        <ProposalCard proposal={quoteProposal({ estimated: true })} state={idle} arriving={false} onChoose={noop} onOpenRoom={noop} />
      </StorySection>
      <StorySection title="Poslat znovu · doklad s položkami" layout="column">
        <ProposalCard proposal={resendDocumentProposal()} state={idle} arriving={false} onChoose={noop} onOpenRoom={noop} />
      </StorySection>
    </StoryPage>
  ),
};
