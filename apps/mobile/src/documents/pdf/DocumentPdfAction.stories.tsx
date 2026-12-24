import type { Meta, StoryObj } from '@storybook/react-native';
import { StoryPage, StorySection } from '@/ui/stories/StorySection';
import { DocumentPdfAction } from './DocumentPdfAction';
import { paperWordFile } from './documentFile';
import { documentPdfTexts } from './documentPdfTexts';

/**
 * Otevření PDF dokladu (#1508) bez obrazovky a bez serveru: zatím ho nenese žádné místo v aplikaci,
 * použije ho Šuplík Doklady (#292). Klid, stahování, PDF se připravuje a chyba bez sítě.
 */
const noop = () => undefined;

const meta = {
  title: 'Doklady/Otevřít PDF',
  component: DocumentPdfAction,
  args: { onOpen: noop, busy: false, notice: null },
} satisfies Meta<typeof DocumentPdfAction>;

export default meta;

type Story = StoryObj<typeof meta>;

export const States: Story = {
  name: 'Stavy',
  render: () => (
    <StoryPage>
      <StorySection title="Klid">
        <DocumentPdfAction onOpen={noop} busy={false} notice={null} />
      </StorySection>
      <StorySection title="Stahuje">
        <DocumentPdfAction onOpen={noop} busy notice={null} />
      </StorySection>
      <StorySection title="PDF se připravuje (404)">
        <DocumentPdfAction onOpen={noop} busy={false} notice={{ kind: 'preparing', text: documentPdfTexts.preparing }} />
      </StorySection>
      <StorySection title="Word dokumentu, čeká se na něj">
        <DocumentPdfAction file={paperWordFile} onOpen={noop} busy waiting={paperWordFile.wait?.label ?? null} notice={null} />
      </StorySection>
      <StorySection title="Word dokumentu, nestihl se ani po čekání">
        <DocumentPdfAction file={paperWordFile} onOpen={noop} busy={false} notice={{ kind: 'preparing', text: paperWordFile.texts.preparing }} />
      </StorySection>
      <StorySection title="Bez sítě">
        <DocumentPdfAction onOpen={noop} busy={false} notice={{ kind: 'failed', text: documentPdfTexts.offline }} />
      </StorySection>
    </StoryPage>
  ),
};
