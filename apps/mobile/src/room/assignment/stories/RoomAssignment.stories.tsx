import type { Meta, StoryObj } from '@storybook/react-native';
import { useState } from 'react';
import { StoryPage, StorySection } from '@/ui/stories/StorySection';
import { AssignmentPanel } from '../AssignmentPanel';
import { NEW_PERSON, useRoomAssignment, type AssignmentState } from '../useRoomAssignment';
import { assignmentOf, memoryAssignment, people, unansweredMessage } from './assignmentSamples';

const noop = () => undefined;

/** Stav volby přiřazení bez hooku: list zavřený, nic neběží. */
const state = (overrides: Partial<AssignmentState> = {}): AssignmentState => ({
  open: false,
  people: null,
  hasMore: false,
  loadingPeople: false,
  peopleFailure: null,
  name: '',
  canCreate: false,
  busy: null,
  failure: null,
  conflict: null,
  assigned: null,
  show: noop,
  close: noop,
  more: noop,
  retryPeople: noop,
  choose: noop,
  changeName: noop,
  create: noop,
  dismiss: noop,
  dismissConflict: noop,
  ...overrides,
});

const opened = (overrides: Partial<AssignmentState>) => state({ open: true, people, ...overrides });

type Props = { assignment: AssignmentState };

const Panel = ({ assignment }: Props) => <AssignmentPanel unassigned assignment={assignment} now={new Date()} />;

const meta = {
  title: 'Obrazovky/Místnost · přiřazení člověka',
  component: Panel,
  parameters: { layout: 'fullscreen' },
  args: { assignment: state() },
} satisfies Meta<typeof Panel>;

export default meta;

type Story = StoryObj<typeof meta>;

/** Místnost bez člověka (#477): věta a „Přiřadit člověka“ pod hlavičkou. */
export const Prompt: Story = { name: 'Místnost bez člověka' };
export const Loading: Story = { name: 'List · načítám lidi', args: { assignment: state({ open: true, loadingPeople: true }) } };
export const People: Story = { name: 'List · lidé firmy', args: { assignment: opened({}) } };
export const MorePeople: Story = { name: 'List · další stránka lidí', args: { assignment: opened({ hasMore: true }) } };
export const NoPeople: Story = { name: 'List · nikdo ve firmě', args: { assignment: opened({ people: [] }) } };
export const PeopleFailed: Story = { name: 'List · lidi se nenačetli', args: { assignment: state({ open: true, peopleFailure: 'Nepodařilo se spojit se serverem. Zkus to znovu.' }) } };
export const Assigning: Story = { name: 'List · přiřazuju vybranému', args: { assignment: opened({ busy: 'p-horakova' }) } };
export const Typed: Story = { name: 'List · jméno nového vyplněné', args: { assignment: opened({ name: 'Eva Kučerová', canCreate: true }) } };
export const Creating: Story = { name: 'List · zakládám nového', args: { assignment: opened({ name: 'Eva Kučerová', busy: NEW_PERSON }) } };
export const Failed: Story = { name: 'List · přiřazení neprošlo', args: { assignment: opened({ failure: 'Tato místnost už má přiřazeného člověka.' }) } };

/** Souběh: místnost mezitím přiřadil někdo jiný, po načtení má člověka; věta serveru zůstane, dokud ji řemeslník neodklepne. */
export const Conflict: Story = {
  name: 'Místnost mezitím přiřazena jinde',
  render: () => <AssignmentPanel unassigned={false} assignment={state({ conflict: 'Tato místnost už má přiřazeného člověka.' })} now={new Date()} />,
};

/** Co Bára řekne hned po přiřazení: kolik zpráv přibylo a které zůstaly bez odpovědi. */
export const Reports: Story = {
  name: 'Věta po přiřazení',
  render: () => {
    const shown = (name: string, result: Parameters<typeof assignmentOf>) => <Panel assignment={state({ assigned: { name, result: assignmentOf(...result) } })} />;

    return (
      <StoryPage>
        <StorySection title="Víc zpráv, dvě bez odpovědi" layout="column">
          {shown('Jana Horáková', [5, [unansweredMessage('u1', 'Kape mi baterie v koupelně, kdy byste mohl?', 90), unansweredMessage('u2', 'Ozvete se dnes?', 20)]])}
        </StorySection>
        <StorySection title="Víc zpráv, jedna bez odpovědi" layout="column">
          {shown('Petr Dvořák', [3, [unansweredMessage('u3', 'Jde to i v sobotu?', 15)]])}
        </StorySection>
        <StorySection title="Jedna zpráva, všechny zodpovězené" layout="column">
          {shown('+420 603 118 427', [1, []])}
        </StorySection>
        <StorySection title="Žádná zpráva nepřibyla" layout="column">
          {shown('Eva Kučerová', [0, []])}
        </StorySection>
      </StoryPage>
    );
  },
};

/** Vyzkoušej: list se otevře, ťuknutí na člověka nebo založení nového přiřadí v paměti. */
export const Try: Story = { name: 'Vyzkoušej', render: () => <Interactive /> };

function Interactive() {
  const [source] = useState(() => memoryAssignment());
  const assignment = useRoomAssignment(source, () => `story-key-${Math.random()}`, noop);

  return <Panel assignment={assignment} />;
}
