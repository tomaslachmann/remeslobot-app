import type { Meta, StoryObj } from '@storybook/react-native';
import { StoryPage, StorySection } from '@/ui/stories/StorySection';
import { TextField } from './TextField';

const meta = {
  title: 'Ovládání/Pole',
  component: TextField,
  args: { label: 'E-mail', icon: 'email', placeholder: 'tvuj@email.cz' },
} satisfies Meta<typeof TextField>;

export default meta;

type Story = StoryObj<typeof meta>;

/**
 * Prázdné, aktivní (má fokus, kurzor je Žár), vyplněné s fajfkou a chyba s textem pod polem,
 * jako v návrhu „Pole“. Do každého jde psát.
 */
export const AllStates: Story = {
  name: 'Stavy',
  render: (args) => (
    <StoryPage>
      <StorySection title="Prázdné / aktivní / vyplněné / chyba" layout="column">
        <TextField {...args} keyboardType="email-address" autoCapitalize="none" />
        <TextField {...args} defaultValue="frantisek.ha" keyboardType="email-address" autoCapitalize="none" autoFocus />
        <TextField {...args} defaultValue="frantisek.hajek@seznam.cz" valid keyboardType="email-address" autoCapitalize="none" />
        <TextField
          {...args}
          defaultValue="frantisek.hajek@"
          error="Chybí doména, třeba @seznam.cz"
          keyboardType="email-address"
          autoCapitalize="none"
        />
      </StorySection>
      <StorySection title="Telefon bez ikony" layout="column">
        <TextField label="Telefon" placeholder="+420" keyboardType="phone-pad" />
      </StorySection>
    </StoryPage>
  ),
};
