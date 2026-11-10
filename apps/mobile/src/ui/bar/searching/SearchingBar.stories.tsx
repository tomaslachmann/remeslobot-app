import type { Meta, StoryObj } from '@storybook/react-native';
import { StoryPage, StorySection } from '@/ui/stories/StorySection';
import { SearchingBar } from './SearchingBar';

const meta = {
  title: 'Lišta/Bára hledá',
  component: SearchingBar,
  args: { status: 'Hledám v Dokladech…' },
} satisfies Meta<typeof SearchingBar>;

export default meta;

type Story = StoryObj<typeof meta>;

/** Návrh 12a „Bára hledá“: nejdřív věta s přihrádkou, pak to, co Bára o hledání řekne sama. Křížek dodá #924. */
export const Hleda: Story = {
  name: 'Bára hledá',
  render: () => (
    <StoryPage>
      <StorySection title="Hledá v přihrádce" layout="column">
        <SearchingBar status="Hledám v Dokladech…" />
      </StorySection>
      <StorySection title="Věta Báry během hledání" layout="column">
        <SearchingBar status="Dívám se na faktury pana Nováka z loňska a letoška, ať ti řeknu, kolik ještě dluží." />
      </StorySection>
    </StoryPage>
  ),
};

/** Jedna lišta; větu jde přepsat v ovládání. */
export const Playground: Story = { name: 'Jedna lišta' };
