import type { Meta, StoryObj } from '@storybook/react-native';
import { StoryPage, StorySection } from '@/ui/stories/StorySection';
import { ProposalCard, type ProposalState } from '@/conversation/proposals/conversationProposals';
import type { OpenProposal, ProposalOf } from '@/conversation/proposals/proposalModule';

const horakova: NonNullable<OpenProposal['customer']> = { id: '0192f0c1-7a3e-7000-8000-000000000003', name: 'Jana Horáková', short_name: 'Horáková', initial: 'H', name_forms: null, identifier: '+420603118427' };

const note: ProposalOf<'question'> = {
  id: 'p-note',
  type: 'question',
  status: 'pending',
  payload: { kind: 'customer_note', text: 'Zvonit dvakrát, máme psa. Klíče jsou u sousedky v přízemí, kdybychom nebyli doma.' },
  appointments: [],
  answer_options: [{ option: 'remember' }, { option: 'discard' }],
  free_text_field: 'text',
  requires_signature: false,
  created_at: '2026-11-07T09:00:00Z',
  room_id: 'r-1',
  turn_id: null,
};

const idle: ProposalState = { busy: null, failure: null, outcome: null };
const noop = () => undefined;

const Shown = ({ proposal }: { proposal: ProposalOf<'question'> }) => <ProposalCard proposal={proposal} state={idle} arriving={false} onChoose={noop} onOpenRoom={noop} />;

const meta = { title: 'Rozhovor/Poznámka od zákazníka', component: ProposalCard, args: { proposal: note, state: idle, arriving: false, onChoose: noop, onOpenRoom: noop } } satisfies Meta<typeof ProposalCard>;

export default meta;

type Story = StoryObj<typeof meta>;

/** Kdo to řekl (20a): jméno stojí samo, nic se neskloňuje; bez místnosti obecný popisek. */
export const Cards: Story = {
  name: 'Karty',
  render: () => (
    <StoryPage>
      <StorySection title="Známý zákazník" layout="column">
        <Shown proposal={{ ...note, customer: horakova }} />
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
