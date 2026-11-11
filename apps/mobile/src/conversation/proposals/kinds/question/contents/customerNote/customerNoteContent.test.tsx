import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { resetNativeSystem } from '@/testSupport/nativeMock';
import { renderNative, textsOf, unmountAll, visibleToReaderOf } from '@/testSupport/renderNative';
import { ProposalCard } from '@/conversation/proposals/conversationProposals';
import type { OpenProposal } from '@/conversation/proposals/proposalModule';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('@/testSupport/nativeMock')).svgMock);
vi.mock('@/ui/icon/Icon', async () => (await import('@/testSupport/nativeMock')).iconMock);

beforeEach(() => resetNativeSystem());
afterEach(unmountAll);

type Customer = NonNullable<OpenProposal['customer']>;

const SENTENCE = 'Zákazník chce, ať si tohle pamatuju. Zapamatovat, nebo zahodit?';
const QUOTE = '„Zvonit dvakrát, máme psa.“';

const OWNER_ONLY = 'Je to o penězích, zapamatuju si to jen pro majitele.';

const person: Customer = { id: 'p-1', name: 'Jana Horáková', short_name: 'Horáková', initial: 'H', name_forms: null, identifier: '+420603118427' };

const note = (room: string | null, customer?: Customer, aboutMoney: { about_money?: boolean } = { about_money: false }): OpenProposal => ({
  id: 'p-note',
  type: 'question',
  status: 'pending',
  payload: { kind: 'customer_note', text: 'Zvonit dvakrát, máme psa.', ...aboutMoney },
  appointments: [],
  answer_options: [{ option: 'remember' }, { option: 'discard' }],
  free_text_field: 'text',
  requires_signature: false,
  created_at: '2026-11-06T09:00:00Z',
  room_id: room,
  turn_id: null,
  ...(customer ? { customer } : {}),
});

const show = (proposal: OpenProposal) => renderNative(<ProposalCard proposal={proposal} state={{ busy: null, failure: null, outcome: null }} arriving={false} onChoose={() => undefined} onOpenRoom={() => undefined} />);

it.each([
  ['známý zákazník krátkým jménem', person, 'Horáková'],
  ['bez krátkého jména celým', { ...person, short_name: null }, 'Jana Horáková'],
  ['jen identifikátor', { ...person, name: null, short_name: null, initial: null }, '+420603118427'],
])('v hlavičce je, kdo to řekl: %s', async (_case, customer, who) => {
  const card = await show(note('r-1', customer));

  expect(textsOf(card).slice(0, 2)).toEqual([SENTENCE, who]);
  expect(textsOf(card)).toContain(QUOTE);
  expect(textsOf(card)).not.toContain('Od zákazníka');
});

it('místnost bez člověka: neznámý ze skrytého čísla', async () => {
  const card = await show(note('r-1'));

  expect(textsOf(card).slice(0, 2)).toEqual([SENTENCE, 'Skryté číslo']);
});

it('bez `room_id` zůstane obecný popisek', async () => {
  const card = await show(note(null));

  expect(textsOf(card).slice(0, 2)).toEqual([SENTENCE, 'Od zákazníka']);
});

it.each([
  ['o penězích', { about_money: true }],
  // Poznámka položená před #989 příznak nemá; jako na serveru je o penězích.
  ['bez příznaku', {}],
])('poznámka %s: pod větou otázky řekne, že si to Bára zapamatuje jen pro majitele, a čtečka to přečte', async (_case, aboutMoney) => {
  const card = await show(note('r-1', person, aboutMoney));

  expect(textsOf(card).slice(0, 3)).toEqual([SENTENCE, OWNER_ONLY, 'Horáková']);
  expect(visibleToReaderOf(card).some((node) => node.type === 'Text' && node.children.includes(OWNER_ONLY))).toBe(true);
});

it('běžná poznámka (`about_money: false`) větu o majiteli nemá', async () => {
  const card = await show(note('r-1', person));

  expect(textsOf(card)).not.toContain(OWNER_ONLY);
});
