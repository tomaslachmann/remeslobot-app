import type { Meta, StoryObj } from '@storybook/react-native';
import { StorySection } from '../../stories/StorySection';
import { ExportAllCard } from './ExportAllCard';

const noop = () => undefined;

const meta = { title: 'Šuplík/Odnes si všechno', component: ExportAllCard, args: { onDownload: noop } } satisfies Meta<typeof ExportAllCard>;

export default meta;

type Story = StoryObj<typeof meta>;

/** Jako v návrhu „Odnes si všechno“ a při přípravě exportu („pracuju“). */
export const Design: Story = {
  name: 'Jako v návrhu',
  render: () => (
    <StorySection title="Odnes si všechno · klid / pracuju" layout="column">
      <ExportAllCard onDownload={noop} />
      <ExportAllCard onDownload={noop} busy />
    </StorySection>
  ),
};
