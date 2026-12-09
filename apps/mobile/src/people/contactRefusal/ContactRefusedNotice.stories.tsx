import type { Meta, StoryObj } from '@storybook/react-native';
import { StoryPage, StorySection } from '@/ui/stories/StorySection';
import { ContactRefusedNotice } from './ContactRefusedNotice';

/**
 * Upozornění na zákaz kontaktu (#1038): jeden proužek pod hlavičkou místnosti a řádek na kartě
 * se zprávou, kterou řemeslník pošle svým jménem. Bez zákazu se neukáže nic. Dlouhé jméno se nezkracuje.
 */
const novak = { name: 'Karel Novák', short_name: 'Novák', identifier: null };

const meta = {
  title: 'Lidé/Zákaz kontaktu',
  component: ContactRefusedNotice,
  args: { person: { ...novak, contact_refused: true } },
} satisfies Meta<typeof ContactRefusedNotice>;

export default meta;

type Story = StoryObj<typeof meta>;

export const Refused: Story = { name: 'Se zákazem' };

export const Variants: Story = {
  name: 'Jména a bez zákazu',
  render: () => (
    <StoryPage>
      <StorySection title="Krátké jméno od modelu" layout="column">
        <ContactRefusedNotice person={{ ...novak, contact_refused: true }} />
      </StorySection>
      <StorySection title="Bez krátkého jména: celé jméno, nezkrácené" layout="column">
        <ContactRefusedNotice person={{ name: 'Marie Nováková-Procházková', short_name: null, identifier: null, contact_refused: true }} />
      </StorySection>
      <StorySection title="Bez jména i krátkého jména: ukáže se identifikátor" layout="column">
        <ContactRefusedNotice person={{ name: null, short_name: null, identifier: '+420 777 123 456', contact_refused: true }} />
      </StorySection>
      <StorySection title="Řemeslník psát nemůže: jen stav" layout="column">
        <ContactRefusedNotice person={{ ...novak, contact_refused: true }} sendable={false} />
      </StorySection>
      <StorySection title="Bez zákazu: nic" layout="column">
        <ContactRefusedNotice person={novak} />
      </StorySection>
    </StoryPage>
  ),
};
