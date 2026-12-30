import { act } from 'react';
import answerVectors from '../../../../packages/contracts/signatures/proposal-answer.json';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { open, page, settle } from '@/testSupport/conversationScreen';
import { resetNativeSystem } from '@/testSupport/nativeMock';
import { buttonNamed, tap, textsOf, unmountAll } from '@/testSupport/renderNative';
import type { ConversationDay } from './conversationSource';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('@/testSupport/nativeMock')).svgMock);
vi.mock('react-native-safe-area-context', async () => (await import('@/testSupport/nativeMock')).safeAreaMock);
vi.mock('expo-router', async () => (await import('@/testSupport/nativeMock')).routerMock);
vi.mock('@/ui/icon/Icon', async () => (await import('@/testSupport/nativeMock')).iconMock);
vi.mock('@/services/ServicesContext', async () => (await import('@/testSupport/servicesMock')).servicesContextMock);

/* Karta vyřízená větou nebo dohodou zmizí z výpisu; stopa po ní je stejná jako po ťuknutí (#1811). */

beforeEach(() => resetNativeSystem());
afterEach(unmountAll);

const [vector] = answerVectors.vectors;
if (vector === undefined) throw new Error('Vektor souhlasu chybí.');

/** Karta, kterou aplikace zná (obsah z vektoru kontraktu); bez podpisu, ať jde schválit rovnou. */
const approval = {
  id: 'p-1',
  type: 'approval',
  status: 'pending',
  payload: vector.payload,
  answer_options: [{ decision: 'approve' }, { decision: 'decline' }],
  free_text_field: null,
  requires_signature: false,
  created_at: '2026-12-08T09:00:00Z',
  room_id: null,
  turn_id: null,
  appointments: [],
};
const question = {
  id: 'p-2',
  type: 'question',
  status: 'pending',
  payload: { kind: 'text', text: 'Chce pátek. Potvrdit?' },
  answer_options: [{ option: 'Ano' }, { option: 'Ne' }],
  free_text_field: 'text',
  requires_signature: false,
  created_at: '2026-12-08T09:05:00Z',
  room_id: null,
  turn_id: null,
  appointments: [],
};

type Decided = ConversationDay['decided_proposals'];

/** Karta čeká, pak ji server vyřídí jinak než ťuknutím: výpis je prázdný a den nese `decided`. */
async function vanished(card: typeof approval | typeof question, decided: Decided) {
  const world = { list: [card] as unknown[], decided: [] as Decided };
  const opened = await open(
    (request) => (request.method === 'POST' ? { status: 200, body: {} } : { status: 200, body: request.path.endsWith('/entries') ? { entries: [] } : page([], { changes: null, decided_proposals: world.decided }) }),
    () => ({ status: 200, body: { proposals: world.list } }),
  );
  world.list = [];
  world.decided = decided;
  await act(async () => opened.client.invalidateQueries({ queryKey: ['proposals'] }));
  await settle();

  return opened.screen;
}

const decision = (proposalId: string, answer: Decided[number]['answer'], via: string): Decided[number] => ({ proposal_id: proposalId, answer, answered_via: via, outcome: null, document_id: null, document_kind: null, document_number: null });

it.each([
  ['schválení větou', approval, { decision: 'approve' }, 'conversation', 'Tvoje odpověď: Schválit'],
  ['odmítnutí větou', approval, { decision: 'decline' }, 'conversation', 'Tvoje odpověď: Ještě ne.'],
  ['volba otázky větou', question, { option: 'Ano' }, 'conversation', 'Tvoje odpověď: Ano'],
  ['vlastní slova u otázky', question, { text: 'Pátek je volný.' }, 'conversation', 'Tvoje odpověď: Pátek je volný.'],
] as const)('%s: stopa je stejná jako po ťuknutí', async (_, card, answer, via, trace) => {
  const screen = await vanished(card, [decision(card.id, answer, via)]);

  expect(textsOf(screen)).toContain(trace);
  expect(textsOf(screen)).not.toContain('Už vyřízeno.');
});

it('ťuknutí na Schválit dá tutéž stopu jako schválení větou', async () => {
  const { screen } = await open(
    () => ({ status: 200, body: page([], { changes: null }) }),
    () => ({ status: 200, body: { proposals: [approval] } }),
  );

  await tap(buttonNamed(screen, 'Schválit'));
  await settle();

  expect(textsOf(screen)).toContain('Tvoje odpověď: Schválit');
});

it('karta vyřízená dohodou neříká „Tvoje odpověď“, ale že ji schválila dohoda', async () => {
  const screen = await vanished(approval, [decision(approval.id, { decision: 'approve' }, 'agreement')]);

  expect(textsOf(screen)).toContain('Schváleno podle dohody.');
  expect(textsOf(screen).some((text) => text.startsWith('Tvoje odpověď'))).toBe(false);
});

it('karta, o které den nic neví, zůstane „Už vyřízeno.“', async () => {
  const screen = await vanished(approval, [decision('jina-karta', { decision: 'approve' }, 'conversation')]);

  expect(textsOf(screen)).toContain('Už vyřízeno.');
});

it('odpověď, kterou karta nenabízí a není to text, nechá „Už vyřízeno.“', async () => {
  const screen = await vanished(approval, [decision(approval.id, { decision: 'postpone' }, 'conversation')]);

  expect(textsOf(screen)).toContain('Už vyřízeno.');
});

it('odloženou zprávu, kterou vyřídil větou, řekne stopa s časem jako po ťuknutí (T8)', async () => {
  const at = '2026-11-09T07:00:00Z';
  const card = { ...approval, answer_options: [{ decision: 'approve', send_at: at }, { decision: 'approve', send_at: 'now' }, { decision: 'decline' }], send_time: { later: { at, spoken: 'v pondělí v 8:00' }, night: true, too_late: false } };
  const screen = await vanished(card, [decision(card.id, { decision: 'approve', send_at: at }, 'conversation')]);

  expect(textsOf(screen)).toContain('Dobře. Odejde v pondělí v 8:00, do té doby to můžeš vrátit.');
});

it('odpověď s klíčem navíc (čas odeslání) nesedne na obecnější volbu, kterou karta nabízí', async () => {
  const screen = await vanished(approval, [decision(approval.id, { decision: 'approve', send_at: 'now' }, 'conversation')]);

  expect(textsOf(screen)).toContain('Už vyřízeno.');
  expect(textsOf(screen)).not.toContain('Tvoje odpověď: Schválit');
});
