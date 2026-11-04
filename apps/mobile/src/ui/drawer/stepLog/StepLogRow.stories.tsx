import type { Meta, StoryObj } from '@storybook/react-native';
import { StorySection } from '../../stories/StorySection';
import { RowGroup } from '../rowGroup/RowGroup';
import { StepLogRow } from './StepLogRow';

const noop = () => undefined;

const meta = {
  title: 'Šuplík/Řádek deníku',
  component: StepLogRow,
  args: { time: '14:40', icon: 'email', step: 'Odeslán e-mail Svobodovi', onOpen: noop, onUndo: noop },
} satisfies Meta<typeof StepLogRow>;

export default meta;

type Story = StoryObj<typeof meta>;

/** Jako v návrhu „Řádek deníku“: „Vrátit“ jen u e-mailu, který ještě nedošel k zákazníkovi. */
export const Design: Story = {
  name: 'Jako v návrhu',
  render: (args) => (
    <StorySection title="Řádek deníku" layout="column">
      <RowGroup>
        <StepLogRow time="15:12" icon="checks" step="Horáková přečetla nabídku" onOpen={noop} />
        <StepLogRow {...args} />
        <StepLogRow time="14:38" icon="receipt" step="Vystavena faktura 2026-042" onOpen={noop} />
      </RowGroup>
    </StorySection>
  ),
};
