import type { Meta, StoryObj } from '@storybook/react-native';
import { useState } from 'react';
import { StoryPage, StorySection } from '@/ui/stories/StorySection';
import { Segment } from './Segment';

const modes = [
  { value: 'voice', label: 'Hlasem' },
  { value: 'text', label: 'Textem' },
] as const;

const meta = {
  title: 'Ovládání/Segment',
  component: Segment,
  args: { label: 'Jak chceš mluvit s Bárou', options: modes, value: 'voice', onChange: () => undefined },
} satisfies Meta<typeof Segment>;

export default meta;

type Story = StoryObj<typeof meta>;

/** „Hlasem / Textem“ jako v návrhu, tři volby a segment, který jde přepnout ťuknutím. */
export const AllStates: Story = { name: 'Stavy', render: () => <States /> };

function States() {
  const [mode, setMode] = useState<(typeof modes)[number]['value']>('voice');
  const [when, setWhen] = useState<'today' | 'week' | 'month'>('week');

  return (
    <StoryPage>
      <StorySection title="Segment · vybráno Hlasem" layout="column">
        <Segment label="Jak chceš mluvit s Bárou" options={modes} value="voice" onChange={() => undefined} />
      </StorySection>
      <StorySection title="Ťukni a přepni" layout="column">
        <Segment label="Jak chceš mluvit s Bárou" options={modes} value={mode} onChange={setMode} />
      </StorySection>
      <StorySection title="Tři volby" layout="column">
        <Segment
          label="Za jak dlouho"
          options={[
            { value: 'today', label: 'Dnes' },
            { value: 'week', label: 'Týden' },
            { value: 'month', label: 'Měsíc' },
          ]}
          value={when}
          onChange={setWhen}
        />
      </StorySection>
    </StoryPage>
  );
}
