import { act } from 'react';
import type { TestInstance } from 'test-renderer';
import { expect, it, vi } from 'vitest';
import { IDEMPOTENCY_HEADER } from '@/api/idempotency/idempotencyMiddleware';
import type { Recorded } from '@/testSupport/fakeServer';
import { fakeServices } from '@/testSupport/fakeServices';
import { buttonNamed, byType, renderNative, tap, textsOf, visibleToReaderOf } from '@/testSupport/renderNative';
import { company, horakova, message, openRoom, room, roomId, setUpRoomScreen, settle } from '@/testSupport/roomScreen';
import { provideServices } from '@/testSupport/servicesMock';
import { AssignmentPanel } from './assignment/AssignmentPanel';
import { people as assignmentPeople } from './assignment/stories/assignmentSamples';
import type { AssignmentState } from './assignment/useRoomAssignment';
import type { Room, RoomMessage } from './history/roomSource';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('@/testSupport/nativeMock')).svgMock);
vi.mock('react-native-safe-area-context', async () => (await import('@/testSupport/nativeMock')).safeAreaMock);
vi.mock('expo-router', async () => (await import('@/testSupport/nativeMock')).routerMock);
vi.mock('@/ui/icon/Icon', async () => (await import('@/testSupport/nativeMock')).iconMock);
vi.mock('@/services/ServicesContext', async () => (await import('@/testSupport/servicesMock')).servicesContextMock);

setUpRoomScreen();

const ROOM = `/companies/${company}/rooms/${roomId}`;
const PEOPLE = `${ROOM}/assignment/people`;
const ASSIGN = `${ROOM}/assignment`;
const OPEN = 'Přiřadit člověka';
const CREATE = 'Založit a přiřadit';
const NAME = 'Jméno nového člověka';
const RETURN = 'Vrátit přiřazení';
const TAKEN = 'Tato místnost už má přiřazeného člověka.';

/** Místnost po hovoru ze skrytého čísla: bez člověka a bez kanálu. */
const hiddenRoom: Room = { ...room, person: null, jobs: [], channels: [], reply_channel: null, reply_mode: null };
const dvorak = '0192f0c1-7a3e-7000-8000-000000000009';
const companyPeople = [
  { id: horakova, name: 'Jana Horáková', identifier: '+420 777 123 456' },
  { id: dvorak, name: null, identifier: '+420 603 118 427' },
];
const unanswered = message('customer', 'sms', 'Kape mi baterie, kdy byste mohl?', [4, 15, 20]);

type Reply = { status: number; body?: unknown } | 'network';
type Answers = { people?: (request: Recorded) => Reply; created?: (request: Recorded) => Reply; assigned?: (request: Recorded) => Reply };

const assignment = (moved: number, messages: readonly RoomMessage[]) => ({ status: 200, body: { room_id: 'room-target', person_id: horakova, moved_count: moved, unanswered_messages: messages } });

/**
 * Server místnosti bez člověka s přiřazením: hlavička je bez člověka, dokud přiřazení neprojde,
 * pak (jako server pod starým ID) s Horákovou. Odpovědi lidí, založení a přiřazení dává test.
 */
function serveUnassigned({ people = () => ({ status: 200, body: { people: companyPeople, next_after: null } }), created = () => ({ status: 200, body: { person_id: dvorak } }), assigned = () => assignment(3, [unanswered]) }: Answers = {}) {
  let assignedNow = false;
  const { server, services } = fakeServices((request) => {
    if (request.path.endsWith('/messages')) return { status: 200, body: { messages: [unanswered] } };
    if (request.path === PEOPLE) return request.method === 'GET' ? people(request) : created(request);
    if (request.path === ASSIGN) {
      const reply = assigned(request);
      assignedNow = reply !== 'network' && reply.status === 200;

      return reply;
    }

    return { status: 200, body: assignedNow ? room : hiddenRoom };
  });
  provideServices(services);

  const posts = () => server.requests.filter(({ method }) => method === 'POST');

  return {
    /** Zápisy bez klíče: kam a co. */
    writes: () => posts().map(({ path, body }) => ({ path, body })),
    /** Idempotenční klíče zápisů v pořadí; každý zápis nějaký nese. */
    keys: () => posts().map(({ headers }) => headers.get(IDEMPOTENCY_HEADER) ?? 'chybí'),
  };
}

async function openSheet() {
  const screen = await openRoom();
  await tap(buttonNamed(screen, OPEN));
  await settle();

  return screen;
}

const nameField = (screen: TestInstance) => byType(screen, 'TextInput').find((node) => node.props.accessibilityLabel === NAME);

async function typeName(screen: TestInstance, name: string) {
  await act(async () => nameField(screen)?.props.onChangeText(name));
}

const header = (screen: TestInstance) => visibleToReaderOf(screen).find((node) => node.props.accessibilityRole === 'header')?.props.accessibilityLabel;

it('místnost s člověkem volbu přiřazení nemá', async () => {
  const { services } = fakeServices((request) => (request.path.endsWith('/messages') ? { status: 200, body: { messages: [] } } : { status: 200, body: room }));
  provideServices(services);
  const screen = await openRoom();

  expect(buttonNamed(screen, OPEN)).toBeUndefined();
  expect(textsOf(screen)).not.toContain('Zprávy z téhle místnosti zatím nepatří žádnému člověku.');
});

it('výběr člověka přiřadí místnost jemu; Bára hned řekne, kolik zpráv přibylo a které jsou bez odpovědi', async () => {
  const { writes, keys } = serveUnassigned();
  const screen = await openSheet();

  expect(textsOf(screen)).toEqual(expect.arrayContaining(['Komu místnost patří', 'Jana Horáková', '+420 777 123 456', '+420 603 118 427']));
  await tap(buttonNamed(screen, 'Jana Horáková, +420 777 123 456'));
  await settle();

  expect(writes()).toEqual([{ path: ASSIGN, body: { person_id: horakova } }]);
  expect(keys()).not.toContain('chybí');
  expect(textsOf(screen)).toContain('Zprávy z místnosti (3) má teď Jana Horáková. Bez odpovědi zůstala zpráva (dnes 15:20).\nKape mi baterie, kdy byste mohl?');
  expect(byType(screen, 'Modal')).toEqual([]);
  expect(buttonNamed(screen, OPEN)).toBeUndefined();
  expect(header(screen)).toBe('Jana Horáková, Místnost · Horáková vidí tvoje i Bářiny zprávy');

  await tap(buttonNamed(screen, 'Rozumím'));
  expect(textsOf(screen).some((text) => text.startsWith('Zprávy z místnosti'))).toBe(false);
});

/** Místnost, kterou řemeslník (`taken`: někdo jiný) přiřadil a pak její přiřazení vrátil. */
async function assignAndReturn(taken: boolean) {
  let owned = false;
  const { services } = fakeServices((request) => {
    if (request.path.endsWith('/messages')) return { status: 200, body: { messages: [unanswered] } };
    if (request.path === PEOPLE) return { status: 200, body: { people: companyPeople, next_after: null } };
    if (request.path === ASSIGN) {
      if (request.method !== 'GET') owned = request.method === 'POST';
      if (request.method === 'POST') return taken ? { status: 422, body: { code: 'room_already_assigned', message: TAKEN } } : assignment(3, []);

      return { status: 200, body: { room_id: roomId, target_room_id: 'room-target', moved_count: 3, sent_messages: [], possibly_sent_messages: [], withdrawn_messages: [] } };
    }

    return { status: 200, body: owned ? { ...room, id: 'room-target', assigned_rooms: [{ id: roomId, assigned_at: null }] } : hiddenRoom };
  });
  provideServices(services);
  const screen = await openSheet();
  await tap(buttonNamed(screen, 'Jana Horáková, +420 777 123 456'));
  await settle();
  const before = textsOf(screen);
  await tap(buttonNamed(screen, RETURN));
  await settle();
  const sheet = byType(screen, 'Modal')[0];
  await tap(sheet === undefined ? undefined : buttonNamed(sheet, RETURN));
  await settle();

  return { screen, before };
}

it.each([
  ['přiřadil ho sám', false, 'Zprávy z místnosti (3) má teď Jana Horáková. Bez odpovědi nezůstala žádná.'],
  ['mezitím ho přiřadil někdo jiný', true, TAKEN],
])('po vrácení přiřazení věta o něm zmizí a místnost jde přiřadit znovu: %s', async (_, taken, sentence) => {
  const { screen, before } = await assignAndReturn(taken);

  expect(before).toContain(sentence);
  expect(textsOf(screen)).toContain('Přiřazení je vrácené');
  expect(textsOf(screen)).not.toContain(sentence);
  expect(buttonNamed(screen, OPEN)).toBeDefined();
});

it('člověk bez jména se v seznamu ukáže identifikátorem a věta po přiřazení taky', async () => {
  serveUnassigned({ assigned: () => assignment(1, []) });
  const screen = await openSheet();
  await tap(buttonNamed(screen, '+420 603 118 427'));
  await settle();

  expect(textsOf(screen)).toContain('Zprávu z místnosti má teď +420 603 118 427. Bez odpovědi nezůstala žádná.');
});

it('založení nového člověka ho založí se jménem z pole a místnost přiřadí jemu', async () => {
  const { writes } = serveUnassigned();
  const screen = await openSheet();

  expect(buttonNamed(screen, CREATE)?.props.accessibilityState).toMatchObject({ disabled: true });
  await typeName(screen, '  Eva Kučerová ');
  expect(buttonNamed(screen, CREATE)?.props.accessibilityState).toMatchObject({ disabled: false });
  await tap(buttonNamed(screen, CREATE));
  await settle();

  expect(writes()).toEqual([
    { path: PEOPLE, body: { name: 'Eva Kučerová' } },
    { path: ASSIGN, body: { person_id: dvorak } },
  ]);
  expect(textsOf(screen)).toContain('Zprávy z místnosti (3) má teď Eva Kučerová. Bez odpovědi zůstala zpráva (dnes 15:20).\nKape mi baterie, kdy byste mohl?');
});

const second = message('customer', 'sms', 'Ozvete se?', [4, 15, 40]);

it.each([
  ['žádná zpráva', 0, [], 'Místnost má teď Jana Horáková.', []],
  ['jedna zpráva, zodpovězená', 1, [], 'Zprávu z místnosti má teď Jana Horáková. Bez odpovědi nezůstala žádná.', []],
  ['všechny zodpovězené', 4, [], 'Zprávy z místnosti (4) má teď Jana Horáková. Bez odpovědi nezůstala žádná.', []],
  ['jedna bez odpovědi', 3, [unanswered], 'Zprávy z místnosti (3) má teď Jana Horáková. Bez odpovědi zůstala zpráva (dnes 15:20).', [unanswered]],
  ['dvě bez odpovědi', 5, [unanswered, second], 'Zprávy z místnosti (5) má teď Jana Horáková. Bez odpovědi zůstaly zprávy (dnes 15:20; dnes 15:40).', [unanswered, second]],
])('věta po přiřazení odpovídá větě serveru a datům: %s', async (_, moved, messages, sentence, listed) => {
  serveUnassigned({ assigned: () => assignment(moved, messages) });
  const screen = await openSheet();
  await tap(buttonNamed(screen, 'Jana Horáková, +420 777 123 456'));
  await settle();

  const lines = listed.map(({ body }) => body);
  expect(textsOf(screen)).toContain([sentence, ...lines].join('\n'));
  expect(textsOf(screen).some((text) => text.includes('Přiřadila jsem'))).toBe(false);
});

it('dvojí ťuknutí na řádek pošle jeden požadavek', async () => {
  const { writes } = serveUnassigned();
  const screen = await openSheet();
  const row = buttonNamed(screen, 'Jana Horáková, +420 777 123 456');
  await act(async () => {
    row?.props.onPress();
    row?.props.onPress();
  });
  await settle();

  expect(writes()).toEqual([{ path: ASSIGN, body: { person_id: horakova } }]);
});

it('během přiřazení jsou všechny řádky lidí neaktivní', async () => {
  const choose = vi.fn();
  const state = { open: true, people: assignmentPeople, busy: 'p-horakova', conflict: null, assigned: null, failure: null, choose } as unknown as AssignmentState;
  const screen = await renderNative(<AssignmentPanel unassigned assignment={state} now={new Date()} />);

  const rows = byType(screen, 'Pressable').filter((node) => node.props.accessibilityHint === 'Přiřadí místnost i její zprávy tomuto člověku');
  expect(rows).toHaveLength(assignmentPeople.length);
  expect(rows.map((node) => node.props.disabled)).toEqual(rows.map(() => true));
  expect(rows.map((node) => node.props.accessibilityState)).toEqual(rows.map(() => ({ disabled: true })));
});

it('souběh: místnost mezitím přiřadil někdo jiný; věta serveru zůstane, i když místnost už člověka má, dokud ji řemeslník neodklepne', async () => {
  const { server, services } = fakeServices((request) => {
    if (request.path.endsWith('/messages')) return { status: 200, body: { messages: [unanswered] } };
    if (request.path === PEOPLE) return { status: 200, body: { people: companyPeople, next_after: null } };
    if (request.path === ASSIGN) return { status: 422, body: { code: 'room_already_assigned', message: TAKEN } };

    return { status: 200, body: server.requests.some(({ path }) => path === ASSIGN) ? room : hiddenRoom };
  });
  provideServices(services);
  const screen = await openSheet();
  await tap(buttonNamed(screen, 'Jana Horáková, +420 777 123 456'));
  await settle();

  expect(header(screen)).toBe('Jana Horáková, Místnost · Horáková vidí tvoje i Bářiny zprávy');
  expect(textsOf(screen)).toContain(TAKEN);
  expect(buttonNamed(screen, OPEN)).toBeUndefined();
  await tap(buttonNamed(screen, 'Rozumím'));
  expect(textsOf(screen)).not.toContain(TAKEN);
});

it('odmítnutí serveru se ukáže v listu, místnost zůstane bez člověka a další pokus je nová akce', async () => {
  const { writes, keys } = serveUnassigned({ assigned: () => ({ status: 422, body: { code: 'person_merged', message: 'Tenhle člověk byl sloučený s jiným.' } }) });
  const screen = await openSheet();
  await tap(buttonNamed(screen, 'Jana Horáková, +420 777 123 456'));
  await settle();

  expect(textsOf(screen)).toContain('Tenhle člověk byl sloučený s jiným.');
  expect(byType(screen, 'Modal')).toHaveLength(1);
  await tap(buttonNamed(screen, 'Jana Horáková, +420 777 123 456'));
  await settle();
  const [first, second] = keys();
  expect(writes()).toHaveLength(2);
  expect(second).not.toBe(first);
});

it('po výpadku sítě se zopakuje se stejným klíčem a založený člověk se nezaloží podruhé', async () => {
  let attempts = 0;
  const { writes, keys } = serveUnassigned({ assigned: () => (++attempts === 1 ? 'network' : assignment(3, [])) });
  const screen = await openSheet();
  await typeName(screen, 'Eva Kučerová');
  await tap(buttonNamed(screen, CREATE));
  await settle();

  expect(textsOf(screen)).toContain('Nepodařilo se spojit se serverem. Zkus to znovu.');
  await tap(buttonNamed(screen, CREATE));
  await settle();

  expect(writes()).toEqual([
    { path: PEOPLE, body: { name: 'Eva Kučerová' } },
    { path: ASSIGN, body: { person_id: dvorak } },
    { path: ASSIGN, body: { person_id: dvorak } },
  ]);
  const [created, assigned, retried] = keys();
  expect(retried).toBe(assigned);
  expect(assigned).not.toBe(created);
  expect(textsOf(screen)).toContain('Zprávy z místnosti (3) má teď Eva Kučerová. Bez odpovědi nezůstala žádná.');
});

it('když se lidé nenačtou, list řekne proč a „Zkusit znovu“ je načte', async () => {
  let reads = 0;
  serveUnassigned({ people: () => (++reads === 1 ? { status: 500 } : { status: 200, body: { people: companyPeople, next_after: null } }) });
  const screen = await openSheet();

  expect(textsOf(screen)).toContain('Něco se pokazilo na naší straně. Zkus to znovu.');
  await tap(buttonNamed(screen, 'Zkusit znovu'));
  await settle();
  expect(textsOf(screen)).toContain('Jana Horáková');
});

it('„Další lidé“ dočte další stránku od posledního ID', async () => {
  const queries: Record<string, string>[] = [];
  serveUnassigned({
    people: ({ query }) => {
      queries.push(query);

      return { status: 200, body: query.after ? { people: [companyPeople[1]], next_after: null } : { people: [companyPeople[0]], next_after: horakova } };
    },
  });
  const screen = await openSheet();
  await tap(buttonNamed(screen, 'Další lidé'));
  await settle();

  expect(queries).toEqual([{}, { after: horakova }]);
  expect(textsOf(screen)).toEqual(expect.arrayContaining(['Jana Horáková', '+420 603 118 427']));
  expect(buttonNamed(screen, 'Další lidé')).toBeUndefined();
});
