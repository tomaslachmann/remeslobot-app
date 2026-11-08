import type { Meta, StoryObj } from '@storybook/react-native';
import { onlineManager } from '@tanstack/react-query';
import { useEffect } from 'react';
import { ProposalCard, type ProposalState } from '@/conversation/proposals/conversationProposals';
import type { OpenProposal } from '@/conversation/proposals/proposalModule';
import { approval, notice, question } from '@/testSupport/proposalKinds';
import { StoryPage, StorySection } from '@/ui/stories/StorySection';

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
        <Shown proposal={notice('r-1')} />
      </StorySection>
      <StorySection title="Otázka větou" layout="column">
        <Shown proposal={question(null)} />
      </StorySection>
      <StorySection title="Schválení" layout="column">
        <Shown proposal={approval('r-1')} />
      </StorySection>
    </StoryPage>
  );
}

const meta = { title: 'Rozhovor/Návrhy bez signálu', component: ProposalCard, args: { proposal: notice('r-1'), state: idle, arriving: false, onChoose: noop, onOpenRoom: noop } } satisfies Meta<typeof ProposalCard>;

export default meta;

type Story = StoryObj<typeof meta>;

/** Schválení i odpovědi jsou neaktivní, do místnosti se jít dá. */
export const Offline: Story = { name: 'Bez signálu', render: () => <OfflineCards /> };
