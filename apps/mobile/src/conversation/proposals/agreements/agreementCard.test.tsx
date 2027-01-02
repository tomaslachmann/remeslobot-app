import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { act } from 'react';
import { networkFailure } from '@/api/rejection';
import { resetNativeSystem } from '@/testSupport/nativeMock';
import { buttonNamed, byLabel, labelledOf, readableOf, renderNative, rerenderNative, tap, textsOf, unmountAll } from '@/testSupport/renderNative';
import { faceOf, ProposalCard, type ProposalState } from '@/conversation/proposals/conversationProposals';
import type { OpenProposal, ProposalAnswer, ProposalChoice } from '@/conversation/proposals/proposalModule';
import { previewQuery, type AgreementCard, type AgreementSelection } from './agreementCard';
import { SLOW_PREVIEW_MS } from './useAgreementCard';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('@/testSupport/nativeMock')).svgMock);
vi.mock('@/ui/icon/Icon', async () => (await import('@/testSupport/nativeMock')).iconMock);

/*
 * Karta dohod, která se skládá na telefonu (#2538): „Potvrdit · Upravit · Ne“, po „Upravit“ zaškrtávátka, u každého střetu
 * otázka. Všechny věty i to, na co se ptát, jsou ze serveru; po každém ťuknutí je spočítá znovu.
 */

beforeEach(() => resetNativeSystem());
afterEach(async () => {
  vi.useRealTimers();
  await unmountAll();
});

const PREPARE = 'Každý měsíc připravím podklady pro účetní.';
const REPLACES = 'Nahradí dosavadní dohodu „Podklady pro účetní nechystej.“';
const SEND = 'Balík jí pošlu bez tvého potvrzení.';
const NOTHING = 'Podklady pro účetní ale dál chystat nebudu.';
const MONEY = 'Chceš, abych zákazníkům o penězích sama nepsala. Máme ale domluveno, že ve všem jednám sama. Mám u zpráv o penězích jednat sama, nebo se ptát dál?';
const REMIND = 'Chceš, abych nabídky připomínala sama. Máme ale domluveno, že zákazníkům sama nepíšu. Mám u připomínek nabídek udělat výjimku?';
const RECOUNTING = 'Ověřuju, co bude platit…';

const crossing = (between: [string, string], question: string, decision: 'act' | 'ask' | null = null) => ({ between, question, decision });

const card = (changed: Partial<AgreementCard> = {}): AgreementCard => ({
  text: `Mám se tím řídit?\n• ${PREPARE} ${REPLACES}\n• ${SEND}`,
  parts: [
    { says: PREPARE, details: [REPLACES], holds: false },
    { says: SEND, details: [], holds: false },
  ],
  notes: [],
  crossings: [],
  basis: 'první',
  ...changed,
});

const proposalOf = (agreements: AgreementCard | undefined, extra: Partial<OpenProposal> = {}) =>
  ({
    id: 'p-1',
    type: 'approval',
    status: 'pending',
    payload: { text: 'Uložená věta.', command: { type: 'agree_rules', input: {} } },
    answer_options: [...(agreements?.crossings.length ? [] : [{ decision: 'approve', basis: agreements?.basis }]), { decision: 'decline' }],
    ...(agreements === undefined ? {} : { agreements }),
    appointments: [],
    free_text_field: 'text',
    requires_signature: false,
    created_at: '2026-12-31T09:00:00Z',
    room_id: null,
    turn_id: null,
    ...extra,
  }) as OpenProposal;

const idle: ProposalState = { busy: null, failure: null, outcome: null };

/** Karta s náhledy, na které test odpoví sám (`reply`, `fail`), v pořadí, v jakém o ně karta požádala. */
async function show(proposal: OpenProposal) {
  const sent: { readonly answer: ProposalAnswer; readonly options: unknown }[] = [];
  const asked: { readonly selection: AgreementSelection; readonly resolve: (card: AgreementCard) => void; readonly reject: (error: unknown) => void }[] = [];
  const choose = (_: OpenProposal, choice: ProposalChoice) =>
    void choice.send({ answer: async (answer, _key, options) => void sent.push({ answer, options }), confirmCancel: async () => undefined }, { 'Idempotency-Key': 'k' });
  const preview = (_: OpenProposal, selection: AgreementSelection) => new Promise<AgreementCard>((resolve, reject) => void asked.push({ selection, resolve, reject }));
  const view = await renderNative(<ProposalCard proposal={proposal} state={idle} arriving={false} onChoose={choose} onPreview={preview} onOpenRoom={() => undefined} />);

  return {
    view,
    sent,
    asked,
    reply: (changed: Partial<AgreementCard>, at = asked.length - 1) => act(async () => asked[at]?.resolve(card(changed))),
    fail: () => act(async () => asked.at(-1)?.reject(networkFailure)),
  };
}

type View = Awaited<ReturnType<typeof show>>['view'];
const boxes = (view: View) => readableOf(view).filter((node) => node.props.accessibilityRole === 'checkbox').map((node) => node.props.accessibilityState.checked);
const has = (view: View, text: string) => textsOf(view).some((shown) => shown.includes(text));
const blocked = (view: View, label = 'Potvrdit') => buttonNamed(view, label)?.props.accessibilityHint;
/** Volba u otázky číslo `at`. */
const choice = (view: View, label: string, at = 0) => labelledOf(view).filter((node) => node.props.accessibilityRole === 'radio' && node.props.accessibilityLabel === label)[at];

it('každá dohoda má svůj řádek i s tím, co nahradí, a karta se potvrdí celá jedním ťuknutím s otiskem toho, co ukázala', async () => {
  const { view, sent, asked } = await show(proposalOf(card({ notes: [NOTHING] })));

  expect(textsOf(view)).toEqual(expect.arrayContaining(['Mám se tím řídit?', PREPARE, REPLACES, SEND]));
  expect(has(view, NOTHING)).toBe(true);
  expect([has(view, '•'), has(view, 'Uložená'), boxes(view), asked]).toEqual([false, false, [], []]);

  await tap(buttonNamed(view, 'Potvrdit'));
  expect(sent).toEqual([{ answer: { decision: 'approve', parts: [0, 1], basis: 'první' }, options: undefined }]);
});

it('„Upravit“ nic nepošle, jen dá vybrat; po odškrtnutí jde potvrdit až s náhledem a odejde jeho otisk', async () => {
  const { view, sent, asked, reply } = await show(proposalOf(card()));
  await tap(buttonNamed(view, 'Upravit'));
  expect([sent, asked, boxes(view), buttonNamed(view, 'Upravit')]).toEqual([[], [], [true, true], undefined]);

  await tap(byLabel(view, `${PREPARE}, ${REPLACES}`));
  expect(asked.map(({ selection }) => selection.parts)).toEqual([[1]]);
  expect([boxes(view), blocked(view, 'Potvrdit vybrané')]).toEqual([[false, true], RECOUNTING]);
  await tap(buttonNamed(view, 'Potvrdit vybrané'));
  expect(sent).toEqual([]);

  await reply({ basis: 'druhý', notes: [NOTHING] });
  expect(has(view, NOTHING)).toBe(true);
  await tap(buttonNamed(view, 'Potvrdit vybrané'));
  expect(sent.map(({ answer }) => answer)).toEqual([{ decision: 'approve', parts: [1], basis: 'druhý' }]);
});

it('dva střety: potvrdit jde, až má odpověď každý, a odpovědi odejdou s kartou', async () => {
  const asks = [crossing(['0', 'v1'], REMIND), crossing(['1', 'v2'], MONEY)];
  const { view, sent, asked, reply } = await show(proposalOf(card({ crossings: asks }), { asks_because: `${REMIND} ${MONEY}` }));
  expect([has(view, REMIND), has(view, MONEY), blocked(view)]).toEqual([true, true, 'Ještě mi chybí tvoje odpověď.']);
  expect(textsOf(view).filter((text) => text.includes(REMIND))).toHaveLength(1);

  await tap(choice(view, 'Jednej sama'));
  expect(choice(view, 'Jednej sama')?.props.accessibilityState.checked).toBe(true);
  await reply({ crossings: [crossing(['0', 'v1'], REMIND, 'act'), crossing(['1', 'v2'], MONEY)] });
  expect(blocked(view)).toBe('Ještě mi chybí tvoje odpověď.');

  await tap(choice(view, 'Ptej se dál', 1));
  expect(previewQuery(asked[1]!.selection)).toEqual({ parts: '0,1', act: '0:v1', ask: '1:v2' });
  await reply({ crossings: [crossing(['0', 'v1'], REMIND, 'act'), crossing(['1', 'v2'], MONEY, 'ask')], basis: 'poslední' });

  await tap(buttonNamed(view, 'Potvrdit'));
  expect(sent.map(({ answer }) => answer)).toEqual([
    { decision: 'approve', parts: [0, 1], crossings: [{ between: ['0', 'v1'], decision: 'act' }, { between: ['1', 'v2'], decision: 'ask' }], basis: 'poslední' },
  ]);
});

it('střet, který s odškrtnutou dohodou zmizel, zmizí i se svou odpovědí a po vrácení se karta zeptá znovu', async () => {
  const { view, asked, reply } = await show(proposalOf(card({ crossings: [crossing(['1', 'v2'], MONEY)] })));
  await tap(choice(view, 'Jednej sama'));
  await reply({ crossings: [crossing(['1', 'v2'], MONEY, 'act')] });
  await tap(buttonNamed(view, 'Upravit'));

  await tap(byLabel(view, SEND));
  await reply({ crossings: [] });
  expect(has(view, MONEY)).toBe(false);

  await tap(byLabel(view, SEND));
  expect(previewQuery(asked[2]!.selection)).toEqual({ parts: '0,1' });
});

it('platí jen odpověď na poslední výběr: pozdější náhled staršího výběru se zahodí', async () => {
  const { view, reply } = await show(proposalOf(card()));
  await tap(buttonNamed(view, 'Upravit'));
  await tap(byLabel(view, SEND));
  await tap(byLabel(view, SEND));

  await reply({ basis: 'starší', notes: [NOTHING] }, 0);
  expect([has(view, NOTHING), blocked(view, 'Potvrdit vybrané')]).toEqual([false, RECOUNTING]);
  await reply({ basis: 'novější' }, 1);
  expect(blocked(view, 'Potvrdit vybrané')).toBeUndefined();
});

it('že náhled trvá, řekne karta až po chvíli; rychlá odezva neproblikne', async () => {
  const { view, reply } = await show(proposalOf(card()));
  await tap(buttonNamed(view, 'Upravit'));
  vi.useFakeTimers();
  await tap(byLabel(view, SEND));
  await act(async () => vi.advanceTimersByTime(SLOW_PREVIEW_MS - 1));
  expect(has(view, RECOUNTING)).toBe(false);
  await act(async () => vi.advanceTimersByTime(1));
  expect(has(view, RECOUNTING)).toBe(true);

  await reply({});
  expect(has(view, RECOUNTING)).toBe(false);
});

it('výpadek náhledu karta řekne, potvrdit nedá, „Ne“ jde a další ťuknutí se zeptá znovu', async () => {
  const { view, sent, asked, reply, fail } = await show(proposalOf(card({ crossings: [crossing(['0', 'v1'], REMIND)] })));
  await tap(choice(view, 'Jednej sama'));
  await fail();
  expect([has(view, networkFailure.message), blocked(view)]).toEqual([true, networkFailure.message]);
  await tap(buttonNamed(view, 'Ne'));
  expect(sent.map(({ answer }) => answer)).toEqual([{ decision: 'decline' }]);

  await tap(choice(view, 'Jednej sama'));
  expect(asked).toHaveLength(2);
  await reply({ crossings: [crossing(['0', 'v1'], REMIND, 'act')] });
  expect([has(view, networkFailure.message), blocked(view)]).toEqual([false, undefined]);
});

it('dohody mezitím změnil někdo jiný: s novou kartou z výpisu se náhled výběru vyžádá znovu', async () => {
  const { view, asked, reply } = await show(proposalOf(card()));
  await tap(buttonNamed(view, 'Upravit'));
  await tap(byLabel(view, SEND));
  await reply({ basis: 'druhý' });

  const again: AgreementSelection[] = [];
  await rerenderNative(
    <ProposalCard proposal={proposalOf(card({ basis: 'po změně' }))} state={idle} arriving={false} onChoose={() => undefined} onPreview={async (_, selection) => (again.push(selection), card({ basis: 'třetí' }))} onOpenRoom={() => undefined} />,
  );
  expect([asked.length, again.map(({ parts }) => parts), boxes(view)]).toEqual([1, [[0]], [true, false]]);
});

it('bez jediné vybrané dohody potvrdit nejde a čtečka řekne proč', async () => {
  const { view, reply } = await show(proposalOf(card()));
  await tap(buttonNamed(view, 'Upravit'));
  await tap(byLabel(view, `${PREPARE}, ${REPLACES}`));
  await tap(byLabel(view, SEND));
  await reply({});

  expect(blocked(view, 'Potvrdit vybrané')).toBe('Vyber alespoň jednu část dohody.');
});

it('dohoda, která už platí, má štítek a vybírat se nedá; z jediné zbylé se nevybírá', async () => {
  const held = (rest: number) => card({ parts: [{ says: PREPARE, details: [], holds: true }, ...Array.from({ length: rest }, (_, index) => ({ says: `${SEND}${index}`, details: [], holds: false }))] });
  const { view } = await show(proposalOf(held(2)));
  expect(byLabel(view, `${PREPARE}, už platí`)).toBeDefined();
  await tap(buttonNamed(view, 'Upravit'));
  expect(boxes(view)).toEqual([true, true]);

  const single = await show(proposalOf(held(1)));
  expect(buttonNamed(single.view, 'Upravit')).toBeUndefined();
});

it('karta s podpisem podepíše vybrané dohody i odpovědi', async () => {
  const { view, sent } = await show(proposalOf(card(), { requires_signature: true }));
  await tap(buttonNamed(view, 'Potvrdit'));

  expect(sent).toEqual([{ answer: { decision: 'approve', parts: [0, 1], basis: 'první' }, options: { signed: true } }]);
});

it('jediná dohoda s víc střety má svou větu a otázky; s jedním střetem zůstává na dvou tlačítkách', async () => {
  const one = (crossings: AgreementCard['crossings']) => card({ text: 'Mám se tím řídit? „U Nováka jednej sama.“', parts: [{ says: SEND, details: [], holds: false }], crossings });
  const { view } = await show(proposalOf(one([crossing(['0', 'v1'], REMIND), crossing(['0', 'v2'], MONEY)])));
  expect([has(view, 'Mám se tím řídit? „U Nováka jednej sama.“'), has(view, SEND), buttonNamed(view, 'Upravit')]).toEqual([true, false, undefined]);
  expect([has(view, REMIND), has(view, MONEY)]).toEqual([true, true]);

  const settled = (decision: string) => ({ decision: 'approve', crossings: [{ between: ['0', 'v1'], decision }], basis: decision });
  const simple = faceOf(proposalOf(one([crossing(['0', 'v1'], REMIND)]), { asks_because: REMIND, answer_options: [settled('ask'), settled('act'), { decision: 'decline' }] } as Partial<OpenProposal>));
  expect(simple?.sentence).toBe(`Mám se tím řídit? „U Nováka jednej sama.“ ${REMIND}`);
  expect([simple?.approval?.label, simple?.replies.map(({ label }) => label)]).toEqual(['Jednej sama', ['Ptej se dál', 'Zamítnout']]);
});

it('server, který kartu dohod nespočítal, ukáže uloženou větu', () => {
  expect(faceOf(proposalOf(undefined))?.sentence).toBe('Uložená věta.');
});
