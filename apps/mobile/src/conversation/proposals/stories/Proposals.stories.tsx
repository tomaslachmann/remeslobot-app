import type { Meta, StoryObj } from '@storybook/react-native';
import { useState } from 'react';
import { StoryPage, StorySection } from '@/ui/stories/StorySection';
import { ProposalCard, type ProposalState } from '@/conversation/proposals/conversationProposals';
import type { OpenProposal, ProposalOf } from '@/conversation/proposals/proposalModule';
import { proposalTexts } from '@/conversation/proposals/proposalTexts';
import { appointment, base, collisionResolution } from './proposalSamples';

/** Návrh termínu z 28a: podržení čeká na řemeslníka. */
const appointmentRequest: ProposalOf<'question'> = {
  ...base,
  id: 'p-request',
  type: 'question',
  payload: { kind: 'appointment_request', appointment_id: 'a-3', version: 3 },
  appointments: [appointment('a-3', 'Eva Kučerová', 'Kučerová', '2026-11-11T10:00', '2026-11-11T10:30', 'Kuchyně')],
  answer_options: [{ option: 'confirm' }, { option: 'propose' }, { option: 'decline' }],
  free_text_field: 'text',
};

/** Totéž, ale termín byl mezitím smazaný: výpis ho nepošle, karta zůstane použitelná. */
const appointmentRequestGone: ProposalOf<'question'> = { ...appointmentRequest, id: 'p-request-gone', appointments: [] };

/** Totéž u práce přes víc dní: konec má celé datum. */
const appointmentRequestLong: ProposalOf<'question'> = {
  ...appointmentRequest,
  id: 'p-request-long',
  appointments: [appointment('a-3', 'Eva Kučerová', 'Kučerová', '2026-11-11T08:00', '2026-11-20T15:00', 'Kuchyně')],
};

/** Totéž u zákazníka, o kterém zatím nevíme jméno. */
const appointmentRequestNameless: ProposalOf<'question'> = {
  ...appointmentRequest,
  id: 'p-request-nameless',
  appointments: [appointment('a-3', null, undefined, '2026-11-11T10:00', '2026-11-11T10:30', 'Kuchyně')],
};

/** Otázka větou s možnostmi (9a). */
const textQuestion: ProposalOf<'question'> = {
  ...base,
  id: 'p-text',
  type: 'question',
  payload: { kind: 'text', text: 'Dvořák nabídku bere, jen chce začít v prosinci. Mám mu nabídnout první týden?', options: ['Jo, od 1. prosince.', 'Zavolám mu sám.'] },
  answer_options: [{ option: 'Jo, od 1. prosince.' }, { option: 'Zavolám mu sám.' }],
  free_text_field: 'text',
};

/** Předání: odpovídá se jen vlastními slovy, tlačítka nemá. */
const handoff: ProposalOf<'question'> = {
  ...base,
  id: 'p-handoff',
  type: 'question',
  payload: { kind: 'handoff', reason: 'retries_exhausted', after_input_id: null, last_input_id: 'i-1', pending_tools: [], customer_notified: true },
  answer_options: [],
  free_text_field: 'text',
};

/** Zákazník termín do lhůty nepotvrdil. */
const unconfirmed: ProposalOf<'question'> = {
  ...base,
  id: 'p-unconfirmed',
  type: 'question',
  payload: { kind: 'appointment_unconfirmed', appointment_id: 'a-4', version: 2 },
  appointments: [{ ...appointment('a-4', 'Jan Novák', 'Novák', '2026-11-10T10:00', '2026-11-10T10:30', 'Koupelna'), state: 'awaiting_customer' }],
  answer_options: [{ option: 'release' }, { option: 'wait' }],
  free_text_field: 'text',
};

/** Co si má parťák podle zákazníka pamatovat: jeho slova, řemeslník rozhodne. */
const customerNote: ProposalOf<'question'> = {
  ...base,
  id: 'p-note',
  type: 'question',
  payload: { kind: 'customer_note', text: 'Zvonit dvakrát, máme psa. Klíče jsou u sousedky v přízemí, kdybychom nebyli doma.', about_money: false },
  answer_options: [{ option: 'remember' }, { option: 'discard' }],
  free_text_field: 'text',
};

/** Připomínku zdržel výslovně zakázaný víkend. */
const weekendReminders: ProposalOf<'question'> = {
  ...base,
  id: 'p-weekend',
  type: 'question',
  payload: { kind: 'weekend_reminders' },
  answer_options: [{ option: 'allow' }, { option: 'keep' }],
  free_text_field: 'text',
};

/** Zpráva z čísla, které má řemeslník jen v kontaktech telefonu (#238): bez obsahu a bez odpovědi vlastními slovy. */
const phoneContact: ProposalOf<'question'> = {
  ...base,
  id: 'p-phone-contact',
  type: 'question',
  payload: { kind: 'phone_contact', phone: '+420602111222' },
  answer_options: [{ option: 'customer' }, { option: 'private' }],
  free_text_field: null,
};

/** Zpráva kontaktní osoby souběžných zakázek dvou zákazníků (#137). */
const contactJob: ProposalOf<'question'> = {
  ...base,
  id: 'p-contact-job',
  type: 'question',
  payload: {
    kind: 'contact_job',
    text: 'Jana Nováková píše: „Kdy přijedete?“ Je kontaktní osobou u zakázek „Koupelna Novák“ a „Podlaha Dvořák“. Které zakázky se to týká?',
    question: 'Jana Nováková píše. Je kontaktní osobou u zakázek „Koupelna Novák“ a „Podlaha Dvořák“. Které zakázky se to týká?',
    message_id: 'm-contact',
    contact_person_id: 'c-contact',
    jobs: [
      { job_id: 'j-1', customer_id: 'c-1', label: 'Koupelna Novák' },
      { job_id: 'j-2', customer_id: 'c-2', label: 'Podlaha Dvořák' },
    ],
  },
  answer_options: [{ option: 'Koupelna Novák' }, { option: 'Podlaha Dvořák' }, { option: 'O nic z toho nejde' }],
  free_text_field: null,
};

/** Odpověď zákazníkovi ke schválení (7j, vektor `proposal-answer.json`). */
const customerReply: ProposalOf<'approval'> = {
  ...base,
  id: 'p-reply',
  type: 'approval',
  payload: {
    text: 'Poslat Novákovi odpověď?',
    command: { type: 'customer_reply', input: { initiated_by: 'reply', reply: { text: 'Můžu v pátek v 8:00.', claims: [] } } },
  },
  answer_options: [{ decision: 'approve' }, { decision: 'decline' }],
};

/** Totéž po 24 hodinách: Bára nabízí zrušení (16e). */
const cancelOffered: ProposalOf<'approval'> = { ...customerReply, id: 'p-cancel', status: 'cancel_offered' };

/** Změna ceníku musí podepsat zařízení. */
const signedApproval: ProposalOf<'approval'> = {
  ...customerReply,
  id: 'p-signed',
  payload: { text: 'Změnit cenu pokládky na 380 Kč/m²?', command: { type: 'change_price_list_item_price', input: { item_id: 'i-1' } } },
  requires_signature: true,
};

/** Zpráva o poptávce nebo o tom, co Bára udělala bez ptaní. */
const notice: ProposalOf<'notice'> = {
  ...base,
  id: 'p-notice',
  type: 'notice',
  payload: { text: 'Horáková poslala novou poptávku na podlahu do chodby.' },
  answer_options: [{ acknowledged: true }],
};

const idle: ProposalState = { busy: null, failure: null, outcome: null };
const noop = () => undefined;

const Shown = ({ proposal, state = idle, arriving = false }: { proposal: OpenProposal; state?: ProposalState; arriving?: boolean }) => (
  <ProposalCard proposal={proposal} state={state} arriving={arriving} onChoose={noop} onOpenRoom={noop} />
);

const meta = { title: 'Rozhovor/Návrhy', component: ProposalCard, args: { proposal: appointmentRequest, state: idle, arriving: false, onChoose: noop, onOpenRoom: noop } } satisfies Meta<typeof ProposalCard>;

export default meta;

type Story = StoryObj<typeof meta>;

export const WithRoom: Story = {
  name: 'S místností',
  render: () => (
    <StoryPage>
      <StorySection title="Návrh termínu" layout="column">
        <Shown proposal={{ ...appointmentRequest, room_id: 'r-1' }} />
      </StorySection>
      <StorySection title="Oznámení" layout="column">
        <Shown proposal={{ ...notice, room_id: 'r-1' }} />
      </StorySection>
    </StoryPage>
  ),
};

/** Karty podle druhu, jak je Bára podá v rozhovoru (#171; 7j, 9a, 16b, 16e, 28a). */
export const Design: Story = {
  name: 'Druhy návrhů',
  render: () => (
    <StoryPage>
      <StorySection title="Návrh termínu · 28a" layout="column">
        <Shown proposal={appointmentRequest} />
      </StorySection>
      <StorySection title="Návrh termínu · práce přes víc dní" layout="column">
        <Shown proposal={appointmentRequestLong} />
      </StorySection>
      <StorySection title="Návrh termínu · zákazník bez jména" layout="column">
        <Shown proposal={appointmentRequestNameless} />
      </StorySection>
      <StorySection title="Návrh termínu · termín mezitím smazaný" layout="column">
        <Shown proposal={appointmentRequestGone} />
      </StorySection>
      <StorySection title="Otázka větou · 9a" layout="column">
        <Shown proposal={textQuestion} />
      </StorySection>
      <StorySection title="Předání · bez tlačítek" layout="column">
        <Shown proposal={handoff} />
      </StorySection>
      <StorySection title="Schválení · 7j" layout="column">
        <Shown proposal={customerReply} />
      </StorySection>
      <StorySection title="Schválení po 24 h · nabídka zrušení, 16e" layout="column">
        <Shown proposal={cancelOffered} />
      </StorySection>
      <StorySection title="Schválení s podpisem · zatím vypnuté" layout="column">
        <Shown proposal={signedApproval} />
      </StorySection>
      <StorySection title="Oznámení · starší server bez `informs_only` (s „Dobře.“)" layout="column">
        <Shown proposal={notice} />
      </StorySection>
      <StorySection title="Oznámení, které jen informuje · bez tlačítka, nečeká (#1825)" layout="column">
        <Shown proposal={{ ...notice, informs_only: true }} />
      </StorySection>
    </StoryPage>
  ),
};

/** Otázky po lhůtě, od zákazníka a od hranic odchozích zpráv (#171). */
export const QuestionKinds: Story = {
  name: 'Druhy otázek',
  render: () => (
    <StoryPage>
      <StorySection title="Nepotvrzený termín" layout="column">
        <Shown proposal={unconfirmed} />
      </StorySection>
      <StorySection title="Poznámka od zákazníka" layout="column">
        <Shown proposal={customerNote} />
      </StorySection>
      <StorySection title="Víkendové připomínky · otázka větou" layout="column">
        <Shown proposal={weekendReminders} />
      </StorySection>
      <StorySection title="Zpráva z čísla v kontaktech · je to zákazník?" layout="column">
        <Shown proposal={phoneContact} />
        <Shown proposal={contactJob} />
      </StorySection>
      <StorySection title="Řešení srážky · zatím jen věta a volby" layout="column">
        <Shown proposal={collisionResolution} />
      </StorySection>
    </StoryPage>
  ),
};

/** Stavy jedné karty: odesílá se, neprošlo, jiný telefon, vyřízeno. */
export const States: Story = {
  name: 'Stavy',
  render: () => (
    <StoryPage>
      <StorySection title="Odesílá se" layout="column">
        <Shown proposal={appointmentRequest} state={{ ...idle, busy: proposalTexts.appointmentRequest.confirm }} />
      </StorySection>
      <StorySection title="Neprošlo · ťuknutí to zkusí znovu" layout="column">
        <Shown proposal={appointmentRequest} state={{ ...idle, failure: 'Nepodařilo se spojit se serverem. Zkus to znovu.' }} />
      </StorySection>
      <StorySection title="Vyřídil to jiný telefon" layout="column">
        <Shown proposal={appointmentRequest} state={{ ...idle, outcome: proposalTexts.alreadyDecided }} />
      </StorySection>
      <StorySection title="Vyřízeno odsud" layout="column">
        <Shown proposal={appointmentRequest} state={{ ...idle, outcome: proposalTexts.answered(proposalTexts.appointmentRequest.confirm) }} />
      </StorySection>
    </StoryPage>
  ),
};

/** Ťukni na volbu: karta vyjede a po ťuknutí se složí do stopy. */
export const Try: Story = { name: 'Vyzkoušej', render: () => <Interactive /> };

function Interactive() {
  const [state, setState] = useState(idle);

  return (
    <StoryPage>
      <ProposalCard proposal={appointmentRequest} state={state} arriving onChoose={(_, { label }) => setState({ ...idle, outcome: proposalTexts.answered(label) })} onOpenRoom={noop} />
    </StoryPage>
  );
}
