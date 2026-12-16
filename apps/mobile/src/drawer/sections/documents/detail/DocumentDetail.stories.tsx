import type { Meta, StoryObj } from '@storybook/react-native';
import { networkFailure } from '@/api/rejection';
import { DocumentPdfAction } from '@/documents/pdf/DocumentPdfAction';
import { SharePortalLinkAction } from '@/documents/share/SharePortalLinkAction';
import { drawerTexts } from '../../../drawerTexts';
import { DocumentDetailView } from './DocumentDetailScreen';
import type { DocumentStory, DocumentStoryState } from './useDocumentStory';

/**
 * Detail vystaveného dokladu (#292, návrh 34e) nad daty v paměti, bez serveru a navigace: pečeť, příběh
 * dokladu a akce PDF a Sdílet ve stavech klid a selhání sdílení; příběh načítaný, prázdný a nenačtený.
 * Plátce a neplátce DPH detail nerozlišuje: nic z dokladu nepočítá (TODO(#2066): hlavička ze serveru). Pečeť je až po načtení příběhu.
 */
const noop = () => undefined;

const story: DocumentStory = {
  steps: [
    { kind: 'issued', at: '2026-10-29T15:07:00+01:00', channel: null, document_id: null },
    { kind: 'pdf_ready', at: '2026-10-29T15:07:00+01:00', channel: null, document_id: null },
    { kind: 'sent', at: '2026-10-29T15:12:00+01:00', channel: 'email', document_id: null },
    { kind: 'opened', at: '2026-10-31T17:05:00+01:00', channel: null, document_id: null },
    { kind: 'payment_recorded', at: '2026-11-02T09:12:00+01:00', channel: null, document_id: null },
  ],
};

const settled = { loading: false, failure: null, retry: noop } satisfies Partial<DocumentStoryState>;

const actions = (failure: string | null = null) => (
  <>
    <DocumentPdfAction onOpen={noop} busy={false} notice={null} />
    <SharePortalLinkAction onShare={noop} busy={false} failure={failure} />
  </>
);

const meta = {
  title: 'Obrazovky/Šuplík · detail dokladu',
  component: DocumentDetailView,
  parameters: { layout: 'fullscreen' },
  args: {
    title: drawerTexts.documents.detail.fallbackTitle,
    year: 2026,
    back: { label: drawerTexts.documents.detail.back, title: 'Doklady', onPress: noop },
    story: { ...settled, data: story },
    actions: actions(),
  },
} satisfies Meta<typeof DocumentDetailView>;

export default meta;

type Story = StoryObj<typeof meta>;

export const Issued: Story = { name: 'S příběhem' };
export const Loading: Story = { name: 'Načítání příběhu', args: { story: { ...settled, loading: true, data: null } } };
/** Neexistující nebo cizí doklad: server řekne 404, pečeť se neukáže (TODO(#2066): hlavička z čtení dokladu). */
export const Missing: Story = { name: 'Doklad neexistuje', args: { story: { ...settled, failure: 'Tohle jsem nenašla.', data: null } } };
export const NotLoaded: Story = { name: 'Příběh se nenačetl', args: { story: { ...settled, failure: networkFailure.message, data: null } } };
export const EmptyStory: Story = { name: 'Příběh bez kroků', args: { story: { ...settled, data: { steps: [] } } } };
export const ShareFailed: Story = { name: 'Sdílení selhalo', args: { actions: actions('Odkaz se nepodařilo nabídnout ke sdílení. Zkus to znovu.') } };
