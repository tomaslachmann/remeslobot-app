import type { Meta, StoryObj } from '@storybook/react-native';
import { StorySection } from '../../stories/StorySection';
import { EmptyState } from './EmptyState';

const meta = {
  title: 'Šuplík/Prázdný stav',
  component: EmptyState,
  args: { title: 'Ceník je zatím prázdný', message: 'Řekni mi cenu, až ji budeš potřebovat, nebo mi vyfoť starou fakturu.' },
} satisfies Meta<typeof EmptyState>;

export default meta;

type Story = StoryObj<typeof meta>;

/** Jako v návrhu „Prázdný stav“: Bára řekne, jak se část naplní, bez ilustrace. */
export const Design: Story = {
  name: 'Jako v návrhu',
  render: (args) => (
    <StorySection title="Prázdný stav" layout="column">
      <EmptyState {...args} />
    </StorySection>
  ),
};
