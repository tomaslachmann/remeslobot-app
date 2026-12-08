import { act } from 'react';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { open, page, PROPOSALS_PATH, requests, settle } from '@/testSupport/conversationScreen';
import { nativeSystem, resetNativeSystem } from '@/testSupport/nativeMock';
import { buttonNamed, textsOf, unmountAll } from '@/testSupport/renderNative';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('@/testSupport/nativeMock')).svgMock);
vi.mock('react-native-safe-area-context', async () => (await import('@/testSupport/nativeMock')).safeAreaMock);
vi.mock('expo-router', async () => (await import('@/testSupport/nativeMock')).routerMock);
vi.mock('@/ui/icon/Icon', async () => (await import('@/testSupport/nativeMock')).iconMock);
vi.mock('@/services/ServicesContext', async () => (await import('@/testSupport/servicesMock')).servicesContextMock);

beforeEach(() => resetNativeSystem());
afterEach(unmountAll);

/*
 * Oznámení, které jen informuje (`informs_only`, #1825, ADR 0049 zásada 8): zpráva bez tlačítka, nepočítá se mezi
 * čekající a nepotvrzuje se nikým a ničím: server ho ukazuje, dokud je čerstvé.
 */

const base = { status: 'pending', free_text_field: null, requires_signature: false, created_at: '2026-11-06T09:00:00Z', room_id: null, turn_id: null, appointments: [] };
const informing = (id: string) => ({ ...base, id, type: 'notice', payload: { text: `Domluvila jsem termín ${id}.` }, answer_options: [{ acknowledged: true }], informs_only: true });
const question = { ...base, id: 'p-q', type: 'question', free_text_field: 'text', payload: { kind: 'text', text: 'Napsat Novákové?', options: ['ano', 'ne'] }, answer_options: [{ option: 'ano' }, { option: 'ne' }] };

const ANSWER = (id: string) => `${PROPOSALS_PATH}/${id}/answer`;

function conversation(shown: () => unknown[]) {
  return open(
    (request) => (request.method === 'POST' ? { status: 200, body: {} } : { status: 200, body: page([], { changes: null }) }),
    () => ({ status: 200, body: { proposals: shown() } }),
  );
}

it('oznámení, které jen informuje, je zpráva bez tlačítka „Dobře.“ a nic se po jeho zobrazení neodesílá', async () => {
  const { screen, server } = await conversation(() => [informing('p-n1')]);
  await settle();

  expect(textsOf(screen)).toContain('Domluvila jsem termín p-n1.');
  expect(buttonNamed(screen, 'Dobře.')).toBeUndefined();
  expect(requests(server, 'POST', ANSWER('p-n1'))).toEqual([]);
});

it('otázka vedle oznámení čeká a nic se neodesílá', async () => {
  const { screen, server } = await conversation(() => [question, informing('p-n1')]);
  await settle();

  expect(buttonNamed(screen, 'ano')).toBeDefined();
  expect(requests(server, 'POST', ANSWER('p-q'))).toEqual([]);
});

it('oznámení, které z výpisu zmizí (zestárlo, jiný telefon), se nehlásí jako „Už vyřízeno.“ ani čtečkou', async () => {
  let shown: unknown[] = [informing('p-n1')];
  const { screen, client } = await conversation(() => shown);
  await settle();
  shown = [];

  await act(async () => client.invalidateQueries({ queryKey: ['proposals'] }));
  await settle();

  expect(textsOf(screen).some((text) => text.includes('Už vyřízeno'))).toBe(false);
  expect([...nativeSystem.announcements, ...nativeSystem.queuedAnnouncements].some((text) => text.includes('Už vyřízeno'))).toBe(false);
});
