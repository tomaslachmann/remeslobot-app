import type { Meta, StoryObj } from '@storybook/react-native';
import { StoryPage, StorySection } from '@/ui/stories/StorySection';
import { SearchingBar } from './SearchingBar';

const noop = () => undefined;

const meta = {
  title: 'Lišta/Bára hledá',
  component: SearchingBar,
  args: { status: 'Hledám v Dokladech…', onCancel: () => undefined },
} satisfies Meta<typeof SearchingBar>;

export default meta;

type Story = StoryObj<typeof meta>;

/** Návrh 12a „Bára hledá“: nejdřív věta s přihrádkou, pak to, co Bára o hledání řekne sama. Vpravo je křížek, který hledání zruší (52). */
export const Searching: Story = {
  name: 'Bára hledá',
  render: () => (
    <StoryPage>
      <StorySection title="Hledá v přihrádce" layout="column">
        <SearchingBar status="Hledám v Dokladech…" onCancel={noop} />
      </StorySection>
      <StorySection title="Věta Báry během hledání" layout="column">
        <SearchingBar status="Dívám se na faktury pana Nováka z loňska a letoška, ať ti řeknu, kolik ještě dluží." onCancel={noop} />
      </StorySection>
      <StorySection title="Zrušení je na cestě" layout="column">
        <SearchingBar status="Hledám v Dokladech…" onCancel={noop} cancelling />
      </StorySection>
      <StorySection title="Bez křížku (otázka je teprve na cestě)" layout="column">
        <SearchingBar status="Hledám v Dokladech…" />
      </StorySection>
    </StoryPage>
  ),
};

/** Jedna lišta; větu jde přepsat v ovládání. */
export const Playground: Story = { name: 'Jedna lišta' };
