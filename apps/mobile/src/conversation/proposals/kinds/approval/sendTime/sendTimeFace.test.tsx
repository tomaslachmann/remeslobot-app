import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { resetNativeSystem } from '@/testSupport/nativeMock';
import { buttonNamed, byType, renderNative, tap, textsOf, unmountAll } from '@/testSupport/renderNative';
import { ProposalCard, faceOf } from '@/conversation/proposals/conversationProposals';
import type { OpenProposal, ProposalAnswer, ProposalChoice } from '@/conversation/proposals/proposalModule';
import { defaultAssistant } from '@/ui/identity/assistant/assistantIdentity';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('@/testSupport/nativeMock')).svgMock);
vi.mock('@/ui/icon/Icon', async () => (await import('@/testSupport/nativeMock')).iconMock);

/* Tlačítko říká, kdy zpráva odejde (#2550, texty T1–T8 a T14); čas a pořadí počítá server, aplikace je jen řekne. */

beforeEach(() => resetNativeSystem());
afterEach(async () => await unmountAll());

const AT = '2026-11-09T07:00:00Z';
const NOW = { decision: 'approve', send_at: 'now' };
const LATER = { decision: 'approve', send_at: AT };
const DECLINE = { decision: 'decline' };

type Offer = NonNullable<OpenProposal['send_time']>;
const offer = (spoken: string, night = false): Offer => ({ later: { at: AT, spoken }, night, too_late: null });

const card = (answers: ProposalAnswer[], time: Offer | undefined, command: { type: string; input: ProposalAnswer }, channel?: string): OpenProposal => ({
  id: 'p-1',
  type: 'approval',
  status: 'pending',
  payload: { text: 'Můžu to poslat?', command },
  appointments: [],
  answer_options: answers,
  free_text_field: null,
  requires_signature: false,
  created_at: '2026-11-06T22:00:00Z',
  room_id: null,
  turn_id: null,
  ...(time === undefined ? {} : { send_time: time }),
  ...(channel === undefined ? {} : { recipient: { channel, address: '+420731000111' } }),
});

const reply = { type: 'customer_reply', input: { initiated_by: 'reply', reply: { text: 'V pátek v osm.' } } };
const release = { type: 'customer_reply', input: { initiated_by: 'tradesman', reply: { text: 'V pátek v osm.', released: true } } };
const creditNote = { type: 'issue_credit_note', input: { channel: 'sms' } };
const cancel: { type: string; input: ProposalAnswer } = { type: 'chain', input: { steps: [{ type: 'cancel_for_tradesman', input: {} }, { type: 'ended_time_message', input: { text: 'Termín ruším.' } }] } };
const reschedule: { type: string; input: ProposalAnswer } = { type: 'chain', input: { steps: [{ type: 'propose_appointment_time', input: {} }, { type: 'offered_time_message', input: { text: 'Hodilo by se vám to?' } }] } };

const labels = (proposal: OpenProposal, assistant = defaultAssistant) => {
  const face = faceOf(proposal, null, assistant);

  return [face?.approval?.label, ...(face?.replies ?? []).map(({ label }) => label)];
};

it.each([
  ['T1 v době zpráv', card([NOW, DECLINE], undefined, reply), ['Poslat hned', 'Ještě ne.']],
  ['T2 večer', card([NOW, LATER, DECLINE], offer('zítra v 8:00'), reply), ['Poslat hned', 'Poslat zítra v 8:00', 'Ještě ne.']],
  ['T3 v noci', card([LATER, NOW, DECLINE], offer('ráno v 8:00', true), reply), ['Poslat ráno v 8:00', 'Poslat hned', 'Ještě ne.']],
  ['T4 v pátek v noci', card([LATER, NOW, DECLINE], offer('v pondělí v 8:00', true), reply), ['Poslat v pondělí v 8:00', 'Poslat hned', 'Ještě ne.']],
  ['v noci, doba zpráv od 13:00', card([LATER, NOW, DECLINE], offer('zítra ve 13:00', true), reply), ['Poslat zítra ve 13:00', 'Poslat hned', 'Ještě ne.']],
  ['T5 dobropis v noci', card([LATER, NOW, DECLINE], offer('ráno v 8:00', true), creditNote), ['Vystavit, poslat ráno v 8:00', 'Vystavit a poslat hned', 'Ještě ne.']],
  ['zrušení termínu večer', card([NOW, LATER, DECLINE], offer('zítra v 8:00'), cancel), ['Zrušit a poslat hned', 'Zrušit, poslat zítra v 8:00', 'Ještě ne.']],
  ['přesun termínu večer', card([NOW, LATER, DECLINE], offer('zítra v 8:00'), reschedule), ['Navrhnout hned', 'Navrhnout zítra v 8:00', 'Ještě ne.']],
  ['přesun víc termínů večer', card([NOW, LATER, DECLINE], offer('zítra v 8:00'), { type: 'move_appointments', input: { items: [] } }), ['Navrhnout hned', 'Navrhnout zítra v 8:00', 'Ještě ne.']],
  ['nabídka večer', card([NOW, LATER, DECLINE], offer('zítra v 8:00'), { type: 'send_quote', input: { channel: 'sms' } }), ['Poslat nabídku hned', 'Poslat nabídku zítra v 8:00', 'Ještě ne.']],
  ['jedna zpráva proti dohodě přes den', card([NOW, DECLINE], undefined, release), ['Poslat tuhle', 'Neposílat']],
  ['jedna zpráva proti dohodě večer', card([NOW, LATER, DECLINE], offer('zítra v 8:00'), release), ['Poslat tuhle hned', 'Poslat tuhle zítra v 8:00', 'Neposílat']],
  ['doklad bez zprávy', card([{ decision: 'approve' }, DECLINE], undefined, { type: 'issue_credit_note', input: { channel: null } }), ['Schválit', 'Ještě ne.']],
  ['čas, který karta neumí říct, se neukáže', card([NOW, { decision: 'approve', send_at: '2026-12-01T07:00:00Z' }, DECLINE], offer('zítra v 8:00'), reply), ['Poslat hned', 'Ještě ne.']],
])('%s', (_name, proposal, expected) => {
  expect(labels(proposal)).toEqual(expected);
});

const notes = (proposal: OpenProposal, assistant = defaultAssistant) => {
  const face = faceOf(proposal, null, assistant);

  return [face?.beforeChoices, face?.afterChoices];
};

it('v noci řekne nad tlačítky, že je noc, a u SMS, že zákazníkovi pípne telefon (T6, T7)', () => {
  const night = offer('ráno v 8:00', true);

  expect(notes(card([LATER, NOW, DECLINE], night, reply, 'sms'))).toEqual(['Je noc. Radši bych s tím počkala.', 'Zákazníkovi teď pípne telefon.']);
  expect(notes(card([LATER, NOW, DECLINE], night, creditNote))[1]).toBe('Zákazníkovi teď pípne telefon.');
  expect(notes(card([LATER, NOW, DECLINE], night, reply, 'email'))).toEqual(['Je noc. Radši bych s tím počkala.', undefined]);
  expect(notes(card([LATER, NOW, DECLINE], night, reply), { ...defaultAssistant, name: 'Karel', gender: 'male' })[0]).toBe('Je noc. Radši bych s tím počkal.');
  expect(notes(card([NOW, LATER, DECLINE], offer('zítra v 8:00'), reply, 'sms'))).toEqual([undefined, undefined]);
});

it('když odklad nejde, řekne proč (T14), a noc už nepřipomíná', () => {
  expect(notes(card([NOW, DECLINE], { later: null, night: true, too_late: 'ráno v 8:00' }, reply, 'email'))).toEqual(['Ráno v 8:00 už by zpráva přišla pozdě. Můžu ji poslat jen hned.', undefined]);
  expect(notes(card([NOW, DECLINE], { later: null, night: true, too_late: 'zítra ve 13:00' }, reply, 'email'))[0]).toBe('Zítra ve 13:00 už by zpráva přišla pozdě. Můžu ji poslat jen hned.');
  expect(notes(card([NOW, DECLINE], { later: null, night: true, too_late: null }, reply, 'sms'))).toEqual([undefined, 'Zákazníkovi teď pípne telefon.']);
});

it('na podepsané kartě jdou s podpisem obě tlačítka a odklad po sobě taky nechá větu s časem', async () => {
  const face = faceOf({ ...card([LATER, NOW, DECLINE], offer('ráno v 8:00', true), creditNote), requires_signature: true }, null, defaultAssistant);
  const sent: unknown[][] = [];
  const target = { answer: async (...args: unknown[]) => sent.push(args), confirmCancel: async () => undefined };
  for (const choice of [face?.approval, ...(face?.replies ?? [])]) await choice?.send(target, { 'Idempotency-Key': 'k' });

  expect(sent.map(([answer, , options]) => [answer, options])).toEqual([[LATER, { signed: true }], [NOW, { signed: true }], [DECLINE, undefined]]);
  expect(face?.approval?.outcome).toBe('Dobře. Odejde ráno v 8:00, do té doby to můžeš vrátit.');
});

it('věty i obě tlačítka jsou na kartě a každé pošle přesně svou odpověď; odklad po sobě nechá větu s časem (T8)', async () => {
  const chosen: ProposalChoice[] = [];
  const proposal = card([LATER, NOW, DECLINE], offer('v pondělí v 8:00', true), reply, 'sms');
  const screen = await renderNative(<ProposalCard proposal={proposal} state={{ busy: null, failure: null, outcome: null }} arriving={false} onChoose={(_proposal, choice) => chosen.push(choice)} onOpenRoom={() => undefined} />);

  await tap(buttonNamed(screen, 'Poslat v pondělí v 8:00'));
  await tap(buttonNamed(screen, 'Poslat hned'));

  expect(textsOf(screen)).toEqual(expect.arrayContaining(['Je noc. Radši bych s tím počkala.', 'Zákazníkovi teď pípne telefon.']));
  expect(byType(screen, 'Pressable').length).toBeGreaterThanOrEqual(3);
  expect(chosen.map(({ answer, outcome }) => [answer, outcome])).toEqual([
    [LATER, 'Dobře. Odejde v pondělí v 8:00, do té doby to můžeš vrátit.'],
    [NOW, undefined],
  ]);
});
