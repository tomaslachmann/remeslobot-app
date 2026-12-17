import type { Meta, StoryObj } from '@storybook/react-native';
import { networkFailure } from '@/api/rejection';
import { DocumentPdfAction } from '@/documents/pdf/DocumentPdfAction';
import { SharePortalLinkAction } from '@/documents/share/SharePortalLinkAction';
import { drawerTexts } from '../../../drawerTexts';
import { DocumentDetailView } from './DocumentDetailScreen';
import type { DocumentStory, DocumentStoryState } from './useDocumentStory';
import type { Invoice, InvoiceState } from './useInvoice';

/**
 * Detail vystaveného dokladu (#292, návrh 34e) nad daty v paměti, bez serveru a navigace: pečeť, příběh
 * dokladu a akce PDF a Sdílet ve stavech klid a selhání sdílení; příběh načítaný, prázdný a nenačtený.
 * Plátce a neplátce DPH detail nerozlišuje: nic z dokladu nepočítá (vat_payer z čtení se v hlavičce nekreslí). Pečeť je až po načtení příběhu.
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

const invoice: Invoice = {
  address: 'invoices/1',
  number: '2026000042',
  buyer: 'Jan Svoboda',
  issue_date: '2026-10-29',
  due_date: '2026-11-12',
  payable_hellers: 1513000,
  outstanding_hellers: 513000,
  currency: 'CZK',
  vat_payer: true,
  billing_state: 'payable',
  job: 'jobs/1',
  customer: 'people/1',
};

const settled = { loading: false, failure: null, retry: noop } satisfies Partial<DocumentStoryState>;
const read = (data: Invoice): InvoiceState => ({ ...settled, data });

const actionsOf = (failure: string | null = null, sharing = false) =>
  function Actions() {
    return (
      <>
        <DocumentPdfAction onOpen={noop} busy={false} notice={null} />
        <SharePortalLinkAction onShare={noop} busy={sharing} disabled={sharing} failure={failure} />
      </>
    );
  };

const meta = {
  title: 'Obrazovky/Šuplík · detail dokladu',
  component: DocumentDetailView,
  parameters: { layout: 'fullscreen' },
  args: {
    invoice: read(invoice),
    year: 2026,
    back: { label: drawerTexts.documents.detail.back, title: 'Doklady', onPress: noop },
    story: { ...settled, data: story },
    Actions: actionsOf(),
  },
} satisfies Meta<typeof DocumentDetailView>;

export default meta;

type Story = StoryObj<typeof meta>;

export const Issued: Story = { name: 'S příběhem' };
export const Overdue: Story = { name: 'Po splatnosti', args: { invoice: read({ ...invoice, billing_state: 'overdue', due_date: '2026-10-20' }) } };
export const Paid: Story = { name: 'Zaplaceno', args: { invoice: read({ ...invoice, billing_state: 'paid', outstanding_hellers: 0 }) } };
export const Overpaid: Story = { name: 'Přeplatek, neplátce, bez odběratele', args: { invoice: read({ ...invoice, buyer: null, vat_payer: false, billing_state: 'paid', outstanding_hellers: -20000 }) } };
export const Loading: Story = { name: 'Načítání', args: { invoice: { ...settled, loading: true, data: null }, story: { ...settled, loading: true, data: null } } };
/** Neexistující nebo cizí doklad: server řekne 404, pečeť, PDF ani Sdílet se neukážou. */
export const StoryLoading: Story = { name: 'Příběh se načítá', args: { story: { ...settled, loading: true, data: null } } };
export const Missing: Story = { name: 'Doklad neexistuje', args: { invoice: { ...settled, failure: 'Tohle jsem nenašla.', data: null }, story: { ...settled, failure: 'Tohle jsem nenašla.', data: null } } };
export const NotLoaded: Story = { name: 'Příběh se nenačetl', args: { story: { ...settled, failure: networkFailure.message, data: null } } };
export const EmptyStory: Story = { name: 'Příběh bez kroků', args: { story: { ...settled, data: { steps: [] } } } };
export const Sharing: Story = { name: 'Odkaz se vydává (Sdílet neaktivní)', args: { Actions: actionsOf(null, true) } };
export const ShareFailed: Story = { name: 'Sdílení selhalo', args: { Actions: actionsOf('Odkaz se nepodařilo nabídnout ke sdílení. Zkus to znovu.') } };
