import type { Meta, StoryObj } from '@storybook/react-native';
import { useState } from 'react';
import { StoryPage, StorySection } from '@/ui/stories/StorySection';
import { Switch } from './Switch';

const meta = {
  title: 'Ovládání/Přepínač',
  component: Switch,
  args: { label: 'Bára bere za mě telefon', value: true, onToggle: () => undefined },
} satisfies Meta<typeof Switch>;

export default meta;

type Story = StoryObj<typeof meta>;

/** Zapnutý, vypnutý a vypnutý prvek; spodní jde přepnout ťuknutím na řádek i na přepínač. */
export const AllStates: Story = { name: 'Stavy', render: () => <States /> };

function States() {
  const [on, setOn] = useState(true);
  const noop = () => undefined;

  return (
    <StoryPage>
      <StorySection title="Přepínač · zapnutý / vypnutý / vypnutý prvek" layout="column">
        <Switch label="Bára bere za mě telefon" value onToggle={noop} />
        <Switch label="Upomínky posílá sama" value={false} onToggle={noop} />
        <Switch label="Mluví s cizími čísly" value={false} disabled onToggle={noop} />
      </StorySection>
      <StorySection title="Ťukni a přepni" layout="column">
        <Switch label="Bára bere za mě telefon" value={on} onToggle={() => setOn(!on)} />
      </StorySection>
    </StoryPage>
  );
}
