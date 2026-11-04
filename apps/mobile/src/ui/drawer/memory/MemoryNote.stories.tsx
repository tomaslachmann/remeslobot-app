import type { Meta, StoryObj } from '@storybook/react-native';
import { StorySection } from '../../stories/StorySection';
import { MemoryNote } from './MemoryNote';

const meta = {
  title: 'Šuplík/Paměť',
  component: MemoryNote,
  args: { text: 'Zvonit dvakrát, mají psa.', origin: 'řekl jsi 12. 3. 2024' },
} satisfies Meta<typeof MemoryNote>;

export default meta;

type Story = StoryObj<typeof meta>;

/** Jako v návrhu „Co si pamatuju“: věta a pod ní původ, bez ikon a rámečku. */
export const Design: Story = {
  name: 'Jako v návrhu',
  render: (args) => (
    <StorySection title="Paměť" layout="column">
      <MemoryNote {...args} />
      <MemoryNote text="Tyká si s tebou." origin="z místnosti 29. 10." />
    </StorySection>
  ),
};
