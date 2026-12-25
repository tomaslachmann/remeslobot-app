import type { Meta } from '@storybook/react-native';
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

/** Obsah nese prvky Reactu (ikony, avatar), proto ho příběh skládá v `render`, ne v `args`: Storybook by je jako argumenty neuměl přenést. */
const sheet = (name: string, props: Props) => ({ name, render: () => <Sheet {...props} /> });

const meta = { title: 'Obrazovky/Kalendář · detail', parameters: { layout: 'fullscreen' } } satisfies Meta;

export default meta;

export const Agreed = sheet('Potvrzený termín', { content: appointmentContent(agreed) });
export const WaitingForYou = sheet('Návrh čeká na tebe: „Potvrdit termín“ a „Jiný čas“', { content: appointmentContent(waiting, decide()) });
export const Confirming = sheet('Potvrzuje se', { content: appointmentContent(waiting, decide({}, confirmDecision)) });
export const AskingOtherTime = sheet('Předává se „Jiný čas“', { content: appointmentContent(waiting, decide({}, otherTimeDecision)) });
export const ConfirmOffline = sheet('Bez signálu: rozhodnutí neaktivní', { content: appointmentContent(waiting, decide({ disabled: true, hint: offlineMessage })) });
export const ConfirmFailed = sheet('Rozhodnutí neprošlo', { content: appointmentContent(waiting, decide(), warning(networkFailure.message)) });
export const ConfirmRejected = sheet('Žádost mezitím vyřízená nebo stažená, termín čeká dál', { content: appointmentContent(waiting, [], warning(confirmDecision.rejected)) });
export const ConfirmLate = sheet('Potvrzení odešlo, termín se zatím nezměnil', { content: appointmentContent(waiting, [], warning(confirmDecision.unseen)) });
export const HandedOver = sheet('„Jiný čas“ předaný Báře', { content: appointmentContent(waiting, [], { kind: 'info', message: forAssistant(otherTimeDecision.handedOver ?? '', defaultAssistant) }) });
export const OtherTimeUnseen = sheet('„Jiný čas“ možná odešel, jisté to není', { content: appointmentContent(waiting, [], warning(otherTimeDecision.unseen)) });
export const WaitingWithoutCard = sheet('Návrh čeká na tebe bez karty: bez rozhodnutí', { content: appointmentContent(waiting) });
export const WaitingForCustomer = sheet('Návrh čeká na zákazníka', { content: appointmentContent({ ...agreed, state: 'awaiting_customer', proposed_by: 'assistant' }) });
export const NoAddress = sheet('Bez adresy: jen „Zavolat“', { content: appointmentContent({ ...agreed, job: { ...agreed.job, job_site_address: null } }) });
export const NoPhone = sheet('Bez telefonu: jen „Navigovat“', { content: appointmentContent({ ...agreed, customer: { ...agreed.customer!, identifiers: [] } }) });
export const Cancelled = sheet('Zrušený termín', { content: appointmentContent({ ...agreed, state: 'cancelled' }) });
export const Visit = sheet('Proběhlá návštěva s fakturou a fotkami', {
  content: appointmentContent({
    ...agreed,
    parts: [{ starts_at: '2026-10-22T08:00:00+02:00', ends_at: '2026-10-22T16:00:00+02:00' }],
    visit: { photo_count: 3, invoices: [{ address: 'invoices/i-1', number: '2026-041', payable: '2 375 Kč', paid: true, paid_on: '2026-10-22' }] },
  }),
});
const leaveFree: DetailDecision = { label: calendarDetailTexts.leaveFree.label, icon: 'lock', variant: 'outline', onPress: noop };
const offer: DetailDecision = { label: calendarDetailTexts.offer.label, icon: 'chatText', variant: 'primary', onPress: noop };
const freeContent = windowContent(free, [offer, leaveFree]);

export const FreeWindow = sheet('Volné okno', { content: freeContent, fallbackTitle: 'Volno' });
export const Offering = sheet('„Nabídni zákazníkovi“ se odesílá', { content: { ...freeContent, decisions: [{ ...offer, busy: true, disabled: true }, leaveFree] }, fallbackTitle: 'Volno' });
export const Offered = sheet('„Nabídni zákazníkovi“ předáno Báře', { content: windowContent(free, [leaveFree], [{ kind: 'info', message: calendarDetailTexts.offer.handedOver(defaultAssistant) }]), fallbackTitle: 'Volno' });
export const LeavingFree = sheet('„Nech mi volno“ se zapisuje', { content: { ...freeContent, decisions: [offer, { ...leaveFree, busy: true, disabled: true }] }, fallbackTitle: 'Volno' });
export const LeftFree = sheet('„Nech mi volno“ zapsáno', { content: windowContent({ ...free, available: false, offered_to_customers: false }, [], [{ kind: 'info', message: calendarDetailTexts.leaveFree.done }]), fallbackTitle: 'Volno' });
export const LeaveFreeFailed = sheet('„Nech mi volno“ neprošlo', { content: { ...freeContent, notices: [warning(networkFailure.message)] }, fallbackTitle: 'Volno' });
export const TakenWindow = sheet('Okno, které už není celé volné', { content: windowContent({ ...free, available: false }), fallbackTitle: 'Volno' });
export const Loading = sheet('Načítá se', { content: null, loading: true });
export const Failed = sheet('Chyba načtení s „Zkusit znovu“', { content: null, failure: networkFailure.message });
