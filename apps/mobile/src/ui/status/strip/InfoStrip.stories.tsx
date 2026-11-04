import type { Meta, StoryObj } from '@storybook/react-native';
import { StorySection } from '../../stories/StorySection';
import { InfoStrip } from './InfoStrip';
import { stripKinds, type StripKindName } from './stripKinds';

const meta = {
  title: 'Stavy/Proužek s informací',
  component: InfoStrip,
  args: { kind: 'warning', message: 'Nejsi online. Ukazuju poslední stav.' },
  argTypes: { kind: { control: 'select', options: Object.keys(stripKinds) as StripKindName[] } },
} satisfies Meta<typeof InfoStrip>;

export default meta;

type Story = StoryObj<typeof meta>;

/** Jako v návrhu, ve znění z repa (ADR 0043, epik #421). */
export const Both: Story = {
  name: 'Proužky',
  render: () => (
    <StorySection title="Proužek s informací" layout="column">
      <InfoStrip kind="warning" message="Nejsi online. Ukazuju poslední stav." />
      <InfoStrip kind="info" message="Horáková vidí tvoje i Bářiny zprávy." />
    </StorySection>
  ),
};

export const Playground: Story = { name: 'Jeden proužek' };
