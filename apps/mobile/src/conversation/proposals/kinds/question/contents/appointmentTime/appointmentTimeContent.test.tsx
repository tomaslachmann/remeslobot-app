import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { resetNativeSystem } from '@/testSupport/nativeMock';
import { buttonNamed, labelledOf, renderNative, tap, textsOf, unmountAll } from '@/testSupport/renderNative';
import { faceOf, ProposalCard, type ProposalState } from '@/conversation/proposals/conversationProposals';
import type { OpenProposal, ProposalChoice, ProposalTarget } from '@/conversation/proposals/proposalModule';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('@/testSupport/nativeMock')).svgMock);
vi.mock('@/ui/icon/Icon', async () => (await import('@/testSupport/nativeMock')).iconMock);

beforeEach(() => resetNativeSystem());
afterEach(unmountAll);

const idle: ProposalState = { busy: null, failure: null, outcome: null };

const held = { appointment_id: 'a-1', start: '2026-11-10T10:00:00+01:00', end: '2026-11-10T10:30:00+01:00', kind: 'survey', state: 'awaiting_tradesman', customer: 'Eva Kučerová', customer_short: 'Kučerová', job: 'Kuchyně' } as OpenProposal['appointments'][number];

const thursday = { starts_at: '2026-11-12T14:00:00+01:00', ends_at: '2026-11-12T14:30:00+01:00' };
const friday = { starts_at: '2026-11-13T08:00:00+01:00', ends_at: '2026-11-13T12:00:00+01:00' };

const time = ({ parts = [thursday], options = ['confirm'], appointments = [held] }: { parts?: readonly (typeof thursday)[]; options?: readonly string[]; appointments?: OpenProposal['appointments'] } = {}): OpenProposal => ({
  status: 'pending',
  free_text_field: 'text',
  requires_signature: false,
  created_at: '2026-11-06T09:00:00Z',
  room_id: null,
  turn_id: null,
  id: 'p-time',
  type: 'question',
  payload: { kind: 'appointment_time', appointment_id: 'a-1', version: 4, parts: [...parts], held_parts: [{ starts_at: held.start, ends_at: held.end }] },
  appointments,
  answer_options: options.map((option) => ({ option })),
});

const SENTENCE = 'Místo podrženého času navrhuju zákazníkovi jiný. Potvrdíš ho, nebo napíšeš jiný?';

type OnChoose = (proposal: OpenProposal, choice: ProposalChoice) => void;

const showCard = (proposal: OpenProposal, { state = idle, onChoose = () => undefined }: { state?: ProposalState; onChoose?: OnChoose } = {}) =>
  renderNative(<ProposalCard proposal={proposal} state={state} arriving={false} onChoose={onChoose} onOpenRoom={() => undefined} />);

const spokenOf = (card: Awaited<ReturnType<typeof showCard>>) => labelledOf(card).map((node) => node.props.accessibilityLabel);

it('karta s časem od Báry: věta, podržený termín, pod ním nový čas a Potvrdit', async () => {
  const card = await showCard(time());
  const texts = textsOf(card);
  const place = (text: string) => texts.indexOf(text);

  expect(place(SENTENCE)).toBeGreaterThan(-1);
  expect(place(SENTENCE)).toBeLessThan(place('Jiný čas'));
  expect(place('Teď podrženo:')).toBeLessThan(place('Kučerová · Kuchyně · zaměření'));
  expect(place('út 10. 11. · 10:00–10:30')).toBeLessThan(place('Nový čas:'));
  expect(place('Nový čas:')).toBeLessThan(place('čt 12. 11. · 14:00–14:30'));
  expect(place('čt 12. 11. · 14:00–14:30')).toBeLessThan(place('Potvrdit'));
});

it('na čas od řemeslníka, na který nestihne cestu, karta upozorní a potvrdit jde dál', async () => {
  const warning = 'Podle výpočtu v tomhle čase nestihneš cestu k zákazníkovi nebo od něj.';
  const onChoose = vi.fn<OnChoose>();
  const proposal = time();
  const card = await showCard({ ...proposal, payload: { ...proposal.payload, misses_travel: true } } as OpenProposal, { onChoose });
  const texts = textsOf(card);

  expect(texts.indexOf(warning)).toBeGreaterThan(texts.indexOf(SENTENCE));
  expect(texts.indexOf(warning)).toBeLessThan(texts.indexOf('Potvrdit'));
  await tap(buttonNamed(card, 'Potvrdit'));
  expect(onChoose).toHaveBeenCalledTimes(1);
  expect(textsOf(await showCard(proposal))).not.toContain(warning);
});

it('čtečka řekne u každého řádku, co znamená: co je podržené a jaký je jiný čas', async () => {
  const card = await showCard(time());

  expect(spokenOf(card)).toEqual(
    expect.arrayContaining(['Teď podrženo:, Kučerová, Kuchyně, zaměření, úterý 10. listopadu, od 10:00 do 10:30', 'Nový čas:, čtvrtek 12. listopadu, od 14:00 do 14:30']),
  );
  expect(buttonNamed(card, 'Potvrdit')?.props.accessibilityRole).toBe('button');
});

it('Potvrdit je jediné schválení a odešle možnost přesně tak, jak přišla z výpisu', async () => {
  const onChoose = vi.fn<OnChoose>();
  const answer = vi.fn<ProposalTarget['answer']>(async () => undefined);
  const key = { 'Idempotency-Key': 'k-1' } as Parameters<ProposalTarget['answer']>[1];
  const proposal = time();

  const card = await showCard(proposal, { onChoose });
  await tap(buttonNamed(card, 'Potvrdit'));
  await onChoose.mock.calls[0]?.[1].send({ answer, confirmCancel: async () => undefined }, key);

  expect(faceOf(proposal)?.replies).toEqual([]);
  expect(onChoose).toHaveBeenCalledTimes(1);
  expect(answer).toHaveBeenCalledWith({ option: 'confirm' }, key);
});

it('během odesílání nejde Potvrdit ťuknout podruhé a čtečka ho pozná jako neaktivní', async () => {
  const onChoose = vi.fn<OnChoose>();

  const card = await showCard(time(), { state: { ...idle, busy: 'Potvrdit' }, onChoose });
  await tap(buttonNamed(card, 'Potvrdit'));

  expect(buttonNamed(card, 'Potvrdit')?.props.accessibilityState.disabled).toBe(true);
  expect(onChoose).not.toHaveBeenCalled();
});

it('práce na víc částí ukáže každou část nového času, popisek jen nad první', async () => {
  const card = await showCard(time({ parts: [thursday, friday] }));
  const texts = textsOf(card);

  expect(texts.filter((text) => text === 'Nový čas:')).toHaveLength(1);
  expect(texts.indexOf('čt 12. 11. · 14:00–14:30')).toBeLessThan(texts.indexOf('pá 13. 11. · 8:00–12:00'));
  expect(spokenOf(card)).toContain('Nový čas:, pátek 13. listopadu, od 8:00 do 12:00');
});

it('podržený termín, který ve výpisu chybí, kartu neshodí: nový čas je vidět a jde potvrdit', async () => {
  const onChoose = vi.fn<OnChoose>();

  const card = await showCard(time({ appointments: [] }), { onChoose });

  expect(textsOf(card)).toEqual(expect.arrayContaining([SENTENCE, 'čt 12. 11. · 14:00–14:30']));
  expect(textsOf(card)).not.toContain('Teď podrženo:');
  await tap(buttonNamed(card, 'Potvrdit'));
  expect(onChoose.mock.calls[0]?.[1].label).toBe('Potvrdit');
});

it('možnost, kterou aplikace nezná (novější server), se neukáže a Potvrdit zůstane', () => {
  const face = faceOf(time({ options: ['confirm', 'teleport'] }));

  expect(face?.approval?.label).toBe('Potvrdit');
  expect(face?.replies).toEqual([]);
});

it('vyřízená karta se složí do stopy s odpovědí', async () => {
  const card = await showCard(time(), { state: { ...idle, outcome: 'Tvoje odpověď: Potvrdit' } });

  expect(textsOf(card)).toEqual(['Tvoje odpověď: Potvrdit']);
});
