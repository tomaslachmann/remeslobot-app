import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { resetNativeSystem } from '@/testSupport/nativeMock';
import { buttonNamed, renderNative, tap, textsOf, unmountAll, visibleToReaderOf } from '@/testSupport/renderNative';
import { ProposalCard, type ProposalState } from './conversationProposals';
import type { OpenProposal, ProposalChoice } from './proposalModule';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('@/testSupport/nativeMock')).svgMock);
vi.mock('@/ui/icon/Icon', async () => (await import('@/testSupport/nativeMock')).iconMock);

beforeEach(() => resetNativeSystem());
afterEach(unmountAll);

const OPEN_ROOM = 'Otevřít místnost';
const idle: ProposalState = { busy: null, failure: null, outcome: null };
const base = { status: 'pending', free_text_field: null, requires_signature: false, created_at: '2026-11-08T09:00:00Z', turn_id: null, appointments: [] as OpenProposal['appointments'] } as const;

/** Po jednom z každého druhu, který registr zná: tichá karta, otázka větou bez karty, karta schválení. */
const notice = (room_id: string | null): OpenProposal => ({ ...base, room_id, id: 'p-notice', type: 'notice', payload: { text: 'Zákazník se znovu ozval.' }, answer_options: [{ acknowledged: true }] });
const question = (room_id: string | null): OpenProposal => ({ ...base, room_id, id: 'p-question', type: 'question', payload: { kind: 'text', text: 'Dám mu devět, nebo čtyři?', options: ['V devět.', 'Ve čtyři.'] }, answer_options: [{ option: 'V devět.' }, { option: 'Ve čtyři.' }] });
const approval = (room_id: string | null): OpenProposal => ({
  ...base,
  room_id,
  id: 'p-approval',
  type: 'approval',
  payload: { command: { type: 'customer_reply', input: { reply: { text: 'Dobrý den, přijedu ve čtvrtek.' } } }, text: 'Pošlu mu tohle?' },
  answer_options: [{ decision: 'approve' }, { decision: 'decline' }],
});

const show = (proposal: OpenProposal, { state = idle, onOpenRoom = () => undefined, onChoose = () => undefined }: { state?: ProposalState; onOpenRoom?: (roomId: string) => void; onChoose?: (proposal: OpenProposal, choice: ProposalChoice) => void } = {}) =>
  renderNative(<ProposalCard proposal={proposal} state={state} arriving={false} onChoose={onChoose} onOpenRoom={onOpenRoom} />);

const kinds = [
  ['oznámení', notice],
  ['otázka větou', question],
  ['schválení', approval],
] as const;

it.each(kinds)('%s s místností: ťuknutí otevře právě tu místnost a nic neodpoví', async (_kind, proposal) => {
  const onOpenRoom = vi.fn<(roomId: string) => void>();
  const onChoose = vi.fn<(proposal: OpenProposal, choice: ProposalChoice) => void>();
  const card = await show(proposal('r-7'), { onOpenRoom, onChoose });

  await tap(buttonNamed(card, OPEN_ROOM));

  expect(onOpenRoom).toHaveBeenCalledExactlyOnceWith('r-7');
  expect(onChoose).not.toHaveBeenCalled();
});

it.each(kinds)('%s bez místnosti (`room_id: null`) volbu nemá', async (_kind, proposal) => {
  const card = await show(proposal(null));

  expect(buttonNamed(card, OPEN_ROOM)).toBeUndefined();
  expect(textsOf(card)).not.toContain(OPEN_ROOM);
});

it('čtečka najde volbu jako tlačítko až za odpověďmi, ve stejném pořadí jako oko', async () => {
  const card = await show(approval('r-7'));
  const buttons = visibleToReaderOf(card).filter((node) => node.props.accessibilityRole === 'button').map((node) => node.props.accessibilityLabel);

  expect(buttons).toEqual(['Schválit', 'Ještě ne.', OPEN_ROOM]);
});

it('během odesílání odpovědi jsou odpovědi zamčené, ale místnost jde otevřít: nic nečeká', async () => {
  const onOpenRoom = vi.fn<(roomId: string) => void>();
  const card = await show(question('r-7'), { state: { ...idle, busy: 'V devět.' }, onOpenRoom });

  expect(buttonNamed(card, 'Ve čtyři.')?.props.accessibilityState.disabled).toBe(true);
  expect(buttonNamed(card, OPEN_ROOM)?.props.accessibilityState.disabled).toBe(false);
  await tap(buttonNamed(card, OPEN_ROOM));

  expect(onOpenRoom).toHaveBeenCalledExactlyOnceWith('r-7');
});

it('vyřízený návrh se složí do stopy a volba s ním zmizí', async () => {
  const card = await show(question('r-7'), { state: { ...idle, outcome: 'Tvoje odpověď: V devět.' } });

  expect(textsOf(card)).toEqual(['Tvoje odpověď: V devět.']);
});

it('odpovědi jsou dál odpověďmi: pod tichou kartou zůstane „Dobře.“ vedle volby místnosti', async () => {
  const onChoose = vi.fn<(proposal: OpenProposal, choice: ProposalChoice) => void>();
  const card = await show(notice('r-7'), { onChoose });

  await tap(buttonNamed(card, 'Dobře.'));

  expect(onChoose.mock.calls.map(([, { label }]) => label)).toEqual(['Dobře.']);
});
