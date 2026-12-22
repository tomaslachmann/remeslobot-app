import type { Meta, StoryObj } from '@storybook/react-native';
import { networkFailure } from '@/api/rejection';
import { DetailSheet, type DetailContent } from './DetailSheet';
import { appointmentContent, type AppointmentData } from './kinds/appointment/appointmentContent';
import { windowContent, type WindowData } from './kinds/window/windowContent';
import { calendarDetailTexts } from './calendarDetailTexts';

/**
 * Detail po klepnutí na kalendář v rozhovoru (#606, návrh 7f) nad daty v paměti: list přes rozhovor s kolečkem,
 * štítkem stavu, řádky, „Navigovat“ a „Zavolat“ a u volného okna „Nech mi volno“. Tlačítka bez adresy nebo čísla
 * chybí, „Potvrdit termín“, „Jiný čas“ a „Nabídni“ přijdou s #607 až #609. Při největším písmu jdou tlačítka pod sebe.
 */
const noop = () => undefined;

const agreed: AppointmentData = {
  id: 'a-1',
  kind: 'work',
  state: 'agreed',
  parts: [{ starts_at: '2026-11-03T13:00:00+01:00', ends_at: '2026-11-03T14:00:00+01:00' }],
  proposed_by: 'tradesman',
  hold_expires_at: null,
  replaces_appointment_id: null,
  job: { address: 'jobs/j-1', title: 'Podlaha 2026', source: 'manual', job_site_address: 'Na Ořechovce 14, Praha 6' },
  customer: { address: 'people/0192f0c1-7a3e-7000-8000-000000000003', name: 'Jana Horáková', initial: 'H', identifiers: [{ type: 'phone', value: '+420 777 123 456' }] },
  enquiry_note: 'Chce šedý vinyl, i do chodby.',
  company_note: null,
  materials: [{ list: 'Podlaha 2026', text: 'Vinyl šedý, 11 balení', amount: null }],
  quote: null,
  visit: null,
};

const free: WindowData = {
  starts_at: '2026-11-03T11:00:00+01:00',
  ends_at: '2026-11-03T17:00:00+01:00',
  available: true,
  offered_to_customers: true,
  proposals: [{ appointment_id: 'p-1', state: 'awaiting_tradesman', job: 'Podlaha 2026', customer: 'Jana Horáková', start: '2026-11-03T13:00:00+01:00', end: '2026-11-03T14:00:00+01:00' }],
};

const settled = { loading: false, failure: null, retry: noop };

type Props = { content: DetailContent | null; fallbackTitle?: string; failure?: string | null; loading?: boolean };

/** List nad načtenými daty (`content`), nebo bez nich s načítáním či chybou. */
function Sheet({ content, fallbackTitle = 'Termín', failure = null, loading = false }: Props) {
  return <DetailSheet fallbackTitle={fallbackTitle} read={{ ...settled, data: content, failure, loading }} content={content} onClose={noop} />;
}

const meta = { title: 'Obrazovky/Kalendář · detail', component: Sheet, parameters: { layout: 'fullscreen' } } satisfies Meta<typeof Sheet>;

export default meta;

type Story = StoryObj<typeof meta>;

export const Agreed: Story = { name: 'Potvrzený termín', args: { content: appointmentContent(agreed) } };
export const WaitingForYou: Story = {
  name: 'Návrh čeká na tebe',
  args: { content: appointmentContent({ ...agreed, state: 'awaiting_tradesman', proposed_by: 'customer', hold_expires_at: '2026-11-02T12:00:00+01:00' }) },
};
export const WaitingForCustomer: Story = { name: 'Návrh čeká na zákazníka', args: { content: appointmentContent({ ...agreed, state: 'awaiting_customer', proposed_by: 'assistant' }) } };
export const NoAddress: Story = { name: 'Bez adresy: jen „Zavolat“', args: { content: appointmentContent({ ...agreed, job: { ...agreed.job, job_site_address: null } }) } };
export const NoPhone: Story = {
  name: 'Bez telefonu: jen „Navigovat“',
  args: { content: appointmentContent({ ...agreed, customer: { ...agreed.customer!, identifiers: [] } }) },
};
export const Cancelled: Story = { name: 'Zrušený termín', args: { content: appointmentContent({ ...agreed, state: 'cancelled' }) } };
export const Visit: Story = {
  name: 'Proběhlá návštěva s fakturou a fotkami',
  args: {
    content: appointmentContent({
      ...agreed,
      parts: [{ starts_at: '2026-10-22T08:00:00+02:00', ends_at: '2026-10-22T16:00:00+02:00' }],
      visit: { photo_count: 3, invoices: [{ address: 'invoices/i-1', number: '2026-041', payable: '2 375 Kč', paid: true, paid_on: '2026-10-22' }] },
    }),
  },
};
const leaveFree = { label: calendarDetailTexts.leaveFree.label, icon: 'lock' as const, onPress: noop };
const freeContent = { ...windowContent(free), actions: [leaveFree] };

export const FreeWindow: Story = { name: 'Volné okno', args: { content: freeContent, fallbackTitle: 'Volno' } };
export const LeavingFree: Story = { name: '„Nech mi volno“ se zapisuje', args: { content: { ...freeContent, actions: [{ ...leaveFree, busy: true }] }, fallbackTitle: 'Volno' } };
export const LeaveFreeFailed: Story = { name: '„Nech mi volno“ neprošlo', args: { content: { ...freeContent, failure: networkFailure.message }, fallbackTitle: 'Volno' } };
export const TakenWindow: Story = { name: 'Okno, které už není celé volné', args: { content: windowContent({ ...free, available: false }), fallbackTitle: 'Volno' } };
export const Loading: Story = { name: 'Načítá se', args: { content: null, loading: true } };
export const Failed: Story = { name: 'Chyba načtení s „Zkusit znovu“', args: { content: null, failure: networkFailure.message } };
