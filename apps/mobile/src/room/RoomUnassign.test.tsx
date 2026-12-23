import { act } from 'react';
import type { TestInstance } from 'test-renderer';
import { expect, it, vi } from 'vitest';
import { IDEMPOTENCY_HEADER } from '@/api/idempotency/idempotencyMiddleware';
import type { Recorded } from '@/testSupport/fakeServer';
import { fakeServices } from '@/testSupport/fakeServices';
import { nativeSystem } from '@/testSupport/nativeMock';
import { buttonNamed, byLabel, byType, tap, textsOf } from '@/testSupport/renderNative';
import { company, floor, later, message, openRoom, room, roomId, setUpRoomScreen, settle } from '@/testSupport/roomScreen';
import { provideServices } from '@/testSupport/servicesMock';
import type { ReturnableRoom, Unassignment } from './assignment/unassign/unassignSource';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('@/testSupport/nativeMock')).svgMock);
vi.mock('react-native-safe-area-context', async () => (await import('@/testSupport/nativeMock')).safeAreaMock);
vi.mock('expo-router', async () => (await import('@/testSupport/nativeMock')).routerMock);
vi.mock('@/ui/icon/Icon', async () => (await import('@/testSupport/nativeMock')).iconMock);
vi.mock('@/services/ServicesContext', async () => (await import('@/testSupport/servicesMock')).servicesContextMock);

setUpRoomScreen();

const RETURN = 'Vrátit přiřazení';
const GONE = 'Tohle přiřazení už je vrácené, zprávy jsou zpátky mezi nepřiřazenými.';
const OFFLINE = 'Nepodařilo se spojit se serverem. Zkus to znovu.';
const anonymous = 'room-anonymous';
const assignmentOf = (id: string) => `/companies/${company}/rooms/${id}/assignment`;
const returnable: ReturnableRoom = { id: anonymous, assigned_at: new Date(2026, 10, 4, 9, 38).toISOString() };

const sent = message('assistant', 'sms', 'Přijedu ve čtvrtek.', [4, 15, 20]);
const maybe = { ...message('assistant', 'sms', 'Hodí se 9:00?', [4, 15, 30]), status: 'unknown' as const };
const waiting = { ...message('assistant', 'sms', 'Přivezu i sifon.', [4, 15, 50]), status: 'queued' as const };
const facts = (overrides: Partial<Unassignment> = {}): Unassignment => ({ room_id: anonymous, target_room_id: roomId, moved_count: 3, sent_messages: [sent], possibly_sent_messages: [maybe], withdrawn_messages: [waiting], ...overrides });

type Reply = { status: number; body?: unknown } | 'network';
type Answers = { rooms?: readonly ReturnableRoom[]; preview?: (request: Recorded) => Reply | Promise<Reply>; returned?: (request: Recorded) => Reply | Promise<Reply> };

const refused: Reply = { status: 422, body: { code: 'room_not_assigned', message: 'Tato místnost nemá přiřazeného člověka.' } };

/** Server místnosti člověka s přiřazenými místnostmi; vrácené (i jinde) v ní po dalším čtení nejsou. */
function serveAssigned({ rooms = [returnable], preview = () => ({ status: 200, body: facts() }), returned = () => ({ status: 200, body: facts() }) }: Answers = {}) {
  const gone = new Set<string>();
  const { server, services } = fakeServices(async (request) => {
    if (request.path.endsWith('/messages')) return { status: 200, body: { messages: [sent] } };
    const asked = rooms.find(({ id }) => request.path === assignmentOf(id));
    if (asked !== undefined) {
      const reply = await (request.method === 'GET' ? preview(request) : returned(request));
      if (reply === refused || (request.method === 'DELETE' && reply !== 'network' && reply.status === 200)) gone.add(asked.id);

      return reply;
    }
    const left = rooms.filter(({ id }) => !gone.has(id));

    return { status: 200, body: left.length === 0 ? room : { ...room, assigned_rooms: left } };
  });
  provideServices(services);
  const of = (method: string, end: string) => server.requests.filter((request) => request.method === method && request.path.endsWith(end));

  return { previews: () => of('GET', '/assignment'), returns: () => of('DELETE', '/assignment'), reads: () => of('GET', '/messages') };
}

/** Potvrzení je v listu, tlačítko se stejným popiskem i pod hlavičkou. */
const confirmButton = (screen: TestInstance) => {
  const sheet = byType(screen, 'Modal')[0];

  return sheet === undefined ? undefined : buttonNamed(sheet, RETURN);
};

async function openSheet(jobId: string | null = null) {
  const screen = await openRoom(jobId);
  await tap(buttonNamed(screen, RETURN));
  await settle();

  return screen;
}

async function confirm(screen: TestInstance) {
  await tap(confirmButton(screen));
  await settle();
}

it('místnost bez přiřazení k vrácení tlačítko nemá', async () => {
  serveAssigned({ rooms: [] });
  const screen = await openRoom();

  expect(buttonNamed(screen, RETURN)).toBeUndefined();
});

it('potvrzení ukáže fakta ze serveru, nic nezapíše, a „Nechat, jak je“ odejde beze změny', async () => {
  const { previews, returns } = serveAssigned();
  const screen = await openSheet();

  expect(textsOf(screen)).toEqual(
    expect.arrayContaining([
      '3 zprávy se vrátí mezi nepřiřazené.',
      'Tohle už odešlo a zpátky to nejde:',
      'dnes 15:20 · Přijedu ve čtvrtek.',
      'Tohle už možná odešlo, jistě to nevím:',
      'dnes 15:30 · Hodí se 9:00?',
      'Tyhle Bářiny odpovědi ještě čekají a zastaví se:',
      'dnes 15:50 · Přivezu i sifon.',
    ]),
  );
  expect(previews()).toHaveLength(1);
  await tap(buttonNamed(screen, 'Nechat, jak je'));
  expect(byType(screen, 'Modal')).toEqual([]);
  expect(returns()).toEqual([]);
  expect(buttonNamed(screen, RETURN)).toBeDefined();
});

it('když podle serveru nic neodešlo ani nečeká, potvrzení to řekne a nadpisy seznamů nemá', async () => {
  serveAssigned({ preview: () => ({ status: 200, body: facts({ moved_count: 1, sent_messages: [], possibly_sent_messages: [], withdrawn_messages: [] }) }) });
  const texts = textsOf(await openSheet());

  expect(texts).toEqual(expect.arrayContaining(['1 zpráva se vrátí mezi nepřiřazené.', 'Nevím o žádné odpovědi na tyhle zprávy, která by už odešla.', 'Žádné Bářiny odpovědi na ně nečekají.']));
  expect(texts.filter((text) => text.endsWith(':'))).toEqual([]);
});

it('dokud náhled nepřijde, potvrdit nejde', async () => {
  const reply = later<Reply>();
  const { returns } = serveAssigned({ preview: () => reply.promise });
  const screen = await openSheet();

  expect(byLabel(screen, 'Zjišťuju, co už odešlo')).toBeDefined();
  expect(confirmButton(screen)?.props.accessibilityState).toMatchObject({ disabled: true });
  await act(async () => reply.release({ status: 200, body: facts() }));
  await settle();
  expect(confirmButton(screen)?.props.accessibilityState).toMatchObject({ disabled: false });
  expect(nativeSystem.announcements).toContain('3 zprávy se vrátí mezi nepřiřazené.');
  expect(returns()).toEqual([]);
});

it('po vrácení ukáže skutečný výsledek z odpovědi, ne náhled, a místnost načte znovu', async () => {
  const { returns, reads } = serveAssigned({ returned: () => ({ status: 200, body: facts({ sent_messages: [sent, { ...waiting, status: 'sent' }], possibly_sent_messages: [], withdrawn_messages: [] }) }) });
  const screen = await openSheet();
  const before = reads().length;
  await confirm(screen);

  expect(returns().map(({ headers }) => headers.get(IDEMPOTENCY_HEADER))).toEqual([expect.any(String)]);
  const texts = textsOf(screen);
  expect(texts).toEqual(expect.arrayContaining(['Přiřazení je vrácené', '3 zprávy jsou zpátky mezi nepřiřazenými.', 'Tohle odešlo a zpátky to nejde:', 'dnes 15:50 · Přivezu i sifon.']));
  expect(texts).not.toContain('Tyhle Bářiny odpovědi se zastavily a neodejdou:');
  expect(reads().length).toBeGreaterThan(before);
  expect(nativeSystem.announcements).toContain('3 zprávy jsou zpátky mezi nepřiřazenými. Tohle odešlo a zpátky to nejde: Přijedu ve čtvrtek. Přivezu i sifon.');

  await tap(buttonNamed(screen, 'Rozumím'));
  expect(byType(screen, 'Modal')).toEqual([]);
  expect(buttonNamed(screen, RETURN)).toBeUndefined();
});

it('z výsledku jde otevřít vrácenou místnost', async () => {
  serveAssigned();
  const screen = await openSheet();
  await confirm(screen);
  await tap(buttonNamed(screen, 'Otevřít vrácenou místnost'));

  expect(nativeSystem.navigations).toEqual([{ method: 'push', href: { pathname: '/(app)/companies/[company]/rooms/[room]', params: { company, room: anonymous } } }]);
  expect(byType(screen, 'Modal')).toEqual([]);
});

it('obrazovka otevřená pod vrácenou místností ji neotvírá znovu a zúžení na zakázku člověka zruší', async () => {
  const { reads } = serveAssigned({ rooms: [{ ...returnable, id: roomId }], returned: () => ({ status: 200, body: facts({ room_id: roomId }) }) });
  const screen = await openSheet(floor);
  await confirm(screen);

  expect(buttonNamed(screen, 'Rozumím')).toBeDefined();
  expect(buttonNamed(screen, 'Otevřít vrácenou místnost')).toBeUndefined();
  expect(reads().map(({ query }) => query.job_id)).toEqual([floor, undefined]);
});

it('během odesílání je potvrzení neaktivní a dvojí ťuknutí pošle jeden požadavek; zavřený list se otevře s výsledkem', async () => {
  const reply = later<Reply>();
  const { returns } = serveAssigned({ returned: () => reply.promise });
  const screen = await openSheet();
  const button = confirmButton(screen);
  await act(async () => {
    button?.props.onPress();
    button?.props.onPress();
  });
  await settle();

  expect(returns()).toHaveLength(1);
  expect(confirmButton(screen)?.props.accessibilityState).toMatchObject({ disabled: true, busy: true });
  expect(buttonNamed(screen, 'Nechat, jak je')?.props.accessibilityState).toMatchObject({ disabled: true });
  await act(async () => byType(screen, 'Modal')[0]?.props.onRequestClose());
  expect(byType(screen, 'Modal')).toEqual([]);

  await act(async () => reply.release({ status: 200, body: facts() }));
  await settle();
  expect(textsOf(screen)).toContain('3 zprávy jsou zpátky mezi nepřiřazenými.');
});

it('Zpět během vrácení se zavřeným listem místnost neopustí a list znovu ukáže; po doběhnutí už odejde', async () => {
  const reply = later<Reply>();
  serveAssigned({ returned: () => reply.promise });
  const screen = await openSheet();
  await confirm(screen);
  await act(async () => byType(screen, 'Modal')[0]?.props.onRequestClose());
  await tap(buttonNamed(screen, 'Zpět k Báře'));

  expect(nativeSystem.navigations).toEqual([]);
  expect(confirmButton(screen)?.props.accessibilityState).toMatchObject({ busy: true });
  await act(async () => reply.release({ status: 200, body: facts() }));
  await settle();
  await tap(buttonNamed(screen, 'Rozumím'));
  await tap(buttonNamed(screen, 'Zpět k Báře'));
  expect(nativeSystem.navigations).toEqual([{ method: 'back' }]);
});

it('bez sítě řekne proč a potvrzení znovu nese stejný klíč', async () => {
  let attempts = 0;
  const { returns } = serveAssigned({ returned: () => (++attempts === 1 ? 'network' : { status: 200, body: facts() }) });
  const screen = await openSheet();
  await confirm(screen);

  expect(textsOf(screen)).toEqual(expect.arrayContaining([OFFLINE, 'dnes 15:20 · Přijedu ve čtvrtek.']));
  await confirm(screen);
  const [first, second] = returns().map(({ headers }) => headers.get(IDEMPOTENCY_HEADER));
  expect(second).toBe(first);
  expect(textsOf(screen)).toContain('Přiřazení je vrácené');
});

it('odmítnutí serveru se ukáže v listu a další pokus je nová akce', async () => {
  const { returns } = serveAssigned({ returned: () => ({ status: 422, body: { code: 'person_merged', message: 'Člověk je sloučený s jiným.' } }) });
  const screen = await openSheet();
  await confirm(screen);
  expect(textsOf(screen)).toContain('Člověk je sloučený s jiným.');
  await confirm(screen);

  const [first, second] = returns().map(({ headers }) => headers.get(IDEMPOTENCY_HEADER));
  expect(second).not.toBe(first);
});

it('náhled bez sítě nejde potvrdit; „Zkusit znovu“ ho načte', async () => {
  let reads = 0;
  serveAssigned({ preview: () => (++reads === 1 ? 'network' : { status: 200, body: facts() }) });
  const screen = await openSheet();

  expect(textsOf(screen)).toContain(OFFLINE);
  expect(confirmButton(screen)).toBeUndefined();
  await tap(buttonNamed(screen, 'Zkusit znovu'));
  await settle();
  expect(textsOf(screen)).not.toContain(OFFLINE);
  expect(confirmButton(screen)?.props.accessibilityState).toMatchObject({ disabled: false });
});

it.each([
  ['už při náhledu', { preview: () => refused }],
  ['až při potvrzení', { returned: () => refused }],
])('přiřazení vrácené jinde (%s): řekne to a místnost načte znovu', async (_, answers: Answers) => {
  const { reads } = serveAssigned(answers);
  const screen = await openSheet();
  if (confirmButton(screen) !== undefined) await confirm(screen);

  expect(textsOf(screen)).toContain(GONE);
  expect(reads().length).toBeGreaterThan(1);
  await tap(buttonNamed(screen, 'Rozumím'));
  expect(buttonNamed(screen, RETURN)).toBeUndefined();
});

it('víc přiřazení: řemeslník vybere podle času a vrátí jen to vybrané', async () => {
  const older: ReturnableRoom = { id: 'room-older', assigned_at: null };
  const { previews, returns } = serveAssigned({ rooms: [returnable, older] });
  const screen = await openSheet();

  expect(previews()).toEqual([]);
  expect(buttonNamed(screen, 'Přiřazeno dnes 9:38')).toBeDefined();
  await tap(buttonNamed(screen, 'Starší přiřazení'));
  await settle();
  await confirm(screen);
  expect(previews().map(({ path }) => path)).toEqual([assignmentOf('room-older')]);
  expect(returns().map(({ path }) => path)).toEqual([assignmentOf('room-older')]);
});
