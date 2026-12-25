import type { Meta, StoryObj } from '@storybook/react-native';
import { StoryPage, StorySection } from '@/ui/stories/StorySection';
import { ProposalCard, type ProposalState } from '@/conversation/proposals/conversationProposals';
import type { ProposalOf } from '@/conversation/proposals/proposalModule';
import { cancelCard, movesCard, offerCard, rescheduleCard } from './proposalSamples';

/**
 * Karty termínu od řemeslníka (#1600): nabídka, přesun a zrušení, a přesun víc termínů kvůli
 * nepřítomnosti (#1611, 26a). Tvar vstupu je stejný jako z API (řetěz `chain`, u víc termínů `move_appointments`);
 * karta ukáže komu, čas a znění zprávy s podpisem řemeslníka. Schvaluje se ťuknutím, bez Face ID.
 */
const idle: ProposalState = { busy: null, failure: null, outcome: null };
const noop = () => undefined;

const Shown = ({ proposal }: { proposal: ProposalOf<'approval'> }) => <ProposalCard proposal={proposal} state={idle} arriving={false} onChoose={noop} onOpenRoom={noop} />;

const meta = { title: 'Rozhovor/Schválení termínu', component: ProposalCard, args: { proposal: offerCard(), state: idle, arriving: false, onChoose: noop, onOpenRoom: noop } } satisfies Meta<typeof ProposalCard>;

export default meta;

type Story = StoryObj<typeof meta>;

export const Cards: Story = {
  name: 'Karty',
  render: () => (
    <StoryPage>
      <StorySection title="Nabídka termínu" layout="column">
        <Shown proposal={offerCard()} />
      </StorySection>
      <StorySection title="Přesun termínu" layout="column">
        <Shown proposal={rescheduleCard()} />
      </StorySection>
      <StorySection title="Zrušení termínu" layout="column">
        <Shown proposal={cancelCard()} />
      </StorySection>
      <StorySection title="Přesun víc termínů" layout="column">
        <Shown proposal={movesCard()} />
      </StorySection>
    </StoryPage>
  ),
};
