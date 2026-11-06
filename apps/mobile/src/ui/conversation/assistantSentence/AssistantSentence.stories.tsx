import type { Meta, StoryObj } from '@storybook/react-native';
import { useState } from 'react';
import { StoryPage, StorySection } from '../../stories/StorySection';
import { Button } from '../../controls/button/Button';
import { AssistantSentence } from './AssistantSentence';

const meta = {
  title: 'Rozhovor/Věta Báry',
  component: AssistantSentence,
  args: { assistantName: 'Bára', text: 'Zítra máš jeden termín: v 13:00 obhlídku u pana Dvořáka. Mám ti připomenout, co s sebou?' },
} satisfies Meta<typeof AssistantSentence>;

export default meta;

type Story = StoryObj<typeof meta>;

function Replay({ text }: { text: string }) {
  const [round, setRound] = useState(0);

  return (
    <>
      <AssistantSentence key={round} assistantName="Bára" text={text} spoken={{ complete: true }} />
      <Button label="Přehrát znovu" variant="secondary" size="S" onPress={() => setRound(round + 1)} />
    </>
  );
}

/** Po slovech jako v onboardingu (sekce 13): tempo, pauzy po čárce a tečce, po dosednutí klid. */
export const Design: Story = {
  name: 'Jako v návrhu',
  render: (args) => (
    <StoryPage>
      <StorySection title="Věta, kterou Bára právě říká">
        <Replay text={args.text} />
      </StorySection>
      <StorySection title="Starší věta v rozhovoru">
        <AssistantSentence assistantName="Bára" text={args.text} />
      </StorySection>
    </StoryPage>
  ),
};
