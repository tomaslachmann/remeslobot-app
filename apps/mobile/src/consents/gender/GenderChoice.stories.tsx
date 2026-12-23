import type { Meta, StoryObj } from '@storybook/react-native';
import { useState } from 'react';
import { StoryPage, StorySection } from '@/ui/stories/StorySection';
import type { RegistrationGender } from '../RegistrationTexts';
import { GenderChoice } from './GenderChoice';

const meta = {
  title: 'Přihlášení/Rod v registraci',
  component: GenderChoice,
  args: { value: null, onChange: () => undefined },
} satisfies Meta<typeof GenderChoice>;

export default meta;

type Story = StoryObj<typeof meta>;

/** Povinná volba „Pan / Paní“ na obrazovce registrace: nevybraná, vybraná a přepínatelná ťuknutím. */
export const AllStates: Story = { name: 'Stavy', render: () => <States /> };

function States() {
  const [gender, setGender] = useState<RegistrationGender | null>(null);

  return (
    <StoryPage>
      <StorySection title="Na začátku nic vybráno" layout="column">
        <GenderChoice value={null} onChange={() => undefined} />
      </StorySection>
      <StorySection title="Vybráno Paní" layout="column">
        <GenderChoice value="female" onChange={() => undefined} />
      </StorySection>
      <StorySection title="Ťukni a vyber" layout="column">
        <GenderChoice value={gender} onChange={setGender} />
      </StorySection>
    </StoryPage>
  );
}
