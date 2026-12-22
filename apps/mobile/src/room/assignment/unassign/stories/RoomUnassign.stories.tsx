import type { Meta, StoryObj } from '@storybook/react-native';
import { useState } from 'react';
import type { RoomMessage } from '@/room/history/roomSource';
import { UnassignPanel } from '../UnassignPanel';
import type { ReturnableRoom, Unassignment } from '../unassignSource';
import { useRoomUnassign, type UnassignState, type UnassignStep } from '../useRoomUnassign';

const noop = () => undefined;
const ago = (minutes: number) => new Date(Date.now() - minutes * 60_000).toISOString();

const reply = (id: string, status: RoomMessage['status'], body: string, minutes: number): RoomMessage => ({
  id,
  author_kind: 'assistant',
  author_person_id: null,
  author_name: null,
  author_short_name: null,
  author_identifier: null,
  channel: 'sms',
  body,
  job_id: null,
  status,
  undo_until: null,
  created_at: ago(minutes),
});

const rooms: readonly ReturnableRoom[] = [
  { id: 'r-1', assigned_at: ago(50) },
  { id: 'r-2', assigned_at: ago(60 * 26) },
  { id: 'r-3', assigned_at: null },
];

const facts = (overrides: Partial<Unassignment> = {}): Unassignment => ({ room_id: 'r-1', target_room_id: 'r-jana', moved_count: 3, sent_messages: [], possibly_sent_messages: [], withdrawn_messages: [], ...overrides });

const everything = facts({
  sent_messages: [reply('m-1', 'delivered', 'Dobrý den, baterii vám vyměním ve čtvrtek dopoledne.', 45)],
  possibly_sent_messages: [reply('m-2', 'unknown', 'Hodí se vám 9:00?', 30)],
  withdrawn_messages: [reply('m-3', 'queued', 'Přivezu i nový sifon, ať to máte najednou.', 1)],
});

const confirming = (overrides: Partial<Extract<UnassignStep, { kind: 'confirm' }>> = {}): UnassignStep => ({ kind: 'confirm', roomId: 'r-1', preview: everything, failure: null, busy: false, ...overrides });

type Props = { step: UnassignStep | null };

/** Panel s listem v kroku `step`; bez kroku je list zavřený. */
function Panel({ step }: Props) {
  const unassign: UnassignState = { open: step !== null, step: step ?? { kind: 'choose' }, busy: false, show: noop, choose: noop, retry: noop, confirm: noop, close: noop, explainBusy: noop };

  return <UnassignPanel rooms={rooms} unassign={unassign} now={new Date()} openRoom={() => noop} />;
}

const meta = {
  title: 'Obrazovky/Místnost · vrácení přiřazení',
  component: Panel,
  parameters: { layout: 'fullscreen' },
  args: { step: null },
} satisfies Meta<typeof Panel>;

export default meta;

type Story = StoryObj<typeof meta>;

export const Closed: Story = { name: 'Tlačítko pod hlavičkou' };
export const Choosing: Story = { name: 'List · víc přiřazení', args: { step: { kind: 'choose' } } };
export const Loading: Story = { name: 'List · zjišťuju, co odešlo', args: { step: confirming({ preview: null }) } };
export const PreviewFailed: Story = { name: 'List · nepodařilo se zjistit', args: { step: confirming({ preview: null, failure: 'Nepodařilo se spojit se serverem. Zkus to znovu.' }) } };
export const Everything: Story = { name: 'Potvrzení · odešlo, možná odešlo, zastaví se', args: { step: confirming() } };
export const NothingSent: Story = { name: 'Potvrzení · nic neodešlo', args: { step: confirming({ preview: facts() }) } };
export const Sending: Story = { name: 'Potvrzení · odesílám', args: { step: confirming({ busy: true }) } };
export const Failed: Story = { name: 'Potvrzení · neprošlo', args: { step: confirming({ failure: 'Nepodařilo se spojit se serverem. Zkus to znovu.' }) } };
export const Done: Story = { name: 'Hotovo', args: { step: { kind: 'done', result: everything } } };
export const Gone: Story = { name: 'Už vráceno jinde', args: { step: { kind: 'gone', roomId: 'r-1' } } };

/** Vyzkoušej: potvrzení, chvíle odesílání a výsledek z paměti; zpráva mezitím stihla odejít. */
export const Try: Story = { name: 'Vyzkoušej', render: () => <Interactive /> };

const wait = async (result: Unassignment) => new Promise<Unassignment>((resolve) => setTimeout(() => resolve(result), 800));

function Interactive() {
  const [source] = useState(() => ({ preview: () => wait(everything), unassign: () => wait(facts({ sent_messages: [...everything.sent_messages, ...everything.withdrawn_messages], possibly_sent_messages: everything.possibly_sent_messages })) }));
  const unassign = useRoomUnassign(source, () => `story-key-${Math.random()}`, noop);

  return <UnassignPanel rooms={rooms.slice(0, 1)} unassign={unassign} now={new Date()} openRoom={() => noop} />;
}
