import type { Meta, StoryObj } from '@storybook/react-native';
import { useState } from 'react';
import { StoryPage, StorySection } from '@/ui/stories/StorySection';
import { ProposalCard, type ProposalState } from '@/conversation/proposals/conversationProposals';
import type { OpenProposal, ProposalOf } from '@/conversation/proposals/proposalModule';
import { proposalTexts } from '@/conversation/proposals/proposalTexts';
import { appointment, base } from './proposalSamples';

const { confirm } = proposalTexts.appointmentTime;

/** Čas podržení v době otázky, jak ho karta nese vedle nového času. */
const heldParts = [{ starts_at: '2026-11-11T10:00:00+01:00', ends_at: '2026-11-11T10:30:00+01:00' }];

/** Jiný čas, který Bára vybrala po „Jiný čas“ u podržení (#1073): čeká na potvrzení řemeslníka. */
const time: ProposalOf<'question'> = {
  ...base,
  id: 'p-time',
  type: 'question',
  payload: { kind: 'appointment_time', appointment_id: 'a-3', version: 4, parts: [{ starts_at: '2026-11-12T14:00:00+01:00', ends_at: '2026-11-12T14:30:00+01:00' }], held_parts: heldParts },
  appointments: [appointment('a-3', 'Eva Kučerová', 'Kučerová', '2026-11-11T10:00', '2026-11-11T10:30', 'Kuchyně')],
  answer_options: [{ option: 'confirm' }],
  free_text_field: 'text',
};

/** Práce na víc částí: nový čas má řádek na každou část. */
const timeInParts: ProposalOf<'question'> = {
  ...time,
  id: 'p-time-parts',
  payload: {
    kind: 'appointment_time',
    appointment_id: 'a-3',
    version: 4,
    parts: [
      { starts_at: '2026-11-12T08:00:00+01:00', ends_at: '2026-11-12T15:00:00+01:00' },
      { starts_at: '2026-11-13T08:00:00+01:00', ends_at: '2026-11-13T12:00:00+01:00' },
    ],
    held_parts: heldParts,
  },
};

/** Čas řekl řemeslník, ale cestu na něj podle výpočtu nestihne: karta jen upozorní (#143). */
const timeMissesTravel: ProposalOf<'question'> = {
  ...time,
  id: 'p-time-travel',
  payload: { kind: 'appointment_time', appointment_id: 'a-3', version: 4, parts: [{ starts_at: '2026-11-12T14:00:00+01:00', ends_at: '2026-11-12T14:30:00+01:00' }], held_parts: heldParts, misses_travel: true },
};

/** Podržený termín byl mezitím smazaný: výpis ho nepošle, nový čas zůstane vidět. */
const timeHeldGone: ProposalOf<'question'> = { ...time, id: 'p-time-gone', appointments: [] };

const idle: ProposalState = { busy: null, failure: null, outcome: null };
const noop = () => undefined;

const Shown = ({ proposal, state = idle }: { proposal: OpenProposal; state?: ProposalState }) => <ProposalCard proposal={proposal} state={state} arriving={false} onChoose={noop} onOpenRoom={noop} />;

const meta = { title: 'Rozhovor/Jiný čas od Báry', component: ProposalCard, args: { proposal: time, state: idle, arriving: false, onChoose: noop, onOpenRoom: noop } } satisfies Meta<typeof ProposalCard>;

export default meta;

type Story = StoryObj<typeof meta>;

/** Co karta ukazuje podle toho, co výpis nese (#1084). */
export const Contents: Story = {
  name: 'Obsah karty',
  render: () => (
    <StoryPage>
      <StorySection title="Čeká na potvrzení" layout="column">
        <Shown proposal={time} />
      </StorySection>
      <StorySection title="Práce na víc částí" layout="column">
        <Shown proposal={timeInParts} />
      </StorySection>
      <StorySection title="Čas od řemeslníka, cesta nevychází" layout="column">
        <Shown proposal={timeMissesTravel} />
      </StorySection>
      <StorySection title="Podržený termín mezitím smazaný" layout="column">
        <Shown proposal={timeHeldGone} />
      </StorySection>
      <StorySection title="S místností zákazníka" layout="column">
        <Shown proposal={{ ...time, room_id: 'r-1' }} />
      </StorySection>
    </StoryPage>
  ),
};

/** Stavy jedné karty: odesílá se, neprošlo, vyřízeno odsud, jiný telefon, nahrazená novou kartou po opravě. */
export const States: Story = {
  name: 'Stavy',
  render: () => (
    <StoryPage>
      <StorySection title="Odesílá se" layout="column">
        <Shown proposal={time} state={{ ...idle, busy: confirm }} />
      </StorySection>
      <StorySection title="Neprošlo · ťuknutí to zkusí znovu" layout="column">
        <Shown proposal={time} state={{ ...idle, failure: 'Nepodařilo se spojit se serverem. Zkus to znovu.' }} />
      </StorySection>
      <StorySection title="Potvrzeno odsud" layout="column">
        <Shown proposal={time} state={{ ...idle, outcome: proposalTexts.answered(confirm) }} />
      </StorySection>
      <StorySection title="Vyřídil to jiný telefon" layout="column">
        <Shown proposal={time} state={{ ...idle, outcome: proposalTexts.alreadyDecided }} />
      </StorySection>
      <StorySection title="Nahrazená novou kartou" layout="column">
        <Shown proposal={time} state={{ ...idle, outcome: proposalTexts.replaced }} />
        <Shown proposal={{ ...timeInParts, id: 'p-time-next' }} />
      </StorySection>
    </StoryPage>
  ),
};

/** Ťukni na Potvrdit: karta se složí do stopy. */
export const Try: Story = { name: 'Vyzkoušej', render: () => <Interactive /> };

function Interactive() {
  const [state, setState] = useState(idle);

  return (
    <StoryPage>
      <ProposalCard proposal={time} state={state} arriving onChoose={(_, { label }) => setState({ ...idle, outcome: proposalTexts.answered(label) })} onOpenRoom={noop} />
    </StoryPage>
  );
}
