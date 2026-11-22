import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { resetNativeSystem } from '@/testSupport/nativeMock';
import { buttonNamed, renderNative, tap, unmountAll } from '@/testSupport/renderNative';
import { faceOf, ProposalCard, type ProposalState } from '@/conversation/proposals/conversationProposals';
import type { OpenProposal, ProposalChoice, ProposalTarget } from '@/conversation/proposals/proposalModule';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('@/testSupport/nativeMock')).svgMock);
vi.mock('@/ui/icon/Icon', async () => (await import('@/testSupport/nativeMock')).iconMock);

beforeEach(() => resetNativeSystem());
afterEach(unmountAll);

const idle: ProposalState = { busy: null, failure: null, outcome: null };

const request: OpenProposal = {
  status: 'pending',
  free_text_field: 'text',
  requires_signature: false,
  created_at: '2026-11-06T09:00:00Z',
  room_id: null,
  turn_id: null,
  id: 'p-request',
  type: 'question',
  payload: { kind: 'appointment_request', appointment_id: 'a-1', version: 3 },
  appointments: [],
  answer_options: [{ option: 'confirm' }, { option: 'propose' }, { option: 'decline' }],
};

type OnChoose = (proposal: OpenProposal, choice: ProposalChoice) => void;

const key = { 'Idempotency-Key': 'k-1' } as Parameters<ProposalTarget['answer']>[1];

const showCard = (onChoose: OnChoose, state: ProposalState = idle) => renderNative(<ProposalCard proposal={request} state={state} arriving={false} onChoose={onChoose} onOpenRoom={() => undefined} />);

it('žádost o termín má jedno schválení Potvrdit a odpovědi Jiný čas a Odmítnout', () => {
  const face = faceOf(request);

  expect(face?.approval?.label).toBe('Potvrdit');
  expect(face?.replies.map(({ label }) => label)).toEqual(['Jiný čas', 'Odmítnout']);
});

it.each([
  ['Potvrdit', 'confirm'],
  ['Jiný čas', 'propose'],
  ['Odmítnout', 'decline'],
])('„%s“ je tlačítko a odešle možnost %s přesně tak, jak přišla z výpisu', async (label, option) => {
  const onChoose = vi.fn<OnChoose>();
  const answer = vi.fn<ProposalTarget['answer']>(async () => undefined);

  const card = await showCard(onChoose);
  expect(buttonNamed(card, label)?.props.accessibilityRole).toBe('button');
  await tap(buttonNamed(card, label));
  await onChoose.mock.calls[0]?.[1].send({ answer, confirmCancel: async () => undefined }, key);

  expect(onChoose).toHaveBeenCalledTimes(1);
  expect(answer).toHaveBeenCalledWith({ option }, key);
});

it('dokud odchází „Jiný čas“, nejde ťuknout na nic dalšího a čtečka volby pozná jako neaktivní', async () => {
  const onChoose = vi.fn<OnChoose>();

  const card = await showCard(onChoose, { ...idle, busy: 'Jiný čas' });
  for (const label of ['Potvrdit', 'Jiný čas', 'Odmítnout']) {
    expect(buttonNamed(card, label)?.props.accessibilityState.disabled).toBe(true);
    await tap(buttonNamed(card, label));
  }

  expect(onChoose).not.toHaveBeenCalled();
});
