import type { Meta, StoryObj } from '@storybook/react-native';
import { StorySection } from '../../stories/StorySection';
import { Progress } from './Progress';
import { progressKinds, type ProgressKindName } from './progressKinds';

const meta = {
  title: 'Stavy/Průběh',
  component: Progress,
  args: { kind: 'line', done: 45, total: 100, label: 'Průběh' },
  argTypes: { kind: { control: 'select', options: Object.keys(progressKinds) as ProgressKindName[] } },
} satisfies Meta<typeof Progress>;

export default meta;

type Story = StoryObj<typeof meta>;

/** Jako v návrhu: tenký průběh na 45 % a dělený 43 400 z 58 530. */
export const Design: Story = {
  name: 'Jako v návrhu',
  render: () => (
    <StorySection title="Průběh" layout="column">
      <Progress kind="line" done={45} total={100} label="Hotovo" />
      <Progress kind="split" done={43400} total={43400 + 15130} label="Zaplaceno" />
    </StorySection>
  ),
};

/** Krajní hodnoty: nic, polovina, všechno. */
export const Edges: Story = {
  name: 'Krajní hodnoty',
  render: () => (
    <StorySection title="0 · 50 · 100 %" layout="column">
      {[0, 50, 100].flatMap((done) =>
        (Object.keys(progressKinds) as ProgressKindName[]).map((kind) => <Progress key={`${kind}-${done}`} kind={kind} done={done} total={100} label="Hotovo" />),
      )}
    </StorySection>
  ),
};

export const Playground: Story = { name: 'Jeden průběh' };
