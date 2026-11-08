import type { Meta, StoryObj } from '@storybook/react-native';
import { StorySection } from '@/ui/stories/StorySection';
import { PinnedCard } from './PinnedCard';

const noop = () => undefined;

const meta = {
  title: 'Rozhovor/Připnutá karta',
  component: PinnedCard,
  args: { message: 'Mám na tebe otázku.', hint: 'Sjede ke kartě v rozhovoru.', onPress: noop },
} satisfies Meta<typeof PinnedCard>;

export default meta;

type Story = StoryObj<typeof meta>;

/** Návrh zatím není (#652): jedna karta a víc karet najednou. */
export const Both: Story = {
  name: 'Připnutá karta',
  render: () => (
    <StorySection title="Připnutá karta · jedna / víc čekajících" layout="column">
      <PinnedCard message="Mám na tebe otázku." hint="Sjede ke kartě v rozhovoru." onPress={noop} />
      <PinnedCard message="Potřebuju od tebe schválení. Celkem na tebe čeká 3." hint="Sjede ke kartě v rozhovoru." onPress={noop} />
    </StorySection>
  ),
};

export const Playground: Story = { name: 'Jedna karta' };
