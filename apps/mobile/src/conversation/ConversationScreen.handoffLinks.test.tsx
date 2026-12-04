import { act } from 'react';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { entry, open, page } from '@/testSupport/conversationScreen';
import { nativeSystem, resetNativeSystem } from '@/testSupport/nativeMock';
import { buttonNamed, tap, textsOf, unmountAll } from '@/testSupport/renderNative';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('@/testSupport/nativeMock')).svgMock);
vi.mock('react-native-safe-area-context', async () => (await import('@/testSupport/nativeMock')).safeAreaMock);
vi.mock('expo-router', async () => (await import('@/testSupport/nativeMock')).routerMock);
vi.mock('@/ui/icon/Icon', async () => (await import('@/testSupport/nativeMock')).iconMock);
vi.mock('@/services/ServicesContext', async () => (await import('@/testSupport/servicesMock')).servicesContextMock);

/*
 * Předání po neúspěšném tahu v rozhovoru (#1726): odkaz na kartu, kterou tah založil, sjede k ní stejným posunem jako
 * připnutí nevyřízené karty; na kartu, která v načteném rozhovoru není, odkaz nevede. Kartu předání nezdvojí.
 */

beforeEach(() => resetNativeSystem());
afterEach(unmountAll);

/** Karta ke schválení, kterou tah založil, než se odpověď nepovedla. */
const quote = {
  id: 'p-quote',
  type: 'approval',
  status: 'pending',
  free_text_field: null,
  requires_signature: false,
  created_at: '2026-11-06T08:00:00Z',
  room_id: null,
  turn_id: null,
  appointments: [],
  payload: { text: 'Poslat nabídku Novákovi?', command: { type: 'customer_reply', input: { reply: { text: 'Posílám nabídku.', claims: [] } } } },
  answer_options: [{ decision: 'approve' }, { decision: 'decline' }],
};

/** Předání po tahu: odkazuje na kartu v rozhovoru a na kartu, která v načteném rozhovoru není. */
const handoff = {
  id: 'p-handoff',
  type: 'question',
  status: 'pending',
  free_text_field: 'text',
  requires_signature: false,
  created_at: '2026-11-06T08:01:00Z',
  room_id: null,
  turn_id: null,
  appointments: [],
  payload: {
    kind: 'handoff',
    reason: 'unfinished_reply',
    after_input_id: null,
    last_input_id: 'e-3',
    pending_tools: [],
    customer_notified: true,
    done_writes: ['Náklad 2 000 Kč za cestu je zapsaný.'],
    waiting_cards: ['p-quote', 'p-elsewhere'],
  },
  answer_options: [],
};

const today = page([entry(3, 'tradesman', 'Zapiš náklad a pošli Novákovi nabídku.')], { changes: null });

const conversation = () =>
  open(
    () => ({ status: 200, body: today }),
    () => ({ status: 200, body: { proposals: [quote, handoff] } }),
  );

it('odkaz z předání sjede ke kartě, kterou tah založil; karta, která v rozhovoru není, odkaz nemá a nic se nezdvojí', async () => {
  const { screen } = await conversation();
  const texts = textsOf(screen);
  const before = nativeSystem.scrollsToIndex.length;

  await act(async () => tap(buttonNamed(screen, 'Ukázat kartu, která čeká')));

  // Karta ke schválení je nejstarší záznam dne, a tak první řádek seznamu; předání je pod ní.
  expect(texts.indexOf('Poslat nabídku Novákovi?')).toBeLessThan(texts.indexOf('Tady si nevím rady a potřebuju tebe.'));
  expect(nativeSystem.scrollsToIndex).toHaveLength(before + 1);
  expect(nativeSystem.scrollsToIndex.at(-1)).toMatchObject({ index: 0, viewPosition: 0 });
  expect(buttonNamed(screen, 'Ukázat kartu, která čeká (1 z 2)')).toBeUndefined();
  expect(texts.filter((text) => text === 'Poslat nabídku Novákovi?')).toHaveLength(1);
  expect(texts.filter((text) => text === 'Náklad 2 000 Kč za cestu je zapsaný.')).toHaveLength(1);
});
