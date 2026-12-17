import type { Meta, StoryObj } from '@storybook/react-native';
import { StorySection } from '@/ui/stories/StorySection';
import { InfoStrip } from './InfoStrip';
import { stripKinds, type StripKindName } from './stripKinds';

const meta = {
  title: 'Stavy/Proužek s informací',
  component: InfoStrip,
  args: { kind: 'offline', message: 'Nejsi online. Ukazuju poslední stav.' },
  argTypes: { kind: { control: 'select', options: Object.keys(stripKinds) as StripKindName[] } },
} satisfies Meta<typeof InfoStrip>;

export default meta;

type Story = StoryObj<typeof meta>;

/** Jako v návrhu, ve znění z repa (ADR 0043, epik #421). */
export const Both: Story = {
  name: 'Proužky',
  render: () => (
    <StorySection title="Proužek s informací" layout="column">
      <InfoStrip kind="offline" message="Nejsi online. Ukazuju poslední stav." />
      <InfoStrip kind="warning" message="Tomuhle člověku není kudy napsat, nemám na něj kontakt." />
      <InfoStrip kind="info" message="Horáková vidí tvoje i Bářiny zprávy." />
      <InfoStrip kind="absence" message="Jsi pryč do pátku 6. listopadu." action={{ label: 'Ukončit', onPress: () => undefined }} />
      <InfoStrip kind="absence" message="Jsi pryč do pátku 6. listopadu." action={{ label: 'Ukončit', disabled: true, onPress: () => undefined }} />
    </StorySection>
  ),
};

export const Playground: Story = { name: 'Jeden proužek' };
