import type { Meta, StoryObj } from '@storybook/react-native';
import { StoryPage, StorySection } from '@/ui/stories/StorySection';
import { IconButton } from './IconButton';
import { iconButtonKinds, type IconButtonKindName } from './iconButtonKinds';

const meta = { title: 'Ovládání/Ikonové tlačítko', component: IconButton, args: { kind: 'microphone', onPress: () => undefined } } satisfies Meta<
  typeof IconButton
>;

export default meta;

type Story = StoryObj<typeof meta>;

const kinds = Object.keys(iconButtonKinds) as IconButtonKindName[];
const noop = () => undefined;

/** Mikrofon 52, nahrávání 52 (Žár se čtvercem), zpět 44 a zavřít 44; pod tím stisk a vypnuté. */
export const Kinds: Story = {
  name: 'Druhy',
  render: () => (
    <StoryPage>
      <StorySection title="Ikonová · mikrofon 52, nahrávání 52, zpět 44, zavřít 44">
        {kinds.map((kind) => (
          <IconButton key={kind} kind={kind} onPress={noop} />
        ))}
      </StorySection>
      <StorySection title="Stisk">
        {kinds.map((kind) => (
          <IconButton key={kind} kind={kind} testOnly_pressed onPress={noop} />
        ))}
      </StorySection>
      <StorySection title="Vypnuté">
        {kinds.map((kind) => (
          <IconButton key={kind} kind={kind} disabled onPress={noop} />
        ))}
      </StorySection>
    </StoryPage>
  ),
};
