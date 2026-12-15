import { onlineManager, QueryClientProvider } from '@tanstack/react-query';
import { act } from 'react';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { networkFailure } from '@/api/rejection';
import { createQueryClient } from '@/query/createQueryClient';
import { COMPANY, settle } from '@/testSupport/conversationScreen';
import type { Recorded } from '@/testSupport/fakeServer';
import { fakeServices } from '@/testSupport/fakeServices';
import { nativeSystem, resetNativeSystem } from '@/testSupport/nativeMock';
import { buttonNamed, renderNative, tap, textsOf, unmountAll } from '@/testSupport/renderNative';
import { provideServices } from '@/testSupport/servicesMock';
import { PersonDetailScreen } from './PersonDetailScreen';
import type { Person } from './usePerson';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('@/testSupport/nativeMock')).svgMock);
vi.mock('react-native-safe-area-context', async () => (await import('@/testSupport/nativeMock')).safeAreaMock);
vi.mock('expo-router', async () => (await import('@/testSupport/nativeMock')).routerMock);
vi.mock('@/ui/icon/Icon', async () => (await import('@/testSupport/nativeMock')).iconMock);
vi.mock('@/services/ServicesContext', async () => (await import('@/testSupport/servicesMock')).servicesContextMock);

beforeEach(resetNativeSystem);
afterEach(async () => {
  await act(async () => onlineManager.setOnline(true));
  await unmountAll();
});

const PERSON = '0192f0c1-7a3e-7000-8000-00000000000b';
const PERSON_PATH = `/companies/${COMPANY}/drawer/records/people/${PERSON}`;
const WRITE_PATH = `/companies/${COMPANY}/people/${PERSON}/room`;
const WRITE = 'Napsat';

const withoutRoom: Person = {
  address: `people/${PERSON}`,
  name: 'Jana Horáková',
  short_name: 'Horáková',
  initial: 'H',
  name_forms: { genitive: 'Horákové', dative: 'Horákové', accusative: 'Horákovou', instrumental: 'Horákovou' },
  identifier: '+420 777 123 456',
  kind: 'individual',
  roles: ['customer'],
  identifiers: [{ type: 'phone', value: '+420 777 123 456' }],
  unverified_contacts: [],
  contact_refused: false,
  billing: null,
  created_at: '2024-03-12T10:00:00+01:00',
  jobs_count: 0,
  jobs: [],
  room_id: null,
};

type Reply = { status: number; body?: unknown } | Promise<{ status: number; body?: unknown }> | 'network';

/** Detail člověka bez místnosti nad falešným serverem; `write` odpovídá na „Napsat“. */
async function open(person: Person, write: (request: Recorded) => Reply) {
  const { server, services } = fakeServices((request) => {
    if (request.path === PERSON_PATH) return { status: 200, body: person };
    if (request.path === WRITE_PATH) return write(request);

    return { status: 200, body: { items: [], count: 1, next_cursor: null } };
  });
  provideServices(services);
  const screen = await renderNative(
    <QueryClientProvider client={createQueryClient()}>
      <PersonDetailScreen companyId={COMPANY} personId={PERSON} />
    </QueryClientProvider>,
  );
  await settle();

  return { screen, server };
}

const writes = (server: Awaited<ReturnType<typeof open>>['server']) => server.requests.filter(({ path }) => path === WRITE_PATH);

it('ťuknutí na „Napsat“ otevře místnost člověka s klíčem z telefonu a přejde do ní; detail se načte znovu', async () => {
  const shown = await open(withoutRoom, () => ({ status: 200, body: { room_id: 'r-9' } }));

  await tap(buttonNamed(shown.screen, WRITE));
  await settle();

  const [request] = writes(shown.server);
  expect(request?.method).toBe('POST');
  expect(request?.headers.get('Idempotency-Key')).toMatch(/\S/);
  expect(nativeSystem.navigations).toEqual([{ method: 'navigate', href: { pathname: '/(app)/companies/[company]/rooms/[room]', params: { company: COMPANY, room: 'r-9' } } }]);
  expect(shown.server.requests.filter(({ path }) => path === PERSON_PATH)).toHaveLength(2);
});

it('odmítnutí řekne větou ze serveru a nikam nepřejde; další ťuknutí je nová akce s novým klíčem', async () => {
  const sentence = 'Tomuhle člověku není kudy napsat, nemá zapsaný kontakt. Doplň mu telefon nebo e-mail.';
  let reply: Reply = { status: 422, body: { code: 'person_no_contact', message: sentence } };
  const shown = await open(withoutRoom, () => reply);

  await tap(buttonNamed(shown.screen, WRITE));
  await settle();

  expect(textsOf(shown.screen)).toContain(sentence);
  expect(nativeSystem.navigations).toEqual([]);

  reply = { status: 200, body: { room_id: 'r-9' } };
  await tap(buttonNamed(shown.screen, WRITE));
  await settle();

  const [first, second] = writes(shown.server);
  expect(first?.headers.get('Idempotency-Key')).not.toBe(second?.headers.get('Idempotency-Key'));
  expect(nativeSystem.navigations).toHaveLength(1);
});

it('dokud otevření běží, tlačítko nejde ťuknout a druhé ťuknutí nic neposílá', async () => {
  let release: (reply: { status: number; body: unknown }) => void = () => undefined;
  const shown = await open(withoutRoom, () => new Promise((resolve) => (release = resolve)));

  await tap(buttonNamed(shown.screen, WRITE));
  await tap(buttonNamed(shown.screen, WRITE));
  await settle();
  await tap(buttonNamed(shown.screen, WRITE));

  expect(buttonNamed(shown.screen, WRITE)?.props.disabled).toBe(true);
  expect(buttonNamed(shown.screen, WRITE)?.props.accessibilityState).toMatchObject({ disabled: true, busy: true });
  expect(writes(shown.server)).toHaveLength(1);

  release({ status: 200, body: { room_id: 'r-9' } });
  await settle();

  expect(nativeSystem.navigations).toHaveLength(1);
});

it('po výpadku sítě je další ťuknutí tatáž akce se stejným klíčem', async () => {
  let reply: Reply = 'network';
  const shown = await open(withoutRoom, () => reply);

  await tap(buttonNamed(shown.screen, WRITE));
  await settle();
  expect(textsOf(shown.screen)).toContain(networkFailure.message);

  reply = { status: 200, body: { room_id: 'r-9' } };
  await tap(buttonNamed(shown.screen, WRITE));
  await settle();

  const [first, second] = writes(shown.server);
  expect(first?.headers.get('Idempotency-Key')).toBe(second?.headers.get('Idempotency-Key'));
  expect(nativeSystem.navigations).toHaveLength(1);
});

it('odpověď bez místnosti jen obnoví detail a nikam nepřejde', async () => {
  const shown = await open(withoutRoom, () => ({ status: 200, body: { room_id: null } }));

  await tap(buttonNamed(shown.screen, WRITE));
  await settle();

  expect(nativeSystem.navigations).toEqual([]);
  expect(shown.server.requests.filter(({ path }) => path === PERSON_PATH)).toHaveLength(2);
});

it('kontakt, na který teď nejde psát, řekne větu ze serveru', async () => {
  const sentence = 'Tomuhle člověku teď není kudy napsat, zapsaný kontakt teď nejde použít.';
  const shown = await open(withoutRoom, () => ({ status: 422, body: { code: 'person_unreachable', message: sentence } }));

  await tap(buttonNamed(shown.screen, WRITE));
  await settle();

  expect(textsOf(shown.screen)).toContain(sentence);
  expect(nativeSystem.navigations).toEqual([]);
});

it('bez signálu tlačítko nejde ťuknout a nic se neposílá', async () => {
  const shown = await open(withoutRoom, () => ({ status: 200, body: { room_id: 'r-9' } }));

  await act(async () => onlineManager.setOnline(false));
  await tap(buttonNamed(shown.screen, WRITE));

  expect(buttonNamed(shown.screen, WRITE)?.props.disabled).toBe(true);
  expect(writes(shown.server)).toHaveLength(0);
});

it('člověk, který už místnost má, „Napsat“ nemá, ale „Do místnosti“', async () => {
  const shown = await open({ ...withoutRoom, room_id: 'r-5' }, () => ({ status: 500 }));

  expect(buttonNamed(shown.screen, WRITE)).toBeUndefined();
  expect(buttonNamed(shown.screen, 'Do místnosti')).toBeDefined();
});
