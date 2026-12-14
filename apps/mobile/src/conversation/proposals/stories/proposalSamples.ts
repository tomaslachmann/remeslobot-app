import type { OpenProposal, ProposalOf } from '@/conversation/proposals/proposalModule';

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

/** Položky, součty a znění zprávy z náhledu karty nabídky a opětovného poslání (`DocumentCardPreview` na serveru): plátce, 21 %, 9 075 Kč. */
const documentPreview = (estimated: boolean, recipient: string, message: string) => ({
  payable: 907500,
  recipient,
  lines: [
    { name: 'Pokládka vinylu', quantity: '20.0000', unit: 'square_metre', unit_price: 35000, vat_code: 'standard', vat_rate_bp: 2100, vat_estimated: estimated, total: 847000 },
    { name: 'Doprava', quantity: '1.0000', unit: 'lump_sum', unit_price: 50000, vat_code: 'standard', vat_rate_bp: 2100, vat_estimated: false, total: 60500 },
  ],
  recap: [{ vat_mode: 'standard', vat_code: 'standard', vat_rate_bp: 2100, base: 750000, vat: 157500, total: 907500 }],
  base: 750000,
  vat: 157500,
  total: 907500,
  cash_rounding: 0,
  message,
});

/** Karta „Poslat nabídku?“ (#1531, #1532) ve tvaru vstupu `send_quote` ze serveru; `estimated`: u pokládky je sazba DPH jen odhad. */
export const quoteProposal = ({ estimated = false } = {}): ProposalOf<'approval'> => ({
  ...base,
  id: estimated ? 'p-quote-estimated' : 'p-quote',
  type: 'approval',
  requires_signature: true,
  payload: {
    text: 'Poslat nabídku na 9 075 Kč s DPH (Jana Nováková, +420 777 000 111) s platností do 27. prosince zákazníkovi SMS?',
    command: { type: 'send_quote', input: { quote_id: '0193a3c4-0000-7000-8000-0000000000a1', expected_version: 1, channel: 'sms', preview: { unsent: null, job_title: 'Pokládka vinylu v obýváku', ...documentPreview(estimated, 'Jana Nováková, +420 777 000 111', 'Posílám vám nabídku k zakázce „Pokládka vinylu v obýváku“ na 9 075 Kč s DPH, platí do 27. prosince. Najdete ji tady a můžete ji tam rovnou přijmout: [odkaz do portálu]') } } },
  },
  answer_options: [{ decision: 'approve' }, { decision: 'decline' }],
});

/** Karta „Poslat znovu?“ (#1512, #1532) ve tvaru vstupu `resend_document` ze serveru. */
export const resendDocumentProposal = (): ProposalOf<'approval'> => ({
  ...base,
  id: 'p-resend-document',
  type: 'approval',
  payload: {
    text: 'Poslat zákazníkovi znovu fakturu 2026000012 (Jan Novák) SMS?',
    command: { type: 'resend_document', input: { document_id: '0193a3c4-0000-7000-8000-0000000000b1', channel: 'sms', preview: documentPreview(false, 'Jan Novák', 'Posílám vám fakturu na 9 075 Kč se splatností 10. prosince. Fakturu i PDF najdete tady: [odkaz do portálu]') } },
  },
  answer_options: [{ decision: 'approve' }, { decision: 'decline' }],
});
