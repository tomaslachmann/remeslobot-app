import type { OpenProposal, ProposalAnswer, ProposalOf } from '@/conversation/proposals/proposalModule';

/**
 * Společná data příběhů návrhů (`Proposals.stories.tsx`) a testů obsahů: základ návrhu, termín
 * z výpisu a karta řešení srážky.
 */
export const base = {
  status: 'pending',
  free_text_field: null,
  requires_signature: false,
  created_at: '2026-11-07T09:00:00Z',
  room_id: null,
  turn_id: null,
  appointments: [] as OpenProposal['appointments'],
} as const;

/** Termín z výpisu: jako ze serveru, čas v pásmu firmy. */
export const appointment = (appointment_id: string, customer: string | null, customer_short: string | undefined, start: string, end: string, job: string): OpenProposal['appointments'][number] => ({
  appointment_id,
  start: `${start}:00+01:00`,
  end: `${end}:00+01:00`,
  kind: 'survey',
  state: 'awaiting_tradesman',
  customer,
  job,
  ...(customer_short ? { customer_short } : {}),
});

/** Řešení srážky od Báry (#352): čas dostane Nováková, Dvořák o něj přijde; věta a důvod jsou ze serveru. */
export const collisionResolution: ProposalOf<'question'> = {
  ...base,
  id: 'p-collision',
  type: 'question',
  payload: {
    kind: 'collision_resolution',
    text: 'Čas ve středu 11. listopadu od 9:00 do 10:00 dostane Nováková. Druhý zákazník (Dvořák) o něj přijde.',
    reason: 'Nováková byla první.',
    appointment_id: 'a-1',
    version: 1,
    other_appointment_id: 'a-2',
    other_version: 1,
    command: { type: 'confirm_appointment', input: { appointment_id: 'a-1', version: 1 } },
  },
  appointments: [
    appointment('a-1', 'Marie Nováková', 'Nováková', '2026-11-11T09:00', '2026-11-11T10:00', 'Koupelna'),
    appointment('a-2', 'Petr Dvořák', 'Dvořák', '2026-11-11T09:30', '2026-11-11T10:30', 'Kuchyně'),
  ],
  answer_options: [{ option: 'accept' }, { option: 'decline' }],
  free_text_field: 'text',
};

/** Položka konceptu faktury v náhledu karty (`InvoiceCardInput::of()` na serveru). */
const invoiceLine = (name: string, quantity: string, unit: string, unitPrice: number, total: number, vatEstimated = false) => ({
  name,
  quantity,
  unit,
  unit_price: unitPrice,
  vat_code: 'reduced',
  vat_rate_bp: 1200,
  vat_estimated: vatEstimated,
  total,
});

/**
 * Karta „Vystavit a poslat“ (#1507) ve tvaru vstupu `issue_invoice` ze serveru: Novákovi SMS, převodem se splatností
 * 14 dní. `estimated`: u pokládky je sazba DPH jen odhad a vystavení to brání (`preview.blockers`).
 */
export const invoiceProposal = ({ estimated = false, channel = 'sms' as string | null, unsent = 'no_contact' } = {}): ProposalOf<'approval'> => ({
  ...base,
  id: estimated ? 'p-invoice-estimated' : 'p-invoice',
  type: 'approval',
  requires_signature: true,
  payload: {
    text: channel === null ? 'Vystavit fakturu na 10 528 Kč (Jan Novák)? Zákazníkovi ji nemám kudy poslat.' : 'Vystavit fakturu na 10 528 Kč (Jan Novák) a poslat ji zákazníkovi SMS?',
    command: {
      type: 'issue_invoice',
      input: {
        document_id: '0193a3c4-0000-7000-8000-000000000001',
        expected_version: 3,
        payable: 1052800,
        preview_digest: 'f00d',
        payment_method: 'cashless',
        due_days: 14,
        bank_account_id: null,
        channel,
        preview: {
          buyer: { person_id: 'c-1', name: 'Jan Novák', ico: null, dic: null, address: { street: 'Dlouhá', building_number: '12', city: 'Praha', postal_code: '110 00', country: null } },
          lines: [invoiceLine('Pokládka vinylu', '24.000', 'square_metre', 35000, 940800, estimated), invoiceLine('Lišty', '12.500', 'metre', 4000, 56000), invoiceLine('Doprava', '1', 'lump_sum', 50000, 56000)],
          recap: [{ vat_mode: 'standard', vat_code: 'reduced', vat_rate_bp: 1200, base: 940000, vat: 112800, total: 1052800 }],
          base: 940000,
          vat: 112800,
          total: 1052800,
          cash_rounding: 0,
          bank_account: { number: '123456789/0100', iban: 'CZ6501000000000123456789' },
          blockers: estimated ? [{ code: 'document_incomplete', reason: 'U položky Pokládka vinylu je sazba DPH jen odhad.' }] : [],
          warnings: [],
          unsent: channel === null ? unsent : null,
        },
      },
    },
  },
  answer_options: [{ decision: 'approve' }, { decision: 'decline' }],
});

const SIGNATURE = '\n\nJan Hájek, Hájek podlahy';
const SERVER_CUSTOMER = { id: '0192f0c1-7a3e-7000-8000-000000000003', name: 'Jana Horáková', short_name: 'Horáková', initial: 'H', name_forms: { genitive: 'Horákové', dative: 'Horákové', accusative: 'Horákovou', instrumental: 'Horákovou' }, identifier: '+420603118427' };

/** Karta termínu od řemeslníka (#1600): řetěz kroků `chain`, jak ho posílají nástroje nabídky, přesunu a zrušení (#1599, #1601, #1602). */
/** Karta termínu s jinými kroky řetězu; zbytek zůstává jako ze serveru. */
export const withSteps = (proposal: ProposalOf<'approval'>, steps: ProposalAnswer[]): ProposalOf<'approval'> => ({ ...proposal, payload: { ...proposal.payload, command: { type: 'chain', input: { steps } } } });

const appointmentCard = (id: string, text: string, steps: ProposalAnswer[]): ProposalOf<'approval'> => ({
  ...base,
  id,
  type: 'approval',
  room_id: 'r-1',
  customer: SERVER_CUSTOMER,
  payload: { text, command: { type: 'chain', input: { steps } } },
  answer_options: [{ decision: 'approve' }, { decision: 'decline' }],
});

const VIEW_TIME = { starts_at: '2026-11-25T09:00:00+01:00', ends_at: '2026-11-25T10:00:00+01:00' };

/** Nabídka termínu: podržení času a zpráva s podpisem řemeslníka. */
export const offerCard = (): ProposalOf<'approval'> =>
  appointmentCard('p-offer', 'Komu: Jana Horáková. Podržím termín ve středu 25. listopadu od 9:00 do 10:00 a napsala bych takhle: „Dobrý den, mohl bych přijet ve středu 25. listopadu v 9:00 na zaměření. Hodí se vám to?“ Můžu to poslat?', [
    { type: 'hold_for_customer', input: { job_id: 'j-1', worker_user_id: 'u-1', kind: 'survey', parts: [VIEW_TIME] } },
    { type: 'offered_time_message', input: { job_id: 'j-1', starts_at: VIEW_TIME.starts_at, draft: 'Dobrý den, mohl bych přijet {time:1} na zaměření. Hodí se vám to?', text: `Dobrý den, mohl bych přijet ve středu 25. listopadu v 9:00 na zaměření. Hodí se vám to?${SIGNATURE}` } },
  ]);

/** Přesun termínu: nový čas a zpráva; starý čas je jen ve větě. */
export const rescheduleCard = (): ProposalOf<'approval'> =>
  appointmentCard('p-reschedule', 'Komu: Jana Horáková. Domluvený termín v pondělí 23. listopadu v 9:00 platí, dokud zákazník nový nepotvrdí. Nabídnu termín ve čtvrtek 26. listopadu v 13:00 a napsala bych takhle: „Dobrý den, mohl bych přijet ve čtvrtek 26. listopadu ve 13:00. Hodí se vám to?“ Můžu to poslat?', [
    { type: 'propose_appointment_time', input: { appointment_id: 'a-1', version: 2, parts: [{ starts_at: '2026-11-26T13:00:00+01:00', ends_at: '2026-11-26T14:00:00+01:00' }] } },
    { type: 'offered_time_message', input: { job_id: 'j-1', starts_at: '2026-11-26T13:00:00+01:00', draft: 'Dobrý den, mohl bych přijet {time:1}. Hodí se vám to?', text: `Dobrý den, mohl bych přijet ve čtvrtek 26. listopadu ve 13:00. Hodí se vám to?${SIGNATURE}` } },
  ]);

/** Zrušení termínu: krok zrušení nic neukazuje, karta nese jen zprávu. */
export const cancelCard = (): ProposalOf<'approval'> =>
  appointmentCard('p-cancel', 'Komu: Jana Horáková. Zruším domluvený termín v pondělí 23. listopadu v 9:00 a napsala bych takhle: „Dobrý den, termín v pondělí musím zrušit, omlouvám se.“ Můžu to poslat?', [
    { type: 'cancel_for_tradesman', input: { appointment_id: 'a-1', version: 2 } },
    { type: 'ended_time_message', input: { appointment_id: 'a-1', text: `Dobrý den, termín v pondělí musím zrušit, omlouvám se.${SIGNATURE}` } },
  ]);
