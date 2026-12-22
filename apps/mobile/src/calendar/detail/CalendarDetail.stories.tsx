import type { Meta, StoryObj } from '@storybook/react-native';
import { networkFailure } from '@/api/rejection';
import { offlineMessage } from '@/connectivity/offlineTexts';
import { calendarDetailTexts } from './calendarDetailTexts';
import { DetailSheet, type DetailContent, type DetailDecision, type DetailNotice } from './DetailSheet';
import { appointmentContent } from './kinds/appointment/appointmentContent';
import { agreedAppointment as agreed, waitingAppointment as waiting } from './kinds/appointment/appointmentFixtures';
import type { AppointmentDecision } from './kinds/appointment/decisions/appointmentDecision';
import { confirmDecision } from './kinds/appointment/decisions/confirm/confirmDecision';
import { otherTimeDecision } from './kinds/appointment/decisions/otherTime/otherTimeDecision';
import { windowContent, type WindowData } from './kinds/window/windowContent';
import { defaultAssistant, forAssistant } from '@/ui/identity/assistant/assistantIdentity';

/**
 * Detail po klepnutí na kalendář v rozhovoru (#606, návrh 7f) nad daty v paměti: list přes rozhovor s kolečkem,
 * štítkem stavu, řádky, „Potvrdit termín“ (#607), „Jiný čas“ (#608), „Navigovat“, „Zavolat“ a u volného okna „Nabídni zákazníkovi“ (#609) a „Nech mi volno“ (#610). Tlačítka bez adresy nebo čísla chybí.
 * Při největším písmu jdou tlačítka pod sebe.
 */
const noop = () => undefined;

const free: WindowData = {
  starts_at: '2026-11-03T11:00:00+01:00',
  ends_at: '2026-11-03T17:00:00+01:00',
  available: true,
  offered_to_customers: true,
  proposals: [{ appointment_id: 'p-1', state: 'awaiting_tradesman', job: 'Podlaha 2026', customer: 'Jana Horáková', start: '2026-11-03T13:00:00+01:00', end: '2026-11-03T14:00:00+01:00' }],
};

/** „Potvrdit termín“ a „Jiný čas“ ve společném stavu `state` (bez signálu); `busy` je to, které pracuje, druhé je zatím neaktivní. */
const decide = (state: Partial<DetailDecision> = {}, busy: AppointmentDecision | null = null): DetailDecision[] =>
  [confirmDecision, otherTimeDecision].map((decision) => ({ ...decision, hint: forAssistant(decision.hint, defaultAssistant), onPress: noop, disabled: busy !== null && decision !== busy, ...state, busy: decision === busy }));

const warning = (message: string): DetailNotice => ({ kind: 'warning', message });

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
  name: 'Návrh čeká na tebe: „Potvrdit termín“ a „Jiný čas“',
  args: { content: appointmentContent(waiting, decide()) },
};
export const Confirming: Story = { name: 'Potvrzuje se', args: { content: appointmentContent(waiting, decide({}, confirmDecision)) } };
export const AskingOtherTime: Story = { name: 'Předává se „Jiný čas“', args: { content: appointmentContent(waiting, decide({}, otherTimeDecision)) } };
export const ConfirmOffline: Story = { name: 'Bez signálu: rozhodnutí neaktivní', args: { content: appointmentContent(waiting, decide({ disabled: true, hint: offlineMessage })) } };
export const ConfirmFailed: Story = { name: 'Rozhodnutí neprošlo', args: { content: appointmentContent(waiting, decide(), warning(networkFailure.message)) } };
export const ConfirmRejected: Story = { name: 'Žádost mezitím vyřízená nebo stažená, termín čeká dál', args: { content: appointmentContent(waiting, [], warning(confirmDecision.rejected)) } };
export const ConfirmLate: Story = { name: 'Potvrzení odešlo, termín se zatím nezměnil', args: { content: appointmentContent(waiting, [], warning(confirmDecision.unseen)) } };
export const HandedOver: Story = { name: '„Jiný čas“ předaný Báře', args: { content: appointmentContent(waiting, [], { kind: 'info', message: forAssistant(otherTimeDecision.handedOver ?? '', defaultAssistant) }) } };
export const OtherTimeUnseen: Story = { name: '„Jiný čas“ možná odešel, jisté to není', args: { content: appointmentContent(waiting, [], warning(otherTimeDecision.unseen)) } };
export const WaitingWithoutCard: Story = { name: 'Návrh čeká na tebe bez karty: bez rozhodnutí', args: { content: appointmentContent(waiting) } };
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
const leaveFree: DetailDecision = { label: calendarDetailTexts.leaveFree.label, icon: 'lock', variant: 'outline', onPress: noop };
const offer: DetailDecision = { label: calendarDetailTexts.offer.label, icon: 'chatText', variant: 'primary', onPress: noop };
const freeContent = windowContent(free, [offer, leaveFree]);

export const FreeWindow: Story = { name: 'Volné okno', args: { content: freeContent, fallbackTitle: 'Volno' } };
export const Offering: Story = { name: '„Nabídni zákazníkovi“ se odesílá', args: { content: { ...freeContent, decisions: [{ ...offer, busy: true, disabled: true }, leaveFree] }, fallbackTitle: 'Volno' } };
export const Offered: Story = { name: '„Nabídni zákazníkovi“ předáno Báře', args: { content: windowContent(free, [leaveFree], [{ kind: 'info', message: calendarDetailTexts.offer.handedOver(defaultAssistant) }]), fallbackTitle: 'Volno' } };
export const LeavingFree: Story = { name: '„Nech mi volno“ se zapisuje', args: { content: { ...freeContent, decisions: [offer, { ...leaveFree, busy: true, disabled: true }] }, fallbackTitle: 'Volno' } };
export const LeftFree: Story = { name: '„Nech mi volno“ zapsáno', args: { content: windowContent({ ...free, available: false, offered_to_customers: false }, [], [{ kind: 'info', message: calendarDetailTexts.leaveFree.done }]), fallbackTitle: 'Volno' } };
export const LeaveFreeFailed: Story = { name: '„Nech mi volno“ neprošlo', args: { content: { ...freeContent, notices: [warning(networkFailure.message)] }, fallbackTitle: 'Volno' } };
export const TakenWindow: Story = { name: 'Okno, které už není celé volné', args: { content: windowContent({ ...free, available: false }), fallbackTitle: 'Volno' } };
export const Loading: Story = { name: 'Načítá se', args: { content: null, loading: true } };
export const Failed: Story = { name: 'Chyba načtení s „Zkusit znovu“', args: { content: null, failure: networkFailure.message } };
