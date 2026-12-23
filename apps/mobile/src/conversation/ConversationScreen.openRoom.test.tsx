import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { COMPANY, open, page, PROPOSALS_PATH, requests, settle } from '@/testSupport/conversationScreen';
import { nativeSystem, resetNativeSystem } from '@/testSupport/nativeMock';
import { buttonNamed, tap, textsOf, unmountAll } from '@/testSupport/renderNative';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('@/testSupport/nativeMock')).svgMock);
vi.mock('react-native-safe-area-context', async () => (await import('@/testSupport/nativeMock')).safeAreaMock);
vi.mock('expo-router', async () => (await import('@/testSupport/nativeMock')).routerMock);
vi.mock('@/ui/icon/Icon', async () => (await import('@/testSupport/nativeMock')).iconMock);
vi.mock('@/services/ServicesContext', async () => (await import('@/testSupport/servicesMock')).servicesContextMock);

beforeEach(() => resetNativeSystem());
afterEach(unmountAll);

/** Oznámení „Znovu píše zákazník.“ (`TurnQuestion::noticeCustomerBack`), jak ho vrací výpis. */
const customerBack = (id: string, room_id: string | null) => ({
  id,
  type: 'notice',
  status: 'pending',
  free_text_field: null,
  requires_signature: false,
  created_at: '2026-11-08T09:00:00Z',
  room_id,
  turn_id: null,
  appointments: [],
  payload: { text: 'Znovu píše zákazník.' },
  answer_options: [{ acknowledged: true }],
});

const showing = (proposals: readonly unknown[]) =>
  open(
    () => ({ status: 200, body: page([], { changes: null }) }),
    () => ({ status: 200, body: { proposals } }),
  );

it('ťuknutí otevře místnost z návrhu ve firmě rozhovoru a nic neposílá', async () => {
  const { screen, server } = await showing([customerBack('p-back', 'r-5')]);

  await tap(buttonNamed(screen, 'Otevřít místnost'));
  await settle();

  expect(nativeSystem.navigations).toEqual([{ method: 'navigate', href: { pathname: '/(app)/companies/[company]/rooms/[room]', params: { company: COMPANY, room: 'r-5' } } }]);
  expect(requests(server, 'POST', PROPOSALS_PATH)).toEqual([]);
});

it('vedle sebe karta s místností a karta bez ní: volba je jen u té první a otevře její místnost', async () => {
  const { screen } = await showing([customerBack('p-first', 'r-1'), customerBack('p-second', null)]);

  expect(textsOf(screen).filter((text) => text === 'Otevřít místnost')).toHaveLength(1);
  await tap(buttonNamed(screen, 'Otevřít místnost'));

  expect(nativeSystem.navigations.map(({ href }) => (href as { params: { room: string } }).params.room)).toEqual(['r-1']);
});

/** Totéž oznámení se zprávou zákazníka (`customer_message`, #856): karta kdo a co chtěl. */
const withMessage = (id: string, room_id: string) => ({ ...customerBack(id, room_id), customer_message: { customer: 'Horáková', text: 'Kdy přijedete?', truncated: false, channel: 'sms', received_at: '2026-11-08T08:00:00Z' } });

it('„Napíšu sám“ u karty se zprávou zákazníka otevře její místnost rovnou k psaní a nic neposílá', async () => {
  const { screen, server } = await showing([withMessage('p-back', 'r-5')]);

  await tap(buttonNamed(screen, 'Napíšu sám'));
  await settle();

  expect(nativeSystem.navigations).toEqual([{ method: 'navigate', href: { pathname: '/(app)/companies/[company]/rooms/[room]', params: { company: COMPANY, room: 'r-5', write: '1' } } }]);
  expect(requests(server, 'POST', PROPOSALS_PATH)).toEqual([]);
});

it('karta bez zprávy zákazníka „Napíšu sám“ nemá, místnost otevřít jde dál', async () => {
  const { screen } = await showing([customerBack('p-back', 'r-5')]);

  expect(buttonNamed(screen, 'Napíšu sám')).toBeUndefined();
  expect(buttonNamed(screen, 'Otevřít místnost')).toBeDefined();
});
