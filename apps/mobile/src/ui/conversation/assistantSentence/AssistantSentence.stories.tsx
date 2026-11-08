import type { Meta, StoryObj } from '@storybook/react-native';
import { useState } from 'react';
import { StoryPage, StorySection } from '@/ui/stories/StorySection';
import { Button } from '@/ui/controls/button/Button';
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

const markdown = `Tenhle týden máš **dvě** obhlídky:

- **Pátek 6. 11., 10:00–11:00**: obhlídka u Jany Novákové
* **Sobota 7. 11.**: pan Dvořák, koupelna

Než vyrazíš:

1. Vezmi **metr**
2. Zavolej Janě

Neznámé značky zůstanou textem: \`kód\`, *kurzíva*, # nadpis.`;

/** Tučné a seznamy z Markdownu Báry: po slovech i v hotové zprávě. Hvězdičky nejsou vidět. */
export const Markup: Story = {
  name: 'Tučné a seznamy',
  args: { text: markdown },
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
