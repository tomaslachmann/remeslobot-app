import type { Meta, StoryObj } from '@storybook/react-native';
import { exportTexts } from '@/drawer/export/exportTexts';
import { InfoStrip } from '@/ui/status/strip/InfoStrip';
import { StorySection } from '@/ui/stories/StorySection';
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

export const States: Story = {
  name: 'Stavy exportu',
  render: () => (
    <StorySection title="Připravuje se · hotovo · selhalo · vypršelo · bez sítě" layout="column">
      <ExportAllCard onDownload={noop} status={exportTexts.preparing} busy />
      <ExportAllCard onDownload={noop} status={exportTexts.ready} />
      <ExportAllCard onDownload={noop} status={exportTexts.failed} action={exportTexts.prepareAgain} />
      <ExportAllCard onDownload={noop} status={exportTexts.expired} action={exportTexts.prepareAgain} />
      <ExportAllCard onDownload={noop} disabled />
      <InfoStrip kind="warning" message={exportTexts.offline} />
    </StorySection>
  ),
};
