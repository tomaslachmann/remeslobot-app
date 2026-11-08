import { act } from 'react';
import type { TestInstance } from 'test-renderer';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { entry, MESSAGES_PATH, open, page, PROPOSALS_PATH, requests, settle } from '../testSupport/conversationScreen';
import { nativeSystem, resetNativeSystem } from '../testSupport/nativeMock';
import { buttonNamed, byType, tap, textsOf, unmountAll } from '../testSupport/renderNative';
import type { ConversationEntry } from './conversationSource';

vi.mock('react-native', async () => (await import('../testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('../testSupport/nativeMock')).svgMock);
vi.mock('react-native-safe-area-context', async () => (await import('../testSupport/nativeMock')).safeAreaMock);
vi.mock('expo-router', async () => (await import('../testSupport/nativeMock')).routerMock);
vi.mock('../ui/icon/Icon', async () => (await import('../testSupport/nativeMock')).iconMock);
vi.mock('../services/ServicesContext', async () => (await import('../testSupport/servicesMock')).servicesContextMock);

beforeEach(() => resetNativeSystem());
afterEach(unmountAll);

const textQuestion = (id: string, text: string, createdAt: string) => ({
  id,
  type: 'question',
  status: 'pending',
  payload: { kind: 'text', text },
  answer_options: [{ option: 'Ano' }, { option: 'Ne' }],
  free_text_field: 'text',
  requires_signature: false,
  created_at: createdAt,
  room_id: null,
  turn_id: null,
  appointments: [],
});

const replaced = textQuestion('p-old', 'Mám mu to potvrdit na pátek?', '2026-11-06T09:00:00Z');
const successor = textQuestion('p-new', 'Teď chce radši pondělí. Potvrdit?', '2026-11-06T09:05:00Z');
const REPLACED_TRACE = 'Staženo, nahrazeno novější otázkou.';

const ANSWER = (id: string) => `${PROPOSALS_PATH}/${id}/answer`;
const replacedRejection = { status: 422, body: { code: 'already_decided', message: 'Už vyřízeno.', successor_id: 'p-new' } };

/** Odkaz návrhu v rozhovoru: záznam bez textu, který jen drží místo karty. */
const proposalEntry = (seq: number, proposalId: string): ConversationEntry => ({ ...entry(seq, 'assistant', null), kind: 'proposal_ref', proposal_id: proposalId });

/** Rozhovor s nahrazenou otázkou: server odpověď odmítne a od té chvíle ve výpisu vrací `afterReplacing()`. */
async function conversation(afterReplacing: () => unknown[], entries: ConversationEntry[] = []) {
  let answered = false;
  const opened = await open(
    (request) => {
      if (request.method === 'POST' && request.path === ANSWER('p-old')) {
        answered = true;

        return replacedRejection;
      }
      if (request.method === 'POST') return { status: 200, body: { proposal_id: 'p-new', status: 'answered' } };

      return request.path.endsWith('/entries') ? { status: 200, body: { entries: [] } } : { status: 200, body: page(entries, { changes: null }) };
    },
    () => ({ status: 200, body: { proposals: answered ? afterReplacing() : [replaced] } }),
  );

  return { ...opened, refresh: () => act(async () => opened.client.invalidateQueries({ queryKey: ['proposals'] })) };
}

const press = async (screen: TestInstance, label: string) => {
  await tap(buttonNamed(screen, label));
  await settle();
};

const write = (screen: TestInstance, text: string) => act(async () => byType(screen, 'TextInput')[0]?.props.onChangeText(text));

it('odpověď na nahrazenou otázku ukáže nástupce, stopu a rozepsaný text nechá v poli neodeslaný', async () => {
  const { screen, server } = await conversation(() => [successor]);
  await write(screen, 'Ještě se ho zeptám na');

  await press(screen, 'Ano');

  expect(textsOf(screen)).toContain(REPLACED_TRACE);
  expect(textsOf(screen)).not.toContain('Už vyřízeno.');
  expect(textsOf(screen)).not.toContain('Tvoje odpověď: Ano');
  expect(nativeSystem.announcements).toContain(REPLACED_TRACE);
  expect(textsOf(screen)).toContain('Teď chce radši pondělí. Potvrdit?');
  expect(buttonNamed(screen, 'Ne')?.props.accessibilityRole).toBe('button');
  expect(byType(screen, 'TextInput')[0]?.props.value).toBe('Ještě se ho zeptám na');
  expect(requests(server, 'PUT', MESSAGES_PATH)).toEqual([]);
});

it('odpověď se k nástupci sama nepřenese a jeho odpověď je nová akce s vlastním klíčem', async () => {
  const { screen, server } = await conversation(() => [successor]);

  await press(screen, 'Ano');

  expect(requests(server, 'POST', ANSWER('p-new'))).toEqual([]);

  await press(screen, 'Ne');

  const [first] = requests(server, 'POST', ANSWER('p-old'));
  const [second, ...others] = requests(server, 'POST', ANSWER('p-new'));
  expect(others).toEqual([]);
  expect(second?.body).toEqual({ answer: { option: 'Ne' } });
  expect(second?.headers.get('Idempotency-Key')).not.toBe(first?.headers.get('Idempotency-Key'));
});

it('stopa „staženo“ zůstane ve dni na místě otázky a nástupce stojí pod ní', async () => {
  const { screen, refresh } = await conversation(() => [successor], [entry(1, 'tradesman', 'Co dnes?'), proposalEntry(2, 'p-old'), entry(3, 'assistant', 'Dám vědět.'), proposalEntry(4, 'p-new')]);

  await press(screen, 'Ano');
  await refresh();
  await settle();

  const texts = textsOf(screen);
  expect(texts.indexOf(REPLACED_TRACE)).toBeGreaterThan(texts.indexOf('Co dnes?'));
  expect(texts.indexOf(REPLACED_TRACE)).toBeLessThan(texts.indexOf('Teď chce radši pondělí. Potvrdit?'));
  expect(texts.filter((text) => text === REPLACED_TRACE)).toHaveLength(1);
});

it('když nástupce ve výpisu ještě není, stopa stojí a karta naskočí s další obnovou', async () => {
  let list: unknown[] = [];
  const { screen, refresh } = await conversation(() => list);

  await press(screen, 'Ano');

  expect(textsOf(screen)).toContain(REPLACED_TRACE);
  expect(textsOf(screen)).not.toContain('Teď chce radši pondělí. Potvrdit?');

  list = [successor];
  await refresh();
  await settle();

  expect(textsOf(screen)).toContain(REPLACED_TRACE);
  expect(textsOf(screen)).toContain('Teď chce radši pondělí. Potvrdit?');
});
