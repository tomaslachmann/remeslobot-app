import type { Meta, StoryObj } from '@storybook/react-native';
import { useState } from 'react';
import { StoryPage, StorySection } from '@/ui/stories/StorySection';
import { ProposalCard, type ProposalState } from '@/conversation/proposals/conversationProposals';
import type { OpenProposal, ProposalOf } from '@/conversation/proposals/proposalModule';
import { proposalTexts } from '@/conversation/proposals/proposalTexts';

const base = {
  status: 'pending',
  free_text_field: null,
  requires_signature: false,
  created_at: '2026-11-07T09:00:00Z',
  room_id: null,
  turn_id: null,
  appointments: [] as OpenProposal['appointments'],
} as const;

/** Termín z výpisu: jako ze serveru, čas v pásmu firmy. */
const appointment = (appointment_id: string, customer: string | null, customer_short: string | undefined, start: string, end: string, job: string): OpenProposal['appointments'][number] => ({
  appointment_id,
  start: `${start}:00+01:00`,
  end: `${end}:00+01:00`,
  kind: 'survey',
  state: 'awaiting_tradesman',
  customer,
  job,
  ...(customer_short ? { customer_short } : {}),
});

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

/** Srážka dvou podržení s jinými časy pro toho, kdo čas nedostane. */
const collision: ProposalOf<'question'> = {
  ...base,
  id: 'p-collision',
  type: 'question',
  payload: {
    kind: 'appointment_collision',
    appointment_id: 'a-2',
    version: 1,
    kept_appointment_id: 'a-1',
    kept_version: 2,
    alternatives: [
      { starts_at: '2026-11-11T09:00:00+01:00', ends_at: '2026-11-11T10:00:00+01:00' },
      { starts_at: '2026-11-12T14:00:00+01:00', ends_at: '2026-11-12T15:00:00+01:00' },
    ],
  },
  appointments: [
    appointment('a-2', 'Petr Dvořák', 'Dvořák', '2026-11-10T09:00', '2026-11-10T10:00', 'Koupelna'),
    appointment('a-1', 'Jana Horáková', 'Horáková', '2026-11-10T09:00', '2026-11-10T10:00', 'Podlaha'),
  ],
  answer_options: [{ option: 'accept' }, { option: 'decline' }],
  free_text_field: 'text',
};

/** Totéž, ale termín, kterému čas zůstane, byl mezitím smazaný: druhý si nechá svůj popisek. */
const collisionKeptGone: ProposalOf<'question'> = { ...collision, id: 'p-collision-gone', appointments: collision.appointments.filter(({ appointment_id }) => appointment_id !== 'a-1') };

/** Totéž, ale jiné časy nejsou: druhý termín říká jen „Uvolním termín“. */
const collisionNoAlternatives: ProposalOf<'question'> = {
  ...collision,
  id: 'p-collision-no-alternatives',
  payload: { kind: 'appointment_collision', appointment_id: 'a-2', version: 1, kept_appointment_id: 'a-1', kept_version: 2, alternatives: [] },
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
      <StorySection title="Stejný čas · návrh řešení" layout="column">
        <Shown proposal={collision} />
      </StorySection>
      <StorySection title="Stejný čas · první termín mezitím smazaný" layout="column">
        <Shown proposal={collisionKeptGone} />
      </StorySection>
      <StorySection title="Stejný čas · bez jiných časů" layout="column">
        <Shown proposal={collisionNoAlternatives} />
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
      <StorySection title="Oznámení · tichá varianta" layout="column">
        <Shown proposal={notice} />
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
