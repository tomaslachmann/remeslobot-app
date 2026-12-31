import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { resetNativeSystem } from '@/testSupport/nativeMock';
import { buttonNamed, byLabel, readableOf, renderNative, tap, textsOf, unmountAll } from '@/testSupport/renderNative';
import { faceOf, ProposalCard, type ProposalState } from '@/conversation/proposals/conversationProposals';
import type { OpenProposal, ProposalAnswer, ProposalChoice } from '@/conversation/proposals/proposalModule';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('@/testSupport/nativeMock')).svgMock);
vi.mock('@/ui/icon/Icon', async () => (await import('@/testSupport/nativeMock')).iconMock);

/*
 * Karta s víc dohodami z jedné věty (#2538): „Potvrdit · Upravit · Ne“, po „Upravit“ zaškrtávátka a „Potvrdit vybrané“.
 * Věty i to, kdy upozornění platí, jsou ze serveru.
 */

beforeEach(() => resetNativeSystem());
afterEach(unmountAll);

const PREPARE = 'Každý měsíc připravím podklady pro účetní.';
const REPLACES = 'Nahradí dosavadní dohodu „Podklady pro účetní nechystej.“';
const SEND = 'Balík jí pošlu bez tvého potvrzení.';
const INFORM = 'Ozvu se ti jen tehdy, když balík nepůjde odeslat, nedorazí nebo v něm bude něco chybět.';
const NOTHING = 'Teď je příprava vypnutá, takže sama nic neudělám.';

const input = {
  parts: [
    { says: PREPARE, details: [REPLACES], holds: false },
    { says: SEND, details: [], holds: false },
    { says: INFORM, details: [], holds: false },
  ],
  notes: [{ text: NOTHING, with: [1], without: [0] }],
  basis: 'otisk',
} as unknown as ProposalAnswer;

const TEXT = `Mám se tím řídit?\n• ${PREPARE} ${REPLACES}\n• ${SEND}\n• ${INFORM}`;

const cardOf = (changed: ProposalAnswer = input, chosen: readonly number[] = [0, 1, 2], extra: Partial<OpenProposal> = {}) =>
  ({
    id: 'p-1',
    type: 'approval',
    status: 'pending',
    payload: { text: TEXT, command: { type: 'agree_rules', input: changed } },
    answer_options: [{ decision: 'approve', parts: [...chosen] }, { decision: 'decline' }],
    appointments: [],
    free_text_field: 'text',
    requires_signature: false,
    created_at: '2026-12-31T09:00:00Z',
    room_id: null,
    turn_id: null,
    ...extra,
  }) as OpenProposal;

const idle: ProposalState = { busy: null, failure: null, outcome: null };

async function show(proposal: OpenProposal) {
  const sent: { readonly answer: ProposalAnswer; readonly options: unknown }[] = [];
  const choose = (_: OpenProposal, choice: ProposalChoice) =>
    void choice.send({ answer: async (answer, _key, options) => void sent.push({ answer, options }), confirmCancel: async () => undefined }, { 'Idempotency-Key': 'k' });
  const card = await renderNative(<ProposalCard proposal={proposal} state={idle} arriving={false} onChoose={choose} onOpenRoom={() => undefined} />);

  return { card, sent };
}

type Card = Awaited<ReturnType<typeof show>>['card'];
const boxes = (card: Card) => readableOf(card).filter((node) => node.props.accessibilityRole === 'checkbox').map((node) => node.props.accessibilityState.checked);
const has = (card: Card, text: string) => textsOf(card).some((shown) => shown.includes(text));

it('každá dohoda má svůj řádek i s tím, co nahradí, a karta se potvrdí celá jedním ťuknutím', async () => {
  const { card, sent } = await show(cardOf());

  expect(textsOf(card)).toEqual(expect.arrayContaining(['Mám se tím řídit?', PREPARE, REPLACES, SEND, INFORM]));
  expect(has(card, '•')).toBe(false);
  expect(boxes(card)).toEqual([]);
  expect(faceOf(cardOf())?.replies.map(({ label }) => label)).toEqual(['Ne']);

  await tap(buttonNamed(card, 'Potvrdit'));

  expect(sent).toEqual([{ answer: { decision: 'approve', parts: [0, 1, 2] }, options: undefined }]);
});

it('„Upravit“ nic nepošle, jen ukáže zaškrtávátka; „Potvrdit vybrané“ pošle vybrané v pořadí karty', async () => {
  const { card, sent } = await show(cardOf());

  await tap(buttonNamed(card, 'Upravit'));
  expect(sent).toEqual([]);
  expect(boxes(card)).toEqual([true, true, true]);
  expect(buttonNamed(card, 'Upravit')).toBeUndefined();

  await tap(byLabel(card, `${PREPARE}, ${REPLACES}`));
  await tap(byLabel(card, INFORM));
  await tap(byLabel(card, `${PREPARE}, ${REPLACES}`));
  expect(boxes(card)).toEqual([true, true, false]);

  await tap(buttonNamed(card, 'Potvrdit vybrané'));
  expect(sent.map(({ answer }) => answer)).toEqual([{ decision: 'approve', parts: [0, 1] }]);
});

it('co bez čeho nic neudělá, karta řekne hned po odškrtnutí a po vrácení zase ne', async () => {
  const { card } = await show(cardOf());
  expect(has(card, NOTHING)).toBe(false);

  await tap(buttonNamed(card, 'Upravit'));
  await tap(byLabel(card, `${PREPARE}, ${REPLACES}`));
  expect(has(card, NOTHING)).toBe(true);

  await tap(byLabel(card, `${PREPARE}, ${REPLACES}`));
  expect(has(card, NOTHING)).toBe(false);
});

it('bez jediné vybrané dohody potvrdit nejde a čtečka řekne proč; „Ne“ jde', async () => {
  const { card, sent } = await show(cardOf());
  await tap(buttonNamed(card, 'Upravit'));
  for (const label of [`${PREPARE}, ${REPLACES}`, SEND, INFORM]) await tap(byLabel(card, label));

  await tap(buttonNamed(card, 'Potvrdit vybrané'));
  expect(sent).toEqual([]);
  expect(buttonNamed(card, 'Potvrdit vybrané')?.props.accessibilityHint).toBe('Nic není vybrané.');

  await tap(buttonNamed(card, 'Ne'));
  expect(sent.map(({ answer }) => answer)).toEqual([{ decision: 'decline' }]);
});

it('dohoda, která už platí, má štítek a vybírat se nedá; z jediné zbylé se nevybírá', async () => {
  const held = { ...input, parts: [{ says: PREPARE, details: [], holds: true }, { says: SEND, details: [], holds: false }, { says: INFORM, details: [], holds: false }] } as unknown as ProposalAnswer;
  const { card } = await show(cardOf(held, [1, 2]));
  expect(byLabel(card, `${PREPARE}, už platí`)).toBeDefined();
  await tap(buttonNamed(card, 'Upravit'));
  expect(boxes(card)).toEqual([true, true]);

  const single = await show(cardOf(held, [2]));
  expect(buttonNamed(single.card, 'Upravit')).toBeUndefined();
});

it('karta s podpisem podepíše i vybrané části', async () => {
  const { card, sent } = await show(cardOf(input, [0, 1, 2], { requires_signature: true }));
  await tap(buttonNamed(card, 'Upravit'));
  await tap(byLabel(card, INFORM));
  await tap(buttonNamed(card, 'Potvrdit vybrané'));

  expect(sent).toEqual([{ answer: { decision: 'approve', parts: [0, 1] }, options: { signed: true } }]);
});

it.each([
  ['části', { ...input, parts: [{ says: PREPARE }] }],
  ['upozornění', { ...input, notes: [{ text: NOTHING }] }],
  ['upozornění úplně', { parts: (input as { parts: unknown }).parts }],
])('nečitelné %s: karta se neukáže napůl, zůstane věta ze serveru se vším', (_, broken) => {
  const face = faceOf(cardOf(broken as unknown as ProposalAnswer));

  expect(face?.sentence).toBe(TEXT);
  expect(face?.parts).toBeUndefined();
});
