import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { resetNativeSystem } from '@/testSupport/nativeMock';
import { buttonNamed, renderNative, tap, textsOf, unmountAll } from '@/testSupport/renderNative';
import { ProposalCard } from '@/conversation/proposals/conversationProposals';
import type { OpenProposal, ProposalChoice } from '@/conversation/proposals/proposalModule';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('@/testSupport/nativeMock')).svgMock);
vi.mock('@/ui/icon/Icon', async () => (await import('@/testSupport/nativeMock')).iconMock);

beforeEach(() => resetNativeSystem());
afterEach(unmountAll);

const CHANGE = 'Příště zákazníkům řeknu, že maluješ jen po svých podlahách.';

const offer: OpenProposal = {
  id: 'p-learning',
  type: 'question',
  status: 'pending',
  payload: {
    kind: 'learning',
    change: CHANGE,
    rule_kind: 'free',
    sentence: 'Malování neděláme, jen podlahy.',
    scopes: [{ scope_type: 'company', label: 'celá firma' }, { scope_type: 'person', scope_id: 'p-1', label: 'Jan Novák' }],
    evidence: ['proposals/0193a0f2-0000-7000-8000-000000000001'],
  },
  appointments: [],
  answer_options: [{ option: 'company' }, { option: 'person' }, { option: 'discard' }],
  free_text_field: 'text',
  requires_signature: false,
  created_at: '2026-11-21T09:00:00Z',
  room_id: null,
  turn_id: null,
};

const show = (onChoose: (proposal: OpenProposal, choice: ProposalChoice) => void = () => undefined, proposal: OpenProposal = offer) =>
  renderNative(<ProposalCard proposal={proposal} state={{ busy: null, failure: null, outcome: null }} arriving={false} onChoose={onChoose} onOpenRoom={() => undefined} />);

it('nabídka: věta, co se změní, s otázkou, pod ní dohoda a volby rozsahů s „Ne“', async () => {
  const card = await show();

  expect(textsOf(card)).toEqual([`${CHANGE} Mám si to pamatovat pro příště?`, 'Dohoda: „Malování neděláme, jen podlahy.“', 'celá firma', 'Jan Novák', 'Ne']);
  for (const label of ['celá firma', 'Jan Novák', 'Ne']) expect(buttonNamed(card, label)?.props.accessibilityRole).toBe('button');
});

it('ťuknutí na rozsah vybere ten rozsah', async () => {
  const onChoose = vi.fn<(proposal: OpenProposal, choice: ProposalChoice) => void>();
  const card = await show(onChoose);
  await tap(buttonNamed(card, 'Jan Novák'));

  expect(onChoose).toHaveBeenCalledOnce();
  expect(onChoose.mock.calls[0]?.[1].label).toBe('Jan Novák');
});

it('nabídka s nahrazením řekne, kterou platnou dohodu volba ukončí', async () => {
  const card = await show(undefined, { ...offer, payload: { ...offer.payload, kind: 'learning', rule_kind: 'tone', sentence: 'Zákazníkům vykej.', replaces: { rule_id: 'r-1', sentence: 'Zákazníkům tykej.' } } } as OpenProposal);

  expect(textsOf(card).slice(0, 2)).toEqual([`${CHANGE} Nahradí dohodu „Zákazníkům tykej.“ Mám si to pamatovat pro příště?`, 'Dohoda: „Zákazníkům vykej.“']);
});
