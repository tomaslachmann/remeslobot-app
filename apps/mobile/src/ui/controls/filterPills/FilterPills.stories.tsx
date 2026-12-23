import type { Meta, StoryObj } from '@storybook/react-native';
import { useState } from 'react';
import { StoryPage, StorySection } from '@/ui/stories/StorySection';
import { FilterPills } from './FilterPills';

const jobs = [
  { value: 'all', label: 'Všechno' },
  { value: 'floor', label: 'Podlaha 2026' },
  { value: 'bathroom', label: 'Koupelna 2024' },
] as const;

const meta = {
  title: 'Ovládání/Filtr',
  component: FilterPills,
  args: { label: 'Zúžit historii na zakázku', options: jobs, value: 'all', onChange: () => undefined },
} satisfies Meta<typeof FilterPills>;

export default meta;

type Story = StoryObj<typeof meta>;

/** Filtr zakázek v místnosti (17a), zúžený (17b) a řada, která se nevejde a posouvá se. */
export const AllStates: Story = { name: 'Stavy', render: () => <States /> };

function States() {
  const [job, setJob] = useState<string>('all');

  return (
    <StoryPage>
      <StorySection title="Místnost · všechno" layout="column">
        <FilterPills label="Zúžit historii na zakázku" options={jobs} value="all" onChange={() => undefined} />
      </StorySection>
      <StorySection title="Zúženo na Podlaha 2026" layout="column">
        <FilterPills label="Zúžit historii na zakázku" options={jobs} value="floor" onChange={() => undefined} />
      </StorySection>
      <StorySection title="Ťukni a přepni · dlouhá řada" layout="column">
        <FilterPills
          label="Zúžit historii na zakázku"
          options={[...jobs, { value: 'roof', label: 'Střecha garáže 2023' }, { value: 'fence', label: 'Plot 2022' }]}
          value={job}
          onChange={setJob}
        />
      </StorySection>
    </StoryPage>
  );
}
