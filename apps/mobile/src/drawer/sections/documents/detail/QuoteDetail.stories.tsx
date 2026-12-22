import type { Meta, StoryObj } from '@storybook/react-native';
import { networkFailure } from '@/api/rejection';
import { DocumentPdfAction } from '@/documents/pdf/DocumentPdfAction';
import { SharePortalLinkAction } from '@/documents/share/SharePortalLinkAction';
import { drawerTexts } from '../../../drawerTexts';
import { QuoteDetailView } from './QuoteDetailScreen';
import type { RevisionPdfProps } from './QuoteRevisions';
import type { Quote, QuoteState } from './useQuote';

/**
 * Detail nabídky (#292, návrh 34e) nad daty v paměti, bez serveru a navigace: odeslaná nabídka s dvěma verzemi a příběhem,
 * propadlá, přijatá, odmítnutá zákazníkem, koncept s neodeslanou úpravou, načítání a nenačtená nabídka.
 */
const noop = () => undefined;

const quote: Quote = {
  address: 'quotes/1',
  state: 'sent',
  lapsed: false,
  job: 'jobs/1',
  job_title: 'Pokládka vinylu',
  customer: 'people/1',
  customer_name: 'Dvořák',
  revision_no: 2,
  sent_at: '2026-11-03T10:00:00+01:00',
  has_unsent_changes: false,
  accepted_at: null,
  decline_customer_words: null,
  valid_until: '2026-12-03',
  revisions: [
    { revision_no: 1, sent_at: '2026-10-29T09:00:00+01:00', accepted: false, payable_hellers: 2200000, currency: 'CZK', pdf_revision_id: 'revision-1' },
    { revision_no: 2, sent_at: '2026-11-03T10:00:00+01:00', accepted: false, payable_hellers: 2420000, currency: 'CZK', pdf_revision_id: 'revision-2' },
  ],
  story: [
    { kind: 'created', at: '2026-10-29T08:30:00+01:00', revision_no: 1, by: 'tradesman' },
    { kind: 'sent', at: '2026-10-29T09:00:00+01:00', revision_no: 1, by: 'tradesman' },
    { kind: 'edited', at: '2026-11-02T14:00:00+01:00', revision_no: 2, by: 'tradesman' },
    { kind: 'sent', at: '2026-11-03T10:00:00+01:00', revision_no: 2, by: 'tradesman' },
  ],
};

const settled = { loading: false, failure: null, retry: noop } satisfies Partial<QuoteState>;
const read = (data: Quote): QuoteState => ({ ...settled, data });

function Actions() {
  return <SharePortalLinkAction onShare={noop} busy={false} disabled={false} failure={null} />;
}

function Pdf({ title }: RevisionPdfProps) {
  return <DocumentPdfAction title={title} titleHidden busy={false} notice={null} onOpen={noop} />;
}

const meta = {
  title: 'Obrazovky/Šuplík · detail nabídky',
  component: QuoteDetailView,
  parameters: { layout: 'fullscreen' },
  args: { quote: read(quote), year: 2026, back: { label: drawerTexts.documents.quote.back, title: 'Doklady', onPress: noop }, Actions, Pdf },
} satisfies Meta<typeof QuoteDetailView>;

export default meta;

type Story = StoryObj<typeof meta>;

export const Sent: Story = { name: 'Odeslaná, dvě verze' };
export const Lapsed: Story = { name: 'Platnost skončila', args: { quote: read({ ...quote, lapsed: true }) } };
export const Accepted: Story = {
  name: 'Přijatá',
  args: {
    quote: read({
      ...quote,
      state: 'accepted',
      accepted_at: '2026-11-05T10:00:00+01:00',
      revisions: quote.revisions.map((revision) => ({ ...revision, accepted: revision.revision_no === 2 })),
      story: [...quote.story, { kind: 'accepted', at: '2026-11-05T10:00:00+01:00', revision_no: 2, by: 'customer' }],
    }),
  },
};
export const Declined: Story = {
  name: 'Odmítnutá zákazníkem',
  args: { quote: read({ ...quote, state: 'declined', decline_customer_words: 'Je to moc drahé', story: [...quote.story, { kind: 'declined', at: '2026-11-05T09:00:00+01:00', revision_no: 2, by: 'customer' }] }) },
};
export const Draft: Story = { name: 'Koncept s neodeslanou úpravou', args: { quote: read({ ...quote, state: 'draft', has_unsent_changes: true, sent_at: null, revisions: [{ revision_no: 1, sent_at: null, accepted: false, payable_hellers: 2200000, currency: 'CZK', pdf_revision_id: null }], revision_no: 1, story: quote.story.slice(0, 1) }) } };
export const Loading: Story = { name: 'Načítání', args: { quote: { ...settled, loading: true, data: null } } };
export const Missing: Story = { name: 'Nabídka neexistuje', args: { quote: { ...settled, failure: 'Tohle jsem nenašla.', data: null } } };
export const NotLoaded: Story = { name: 'Nenačetla se', args: { quote: { ...settled, failure: networkFailure.message, data: null } } };
