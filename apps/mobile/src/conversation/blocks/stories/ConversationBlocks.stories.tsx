import type { Meta, StoryObj } from '@storybook/react-native';
import { StoryPage, StorySection } from '@/ui/stories/StorySection';
import { BlockView } from '@/conversation/blocks/conversationBlocks';
import { blockSamples, sampleToday } from './blockSamples';

const meta = { title: 'Rozhovor/Bloky kalendáře a návštěv', component: BlockView, args: { block: blockSamples.day, today: sampleToday } } satisfies Meta<typeof BlockView>;

export default meta;

type Story = StoryObj<typeof meta>;

/**
 * Bloky z návrhu 7f pod sebou, jak je Bára podá v rozhovoru (#531). TODO(#602): barvy lidí
 * návrh má, blok je zatím nemá: server neposílá ID zákazníka (barva člověka je z jeho ID).
 */
export const Design: Story = {
  name: 'Jako v návrhu 7f',
  render: () => (
    <StoryPage>
      <StorySection title="„Co mám zítra?“ · den" layout="column">
        <BlockView block={blockSamples.day} today={sampleToday} />
      </StorySection>
      <StorySection title="„Co mám tenhle týden?“ · týden" layout="column">
        <BlockView block={blockSamples.week} today={sampleToday} />
      </StorySection>
      <StorySection title="„Kdy mám volno?“ · volná okna" layout="column">
        <BlockView block={blockSamples.freeTime} today={sampleToday} />
      </StorySection>
      <StorySection title="„Jak vypadá listopad?“ · měsíc" layout="column">
        <BlockView block={blockSamples.month} today={sampleToday} />
      </StorySection>
      <StorySection title="„Kdy jsem byl u Malého?“ · historie" layout="column">
        <BlockView block={blockSamples.visits} today={sampleToday} />
      </StorySection>
    </StoryPage>
  ),
};

/** Prázdné bloky: den, týden a měsíc bez termínů, žádné volné okno, zákazník bez návštěv. */
export const Empty: Story = {
  name: 'Prázdné',
  render: () => (
    <StoryPage>
      <BlockView block={{ type: 'schedule_day', slots: { date: '2026-10-30', appointments: [] } }} today={sampleToday} />
      <BlockView block={{ type: 'schedule_week', slots: { from: '2026-11-02', to: '2026-11-08', appointments: [] } }} today={sampleToday} />
      <BlockView block={{ type: 'schedule_month', slots: { month: '2026-11', appointments: [] } }} today={sampleToday} />
      <BlockView block={{ type: 'free_time', slots: { from: '2026-11-02', to: '2026-11-08', windows: [], unknown: ['busy_time', 'absence'] } }} today={sampleToday} />
      <BlockView block={{ type: 'visits', slots: { customer: 'Eva Kučerová', visits: [] } }} today={sampleToday} />
    </StoryPage>
  ),
};

export const Playground: Story = { name: 'Jeden blok' };
