import type { Meta, StoryObj } from '@storybook/react-native';
import { useState } from 'react';
import { StoryPage, StorySection } from '@/ui/stories/StorySection';
import { CodeInput } from './CodeInput';

const meta = {
  title: 'Ovládání/Kód z SMS',
  component: CodeInput,
  args: { label: 'Kód z SMS', value: '482', length: 6, onChange: () => undefined },
} satisfies Meta<typeof CodeInput>;

export default meta;

type Story = StoryObj<typeof meta>;

/** Rozepsaný kód s aktivním políčkem jako v návrhu, prázdný a celý kód. */
export const AllStates: Story = { name: 'Stavy', render: () => <States /> };

function States() {
  const [code, setCode] = useState('482');
  const noop = () => undefined;

  return (
    <StoryPage>
      <StorySection title="Kód z SMS · rozepsaný (aktivní políčko)" layout="column">
        <CodeInput label="Kód z SMS" value={code} onChange={setCode} length={6} autoFocus />
      </StorySection>
      <StorySection title="Prázdný" layout="column">
        <CodeInput label="Kód z SMS" value="" onChange={noop} length={6} />
      </StorySection>
      <StorySection title="Celý" layout="column">
        <CodeInput label="Kód z SMS" value="482913" onChange={noop} length={6} />
      </StorySection>
    </StoryPage>
  );
}
