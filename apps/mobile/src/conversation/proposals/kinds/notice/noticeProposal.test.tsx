import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { resetNativeSystem } from '@/testSupport/nativeMock';
import { buttonNamed, renderNative, tap, textsOf, unmountAll } from '@/testSupport/renderNative';
import { ProposalCard, type ProposalState } from '@/conversation/proposals/conversationProposals';
import type { CustomerMessage, OpenProposal, ProposalOf } from '@/conversation/proposals/proposalModule';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('@/testSupport/nativeMock')).svgMock);
vi.mock('@/ui/icon/Icon', async () => (await import('@/testSupport/nativeMock')).iconMock);

/** Neděle 8. 11. 2026 odpoledne v časovém pásmu telefonu. */
const NOW = new Date(2026, 10, 8, 16, 0);

beforeEach(() => {
  resetNativeSystem();
  vi.useFakeTimers({ toFake: ['Date'] });
  vi.setSystemTime(NOW);
});
afterEach(async () => {
  await unmountAll();
  vi.useRealTimers();
});

const idle: ProposalState = { busy: null, failure: null, outcome: null };

const BACK = 'Znovu píše zákazník.';
const STAMP = 'SMS dnes 11:02';
const received = { channel: 'sms', received_at: new Date(2026, 10, 8, 11, 2).toISOString() };

/** Oznámení z výpisu; `customer_message` jen když ho server pošle (jinak pole chybí, není `null`). */
const notice = (text: string, message?: CustomerMessage, references: Partial<Pick<ProposalOf<'notice'>, 'customer'>> = {}): OpenProposal => ({
  id: 'p-notice',
  type: 'notice',
  status: 'pending',
  payload: { text },
  appointments: [],
  answer_options: [{ acknowledged: true }],
  free_text_field: null,
  requires_signature: false,
  created_at: '2026-11-08T09:00:00Z',
  room_id: 'r-5',
  turn_id: null,
  ...references,
  ...(message ? { customer_message: message } : {}),
});

const show = (proposal: OpenProposal, onOpenRoom: (roomId: string) => void = () => undefined) =>
  renderNative(<ProposalCard proposal={proposal} state={idle} arriving={false} onChoose={() => undefined} onOpenRoom={onOpenRoom} />);

it('oznámení se zprávou zákazníka: nad kartou věta, v kartě kdo a co, pod ní odpověď', async () => {
  const card = await show(notice(BACK, { customer: 'Jana Nováková', customer_short: 'Nováková', text: 'Ozve se mi někdo?', truncated: false, ...received }));

  expect(textsOf(card)).toEqual(expect.arrayContaining([BACK, `Nováková · ${STAMP}`, '„Ozve se mi někdo?“', 'Dobře.']));
});

it('„Otevřít místnost“ zůstává a vede do místnosti návrhu', async () => {
  const opened = vi.fn();
  const card = await show(notice(BACK, { customer: 'Jana Nováková', text: 'Ozve se mi někdo?', truncated: false, ...received }), opened);

  await tap(buttonNamed(card, 'Otevřít místnost'));

  expect(opened).toHaveBeenCalledWith('r-5');
});

it('člověk bez jména: v kartě je jeho číslo', async () => {
  const person = { id: 'c-1', name: null, short_name: null, initial: null, name_forms: null, identifier: '+420 731 000 111' };
  const card = await show(notice(BACK, { customer: null, text: 'Kdy přijedete?', truncated: false, ...received }, { customer: person }));

  expect(textsOf(card)).toContain(`+420 731 000 111 · ${STAMP}`);
});

it('skryté číslo: karta řekne, že je skryté', async () => {
  const card = await show(notice(BACK, { customer: null, text: 'Vzkaz.', truncated: false, ...received }));

  expect(textsOf(card)).toContain(`Skryté číslo · ${STAMP}`);
});

it('zkrácená zpráva dostane tři tečky', async () => {
  const card = await show(notice(BACK, { customer: 'Jana Nováková', text: 'Dlouhá zpráva', truncated: true, ...received }));

  expect(textsOf(card)).toContain('„Dlouhá zpráva…“');
});

it('jiné oznámení bez zprávy zůstane jen tichou větou', async () => {
  const card = await show(notice('Horáková poslala novou poptávku.'));

  expect(textsOf(card).filter((text) => text === 'Horáková poslala novou poptávku.')).toHaveLength(1);
  expect(textsOf(card)).toContain('Dobře.');
  expect(textsOf(card).some((text) => text.includes(' · '))).toBe(false);
});

it('oznámení, které jen informuje (`informs_only`), je věta bez odpovědi „Dobře.“', async () => {
  const card = await show({ ...notice('Domluvila jsem termín.'), informs_only: true });

  expect(textsOf(card)).toContain('Domluvila jsem termín.');
  expect(textsOf(card)).not.toContain('Dobře.');
});
