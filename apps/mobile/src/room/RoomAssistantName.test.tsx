import type { TestInstance } from 'test-renderer';
import { expect, it, vi } from 'vitest';
import type { Me } from '@/session/Session';
import { SessionAssistant } from '@/session/assistant/SessionAssistant';
import { me, tomasAssistant as tomas } from '@/testSupport/fakeServer';
import { fakeServices } from '@/testSupport/fakeServices';
import { buttonNamed, renderNative, tap, textsOf } from '@/testSupport/renderNative';
import { history, layOut, room, roomElement, settle, setUpRoomScreen } from '@/testSupport/roomScreen';
import { provideServices } from '@/testSupport/servicesMock';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('@/testSupport/nativeMock')).svgMock);
vi.mock('react-native-safe-area-context', async () => (await import('@/testSupport/nativeMock')).safeAreaMock);
vi.mock('expo-router', async () => (await import('@/testSupport/nativeMock')).routerMock);
vi.mock('@/ui/icon/Icon', async () => (await import('@/testSupport/nativeMock')).iconMock);
vi.mock('@/services/ServicesContext', async () => (await import('@/testSupport/servicesMock')).servicesContextMock);

setUpRoomScreen();

const [company] = me.companies;
const preview = { room_id: 'room-anonymous', target_room_id: room.id, moved_count: 1, sent_messages: [], possibly_sent_messages: [], withdrawn_messages: [] };
const refused = { ...room, person: room.person === null ? null : { ...room.person, contact_refused: true } };

/** Místnost zákaznice se zákazem kontaktu, jak ji vidí přihlášený řemeslník firmy s parťákem `assistant`. */
async function open(assistant: Me['companies'][number]['assistant'], shownRoom: typeof room = refused) {
  const { services } = fakeServices((request) => {
    if (request.path === '/me') return { status: 200, body: { ...me, companies: [{ ...company, assistant }] } };

    if (request.path.endsWith('/assignment')) return { status: 200, body: preview };

    return { status: 200, body: request.path.endsWith('/messages') ? { messages: history } : shownRoom };
  });
  provideServices(services);
  await services.session.signedIn('t-1');
  const screen = await renderNative(<SessionAssistant>{roomElement()}</SessionAssistant>);
  await settle();
  await layOut(screen);

  return screen;
}

/** Všechno, co je v místnosti napsané a co má popisek pro čtečku. */
const shownAndHeard = (screen: TestInstance) => [
  ...textsOf(screen),
  ...screen.queryAll((node) => typeof node.props.accessibilityLabel === 'string').map((node) => String(node.props.accessibilityLabel)),
];

it('firma s parťákem Tomáš má v místnosti jeho jméno ve správných tvarech a „Bára“ nikde (#457)', async () => {
  const all = shownAndHeard(await open(tomas));

  expect(all).toContain('Zpět k Tomášovi');
  expect(all).toContain('Místnost · Horáková vidí tvoje i Tomášovy zprávy');
  expect(all).toContain('Horáková nechce zprávy od Tomáše. Od tebe zpráva odejde.');
  expect(all.filter((text) => text.startsWith('Tomáš, AI za tebe') && text.endsWith(': Chodbu pan Hájek doměří v sobotu.'))).toHaveLength(1);
  expect(all.filter((text) => text.includes('Bár') || text.includes('Bář'))).toEqual([]);
});

it('zákaz u zákazníka, kterému nejde psát, mluví taky jménem parťáka', async () => {
  const all = shownAndHeard(await open(tomas, { ...refused, channels: [] }));

  expect(all).toContain('Horáková nechce zprávy od Tomáše.');
  expect(all.filter((text) => text.includes('Bár') || text.includes('Bář'))).toEqual([]);
});

it('vrácení přiřazení mluví o odpovědích parťáka jeho jménem', async () => {
  const screen = await open(tomas, { ...room, assigned_rooms: [{ id: preview.room_id, assigned_at: null }] });
  await tap(buttonNamed(screen, 'Vrátit přiřazení'));
  await settle();

  expect(textsOf(screen)).toContain('Žádné Tomášovy odpovědi na ně nečekají.');
});

it('výchozí firma vidí místnost beze změny', async () => {
  const all = shownAndHeard(await open(company.assistant));

  expect(all).toContain('Zpět k Báře');
  expect(all).toContain('Místnost · Horáková vidí tvoje i Bářiny zprávy');
  expect(all).toContain('Horáková nechce zprávy od Báry. Od tebe zpráva odejde.');
  expect(all.filter((text) => text.startsWith('Bára, AI za tebe') && text.endsWith(': Chodbu pan Hájek doměří v sobotu.'))).toHaveLength(1);
});
