import type { Meta, StoryObj } from '@storybook/react-native';
import { useState } from 'react';
import { StoryPage, StorySection } from '@/ui/stories/StorySection';
import { ProposalCard, type ProposalState } from '@/conversation/proposals/conversationProposals';
import type { ProposalOf } from '@/conversation/proposals/proposalModule';
import { proposalTexts } from '@/conversation/proposals/proposalTexts';
import { AttachedCard } from '@/conversation/proposals/reply/AttachedCard';
import { appointment, base } from './proposalSamples';

const part = { starts_at: '2026-11-12T14:00:00+01:00', ends_at: '2026-11-12T14:30:00+01:00' };
const heldPart = { starts_at: '2026-11-11T10:00:00+01:00', ends_at: '2026-11-11T10:30:00+01:00' };

/** Čas od Báry: Potvrdit, nebo oprava vlastními slovy z lišty po připnutí karty. */
const time: ProposalOf<'question'> = {
  ...base,
  id: 'p-time',
  type: 'question',
  payload: { kind: 'appointment_time', appointment_id: 'a-3', version: 4, parts: [part], held_parts: [heldPart] },
  appointments: [appointment('a-3', 'Eva Kučerová', 'Kučerová', '2026-11-11T10:00', '2026-11-11T10:30', 'Kuchyně')],
  answer_options: [{ option: 'confirm' }],
  free_text_field: 'text',
};

const WORDS = 'Radši v pátek v osm ráno.';
const idle: ProposalState = { busy: null, failure: null, outcome: null };
const noop = () => undefined;

const meta = { title: 'Rozhovor/Odpověď na připnutou kartu', component: ProposalCard, args: { proposal: time, state: idle, arriving: false, onChoose: noop, onOpenRoom: noop } } satisfies Meta<typeof ProposalCard>;

export default meta;

type Story = StoryObj<typeof meta>;

/** Stavy připnutí karty k liště (7j, #1084); pod kartou proužek, který stojí nad lištou. */
export const States: Story = {
  name: 'Stavy',
  render: () => (
    <StoryPage>
      <StorySection title="Jde připnout" layout="column">
        <ProposalCard proposal={time} state={idle} arriving={false} onChoose={noop} onOpenRoom={noop} reply={{ attached: false, onToggle: noop }} />
      </StorySection>
      <StorySection title="Připnutá · nad lištou proužek" layout="column">
        <ProposalCard proposal={time} state={idle} arriving={false} onChoose={noop} onOpenRoom={noop} reply={{ attached: true, onToggle: noop }} />
        <AttachedCard onDetach={noop} />
      </StorySection>
      <StorySection title="Vlastní slova odcházejí" layout="column">
        <ProposalCard proposal={time} state={{ ...idle, busy: WORDS }} arriving={false} onChoose={noop} onOpenRoom={noop} reply={{ attached: true, onToggle: noop }} />
        <AttachedCard onDetach={noop} />
      </StorySection>
      <StorySection title="Neprošlo · text se vrátil do lišty" layout="column">
        <ProposalCard
          proposal={time}
          state={{ ...idle, failure: 'Nepodařilo se spojit se serverem. Zkus to znovu.' }}
          arriving={false}
          onChoose={noop}
          onOpenRoom={noop}
          reply={{ attached: true, onToggle: noop }}
        />
        <AttachedCard onDetach={noop} />
      </StorySection>
      <StorySection title="Odesláno · stopa s vlastními slovy" layout="column">
        <ProposalCard proposal={time} state={{ ...idle, outcome: proposalTexts.answered(WORDS) }} arriving={false} onChoose={noop} onOpenRoom={noop} />
      </StorySection>
      <StorySection title="Server vlastní slova nebere · připnout nejde" layout="column">
        <ProposalCard proposal={{ ...time, free_text_field: null }} state={idle} arriving={false} onChoose={noop} onOpenRoom={noop} reply={{ attached: false, onToggle: noop }} />
      </StorySection>
    </StoryPage>
  ),
};

/** Ťukni na kartu: připne se a objeví se proužek; křížek nebo druhé ťuknutí ji pustí. */
export const Try: Story = { name: 'Vyzkoušej', render: () => <Interactive /> };

function Interactive() {
  const [attached, setAttached] = useState(false);

  return (
    <StoryPage>
      <ProposalCard proposal={time} state={idle} arriving={false} onChoose={noop} onOpenRoom={noop} reply={{ attached, onToggle: () => setAttached(!attached) }} />
      {attached ? <AttachedCard onDetach={() => setAttached(false)} /> : null}
    </StoryPage>
  );
}
