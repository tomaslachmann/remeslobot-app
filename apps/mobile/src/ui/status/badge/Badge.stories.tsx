import type { Meta, StoryObj } from '@storybook/react-native';
import { StorySection } from '../../stories/StorySection';
import { Badge } from './Badge';
import { badgeKinds, type BadgeKindName } from './badgeKinds';

const kindNames = Object.keys(badgeKinds) as BadgeKindName[];

const meta = {
  title: 'Stavy/Odznak',
  component: Badge,
  args: { kind: 'paid' },
  argTypes: { kind: { control: 'select', options: kindNames } },
} satisfies Meta<typeof Badge>;

export default meta;

type Story = StoryObj<typeof meta>;

/** Jako v návrhu „Stavy a odznaky“: Zaplaceno, Čeká na tebe, Po splatnosti, Koncept, AI. */
export const All: Story = {
  name: 'Odznaky',
  render: () => (
    <StorySection title="Odznaky">
      {kindNames.map((kind) => (
        <Badge key={kind} kind={kind} />
      ))}
    </StorySection>
  ),
};

export const Playground: Story = { name: 'Jeden odznak' };
