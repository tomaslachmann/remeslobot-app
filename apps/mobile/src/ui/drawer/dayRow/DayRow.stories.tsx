import type { Meta, StoryObj } from '@storybook/react-native';
import { StorySection } from '@/ui/stories/StorySection';
import { RowGroup } from '@/ui/drawer/rowGroup/RowGroup';
import { DayRow } from './DayRow';

const noop = () => undefined;

const today = {
  when: 'today',
  dayName: 'ČT',
  dayNumber: '29',
  spokenDate: 'čtvrtek 29. října',
  title: 'Dnes · 11 věcí',
  summary: 'Svoboda hotovo, nabídka odeslaná',
  onPress: noop,
} as const;

const meta = { title: 'Šuplík/Řádek dne', component: DayRow, args: today } satisfies Meta<typeof DayRow>;

export default meta;

type Story = StoryObj<typeof meta>;

/** Jako v návrhu „Řádek dne“: dnešek tmavý, středa šedá. */
export const Design: Story = {
  name: 'Jako v návrhu',
  render: () => (
    <StorySection title="Řádek dne" layout="column">
      <RowGroup>
        <DayRow {...today} />
        <DayRow when="earlier" dayName="ST" dayNumber="28" spokenDate="středa 28. října" title="Středa · 9 věcí" summary="Malý zaplatil, Novákovi upomínka" onPress={noop} />
      </RowGroup>
    </StorySection>
  ),
};

export const Playground: Story = { name: 'Jeden den' };

/** Řádek, který zatím nemá kam vést: bez šipky, jen se čte. */
export const Readable: Story = { name: 'Jen ke čtení', args: { onPress: undefined } };
