import type { Meta, StoryObj } from '@storybook/react-native';
import { useState } from 'react';
import { StoryPage, StorySection } from '@/ui/stories/StorySection';
import { Checkbox } from './Checkbox';

const meta = {
  title: 'Ovládání/Zaškrtávátko',
  component: Checkbox,
  args: { label: 'Souhlasím s podmínkami služby', checked: false, onToggle: () => undefined },
} satisfies Meta<typeof Checkbox>;

export default meta;

type Story = StoryObj<typeof meta>;

/** Zaškrtnuté, nezaškrtnuté a vypnuté; spodní jde přepnout ťuknutím. */
export const AllStates: Story = { name: 'Stavy', render: () => <States /> };

function States() {
  const [checked, setChecked] = useState(false);
  const noop = () => undefined;

  return (
    <StoryPage>
      <StorySection title="Zaškrtávátko · zaškrtnuté / nezaškrtnuté / vypnuté" layout="column">
        <Checkbox label="Souhlasím s podmínkami služby" checked onToggle={noop} />
        <Checkbox label="Souhlasím se zpracováním údajů" checked={false} onToggle={noop} />
        <Checkbox label="Beru na vědomí" checked={false} disabled onToggle={noop} />
      </StorySection>
      <StorySection title="Ťukni a přepni" layout="column">
        <Checkbox label="Souhlasím s podmínkami služby" checked={checked} onToggle={() => setChecked(!checked)} />
      </StorySection>
    </StoryPage>
  );
}
