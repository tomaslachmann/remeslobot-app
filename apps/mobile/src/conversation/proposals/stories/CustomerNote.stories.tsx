import type { Meta, StoryObj } from '@storybook/react-native';
import { StoryPage, StorySection } from '@/ui/stories/StorySection';
import { ProposalCard, type ProposalState } from '@/conversation/proposals/conversationProposals';
import type { OpenProposal, ProposalOf } from '@/conversation/proposals/proposalModule';

const horakova: NonNullable<OpenProposal['customer']> = { id: '0192f0c1-7a3e-7000-8000-000000000003', name: 'Jana Horáková', short_name: 'Horáková', initial: 'H', name_forms: null, identifier: '+420603118427' };

const note: ProposalOf<'question'> = {
  id: 'p-note',
  type: 'question',
  status: 'pending',
  payload: { kind: 'customer_note', text: 'Zvonit dvakrát, máme psa. Klíče jsou u sousedky v přízemí, kdybychom nebyli doma.', about_money: false },
  appointments: [],
  answer_options: [{ option: 'remember' }, { option: 'discard' }],
  free_text_field: 'text',
  requires_signature: false,
  created_at: '2026-11-07T09:00:00Z',
  room_id: 'r-1',
  turn_id: null,
};

/** Otázka k termínu: karta ukáže místo zakázky toho termínu, ne poptávky zákazníka (#867). Místnost má jen zákazník, který už napsal. */
const appointmentRequest: ProposalOf<'question'> = {
  ...note,
  id: 'p-request',
  payload: { kind: 'appointment_request', appointment_id: 'a-3', version: 1 },
  appointments: [{ appointment_id: 'a-3', start: '2026-11-11T10:00:00+01:00', end: '2026-11-11T11:00:00+01:00', kind: 'survey', state: 'awaiting_tradesman', customer: 'Jana Horáková', customer_short: 'Horáková', job: 'Kuchyň' }],
  answer_options: [{ option: 'confirm' }, { option: 'propose' }, { option: 'decline' }],
  room_id: null,
  job_sites: [{ id: 'job-2', title: 'Kuchyň', site: { address: 'U Hřiště 3, Kutná Hora', verified: true } }],
};

const idle: ProposalState = { busy: null, failure: null, outcome: null };
const noop = () => undefined;

const Shown = ({ proposal }: { proposal: ProposalOf<'question'> }) => <ProposalCard proposal={proposal} state={idle} arriving={false} onChoose={noop} onOpenRoom={noop} />;

const meta = { title: 'Rozhovor/Poznámka od zákazníka', component: ProposalCard, args: { proposal: note, state: idle, arriving: false, onChoose: noop, onOpenRoom: noop } } satisfies Meta<typeof ProposalCard>;

export default meta;

type Story = StoryObj<typeof meta>;

/** Poznámka o penězích (#989): věta navíc říká, že si to Bára zapamatuje jen pro majitele. */
const money: ProposalOf<'question'> = { ...note, id: 'p-money', payload: { kind: 'customer_note', text: 'Doplatek za koupelnu pošlu až v pondělí.', about_money: true } };

/** Poznámka položená před #989 příznak nemá; jako na serveru je o penězích. */
const unflagged: ProposalOf<'question'> = { ...note, id: 'p-unflagged', payload: { kind: 'customer_note', text: 'Zvonit dvakrát, máme psa.' } };

/** Kdo to řekl (20a): jméno stojí samo, nic se neskloňuje; bez místnosti obecný popisek. Místo realizace (#867): u poptávek zákazníka i u zakázky termínu, i bez místnosti. Poznámka o penězích jen pro majitele (#989), i bez příznaku. */
export const Cards: Story = {
  name: 'Karty',
  render: () => (
    <StoryPage>
      <StorySection title="Známý zákazník" layout="column">
        <Shown proposal={{ ...note, customer: horakova }} />
      </StorySection>
      <StorySection title="O penězích: jen pro majitele" layout="column">
        <Shown proposal={{ ...money, customer: horakova }} />
      </StorySection>
      <StorySection title="Bez příznaku peněz (položená před #989): jako o penězích" layout="column">
        <Shown proposal={{ ...unflagged, customer: horakova }} />
      </StorySection>
      <StorySection title="S místem realizace poptávek" layout="column">
        <Shown
          proposal={{
            ...note,
            customer: horakova,
            job_sites: [
              { id: 'job-1', title: 'Koupelna', site: { address: 'Dlouhá 12, Kolín', verified: false } },
              { id: 'job-2', title: 'Kuchyň', site: { address: 'U Hřiště 3, Kutná Hora', verified: true } },
            ],
          }}
        />
      </StorySection>
      <StorySection title="Termín s místem jeho zakázky" layout="column">
        <Shown proposal={{ ...appointmentRequest, room_id: 'r-1', customer: horakova }} />
      </StorySection>
      <StorySection title="Termín s místem zakázky, zákazník ještě nenapsal (bez místnosti)" layout="column">
        <Shown proposal={appointmentRequest} />
      </StorySection>
      <StorySection title="Jen identifikátor" layout="column">
        <Shown proposal={{ ...note, customer: { ...horakova, name: null, short_name: null, initial: null } }} />
      </StorySection>
      <StorySection title="Neznámý ze skrytého čísla" layout="column">
        <Shown proposal={note} />
      </StorySection>
      <StorySection title="Bez místnosti" layout="column">
        <Shown proposal={{ ...note, room_id: null }} />
      </StorySection>
    </StoryPage>
  ),
};
