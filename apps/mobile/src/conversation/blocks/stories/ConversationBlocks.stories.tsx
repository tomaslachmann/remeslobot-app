import type { Meta, StoryObj } from '@storybook/react-native';
import { StoryPage, StorySection } from '@/ui/stories/StorySection';
import { BlockView } from '@/conversation/blocks/conversationBlocks';
import { blockSamples, sampleToday } from './blockSamples';

/** Ve Storybooku odkaz do přihrádky nikam nevede. */
const noop = () => undefined;

const meta = { title: 'Rozhovor/Bloky kalendáře a návštěv', component: BlockView, args: { block: blockSamples.day, today: sampleToday, openSection: noop } } satisfies Meta<typeof BlockView>;

export default meta;

type Story = StoryObj<typeof meta>;

/** Bloky z návrhu 7f pod sebou, jak je Bára podá v rozhovoru (#531, #602): lidé v barvě z jejich ID. */
export const Design: Story = {
  name: 'Jako v návrhu 7f',
  render: () => (
    <StoryPage>
      <StorySection title="„Co mám zítra?“ · den" layout="column">
        <BlockView block={blockSamples.day} today={sampleToday} openSection={noop} />
      </StorySection>
      <StorySection title="„Co mám tenhle týden?“ · týden" layout="column">
        <BlockView block={blockSamples.week} today={sampleToday} openSection={noop} />
      </StorySection>
      <StorySection title="„Kdy mám volno?“ · volná okna" layout="column">
        <BlockView block={blockSamples.freeTime} today={sampleToday} openSection={noop} />
      </StorySection>
      <StorySection title="„Jak vypadá listopad?“ · měsíc" layout="column">
        <BlockView block={blockSamples.month} today={sampleToday} openSection={noop} />
      </StorySection>
      <StorySection title="„Kdy jsem byl u Malého?“ · historie" layout="column">
        <BlockView block={blockSamples.visits} today={sampleToday} openSection={noop} />
      </StorySection>
      <StorySection title="Po konci týdne · co se Bára naučila" layout="column">
        <BlockView block={blockSamples.learnedWeek} today={sampleToday} openSection={noop} />
      </StorySection>
    </StoryPage>
  ),
};

/** Blok ze staršího serveru (bez lidí, míst a mezer) a termín bez zákazníka: vzhled jen podle stavu. */
export const WithoutPeople: Story = {
  name: 'Bez lidí',
  render: () => (
    <StoryPage>
      <BlockView block={blockSamples.dayWithoutPeople} today={sampleToday} openSection={noop} />
      <BlockView block={blockSamples.weekWithoutPeople} today={sampleToday} openSection={noop} />
    </StoryPage>
  ),
};

/** Prázdné bloky: den, týden a měsíc bez termínů, žádné volné okno, zákazník bez návštěv. */
export const Empty: Story = {
  name: 'Prázdné',
  render: () => (
    <StoryPage>
      <BlockView block={{ type: 'schedule_day', slots: { date: '2026-10-30', appointments: [] } }} today={sampleToday} openSection={noop} />
      <BlockView block={{ type: 'schedule_week', slots: { from: '2026-11-02', to: '2026-11-08', appointments: [] } }} today={sampleToday} openSection={noop} />
      <BlockView block={{ type: 'schedule_month', slots: { month: '2026-11', appointments: [] } }} today={sampleToday} openSection={noop} />
      <BlockView block={{ type: 'free_time', slots: { from: '2026-11-02', to: '2026-11-08', windows: [], unknown: ['busy_time', 'absence'] } }} today={sampleToday} openSection={noop} />
      <BlockView block={{ type: 'visits', slots: { customer: 'Eva Kučerová', visits: [] } }} today={sampleToday} openSection={noop} />
    </StoryPage>
  ),
};

export const Playground: Story = { name: 'Jeden blok' };
