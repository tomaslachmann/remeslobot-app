import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { resetNativeSystem } from '@/testSupport/nativeMock';
import { approval, notice, proposalKinds as kinds, question } from '@/testSupport/proposalKinds';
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
const show = (proposal: OpenProposal, { state = idle, onOpenRoom = () => undefined, onChoose = () => undefined }: { state?: ProposalState; onOpenRoom?: (roomId: string) => void; onChoose?: (proposal: OpenProposal, choice: ProposalChoice) => void } = {}) =>
  renderNative(<ProposalCard proposal={proposal} state={state} arriving={false} onChoose={onChoose} onOpenRoom={onOpenRoom} />);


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
