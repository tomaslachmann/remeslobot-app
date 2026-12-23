import type { Meta, StoryObj } from '@storybook/react-native';
import { useState } from 'react';
import { StoryPage, StorySection } from '@/ui/stories/StorySection';
import { Chip } from './Chip';

const meta = {
  title: 'Ovládání/Čip',
  component: Chip,
  args: { label: 'Faktury a nabídky', selected: false, onToggle: () => undefined },
} satisfies Meta<typeof Chip>;

export default meta;

type Story = StoryObj<typeof meta>;

/** Zapnutý a vypnutý jako v návrhu, vypnutý prvek a skupina, která jde přepínat ťuknutím. */
export const AllStates: Story = { name: 'Stavy', render: () => <States /> };

function States() {
  const [chosen, setChosen] = useState<ReadonlySet<string>>(new Set(['Faktury a nabídky']));
  const toggle = (label: string) => {
    const next = new Set(chosen);
    if (!next.delete(label)) next.add(label);
    setChosen(next);
  };

  return (
    <StoryPage>
      <StorySection title="Čip · zapnutý / vypnutý">
        <Chip label="Faktury a nabídky" selected onToggle={() => undefined} />
        <Chip label="Bere za mě telefon" icon="phoneIncoming" selected={false} onToggle={() => undefined} />
      </StorySection>
      <StorySection title="Vypnutý prvek">
        <Chip label="Faktury a nabídky" selected disabled onToggle={() => undefined} />
        <Chip label="Bere za mě telefon" icon="phoneIncoming" selected={false} disabled onToggle={() => undefined} />
      </StorySection>
      <StorySection title="Ťukni a přepni">
        {[
          { label: 'Faktury a nabídky', icon: undefined },
          { label: 'Bere za mě telefon', icon: 'phoneIncoming' as const },
          { label: 'Upomínky', icon: undefined },
        ].map(({ label, icon }) => (
          <Chip key={label} label={label} icon={icon} selected={chosen.has(label)} onToggle={() => toggle(label)} />
        ))}
      </StorySection>
    </StoryPage>
  );
}
