import { QueryClientProvider } from '@tanstack/react-query';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { networkFailure } from '@/api/rejection';
import { createQueryClient } from '@/query/createQueryClient';
import { settle } from '@/testSupport/conversationScreen';
import { me, type Recorded } from '@/testSupport/fakeServer';
import { fakeServices } from '@/testSupport/fakeServices';
import { nativeSystem, resetNativeSystem } from '@/testSupport/nativeMock';
import { buttonNamed, readableOf, renderNative, tap, textsOf, unmountAll, visibleToReaderOf } from '@/testSupport/renderNative';
import { provideServices } from '@/testSupport/servicesMock';
import { minimumTouchTarget } from '@/ui/theme';
import { hajek, nothingYet, told } from './settingsFixtures';
import { weekLine } from './settingsRows';
import { SettingsSection } from './SettingsSection';
import type { AccountSettings } from './useAccountSettings';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('@/testSupport/nativeMock')).svgMock);
vi.mock('react-native-safe-area-context', async () => (await import('@/testSupport/nativeMock')).safeAreaMock);
vi.mock('expo-router', async () => (await import('@/testSupport/nativeMock')).routerMock);
vi.mock('@/ui/icon/Icon', async () => (await import('@/testSupport/nativeMock')).iconMock);
vi.mock('@/services/ServicesContext', async () => (await import('@/testSupport/servicesMock')).servicesContextMock);

/* Oddíl Nastavení v Účtu (#1062): údaje ke čtení, „Změnit“ otevře rozhovor s Bárou. */

beforeEach(() => resetNativeSystem());
afterEach(unmountAll);

const COMPANY = me.companies[0]!.id;
const SETTINGS_PATH = `/companies/${COMPANY}/settings`;
const FORMS_PATH = '/me/name-forms';
const CHANGE = 'Změnit nastavení přes Báru';

type Reply = { status: number; body?: unknown } | 'network';

async function open(reply: (request: Recorded) => Reply | Promise<Reply>) {
  const { server, services } = fakeServices(reply);
  provideServices(services);
  await services.session.signedIn('t-1');
  const screen = await renderNative(
    <QueryClientProvider client={createQueryClient()}>
      <SettingsSection companyId={COMPANY} />
    </QueryClientProvider>,
  );
  await settle();

  return { screen, server };
}

const serving = (settings: AccountSettings, forms: Reply = { status: 200, body: hajek }) => (request: Recorded): Reply =>
  request.path === '/me' ? { status: 200, body: me } : request.path === SETTINGS_PATH ? { status: 200, body: settings } : request.path === FORMS_PATH ? forms : { status: 404 };
type Screen = Awaited<ReturnType<typeof open>>['screen'];
const labels = (screen: Screen) => readableOf(screen).map((node) => String(node.props.accessibilityLabel));

it('čte nastavení a tvary jména a ukáže všechno, co o sobě řemeslník řekl', async () => {
  const { screen, server } = await open(serving(told));

  expect(server.requests.filter(({ path }) => [SETTINGS_PATH, FORMS_PATH].includes(path)).map(({ method, path }) => `${method} ${path}`).sort()).toEqual([`GET ${SETTINGS_PATH}`, `GET ${FORMS_PATH}`]);
  expect(labels(screen)).toEqual(
    expect.arrayContaining([
      'Bára, ženský hlas, Jméno a hlas',
      'Tykání, Oslovení',
      'pane Hájku, Oslovení v rozhovoru',
      'Hájka, Hájkovi, Hájka, Hájkem, Tvary jména (2., 3., 4. a 7. pád)',
      'po–čt 8:00–16:00, pá 8:00–12:00, Pracovní doba',
      'podlahář, Obor',
      'Brno a okolí, Region',
      'Krátká 3, 602 00 Brno, Výchozí místo',
    ]),
  );
});

it('co člověk zatím neřekl, říká „Zatím neřečeno“; vykání a tvary jména, které model nenavrhl, taky', async () => {
  const { screen } = await open(serving(nothingYet, { status: 200, body: { name: 'Josef Novák', short_name: null, initial: null, name_forms: null } }));

  expect(labels(screen)).toEqual(
    expect.arrayContaining(['Vykání, Oslovení', 'Zatím neřečeno, Oslovení v rozhovoru', 'Zatím neřečeno, Tvary jména (2., 3., 4. a 7. pád)', 'Zatím neřečeno, Pracovní doba', 'Zatím neřečeno, Obor', 'Zatím neřečeno, Region', 'Zatím neřečeno, Výchozí místo']),
  );
});

it('když se tvary jména nenačtou, řekne to s „Zkusit znovu“, řádek tvarů nemá a ostatní údaje zůstanou; po zdaru se tvary objeví', async () => {
  let forms: Reply = 'network';
  const { screen } = await open((request) => (request.path === FORMS_PATH ? forms : serving(told)(request)));

  expect(textsOf(screen)).toContain(networkFailure.message);
  expect(labels(screen)).toEqual(expect.arrayContaining(['podlahář, Obor']));
  expect(labels(screen).join('|')).not.toContain('Tvary jména');
  expect(labels(screen).join('|')).not.toContain('Zatím neřečeno, Tvary');

  forms = { status: 200, body: hajek };
  await tap(buttonNamed(screen, 'Zkusit znovu'));
  await settle();

  expect(textsOf(screen)).not.toContain(networkFailure.message);
  expect(labels(screen)).toContain('Hájka, Hájkovi, Hájka, Hájkem, Tvary jména (2., 3., 4. a 7. pád)');
});

it('dokud se tvary jména čtou, nic se neukazuje (žádné „Zatím neřečeno“), jen načítání', async () => {
  const { screen } = await open((request) => request.path === FORMS_PATH ? new Promise<Reply>(() => undefined) : serving(told)(request));

  expect(labels(screen).join('|')).not.toContain('Zatím neřečeno');
  expect(labels(screen).join('|')).not.toContain('Obor');
  expect(buttonNamed(screen, CHANGE)).toBeUndefined();
});

it('oslovení, které aplikace nezná (novější server), nemá řádek a nehlásí „Zatím neřečeno“', async () => {
  const { screen } = await open(serving({ ...told, address: 'casual' as never }));

  expect(labels(screen).filter((label) => label.endsWith(', Oslovení'))).toEqual([]);
  expect(labels(screen)).toContain('pane Hájku, Oslovení v rozhovoru');
});

it.each([
  ['dny se stejnou dobou se spojí a dopoledne je zvlášť', [1, 2, 3].map((day) => ({ day, ranges: [{ from: '07:30', to: '12:00' }, { from: '13:00', to: '16:00' }] })), 'po–st 7:30–12:00 a 13:00–16:00'],
  ['den mezi stejnými dny spojení přeruší', [{ day: 1, ranges: [{ from: '08:00', to: '16:00' }] }, { day: 3, ranges: [{ from: '08:00', to: '16:00' }] }], 'po 8:00–16:00, st 8:00–16:00'],
  ['dny bez úseků se nevypíšou a týden bez nich je prázdný', [{ day: 2, ranges: [] }], null],
])('pracovní týden: %s', (_name, days, expected) => {
  expect(weekLine(days)).toBe(expected);
});

it('„Změnit“ otevře rozhovor s Bárou, druhé ťuknutí už nic neudělá a nic se nepošle na server', async () => {
  const { screen, server } = await open(serving(told));
  const change = buttonNamed(screen, CHANGE);

  await tap(change);
  await tap(change);

  expect(nativeSystem.navigations).toEqual([{ method: 'dismissTo', href: '/' }]);
  expect(server.requests.every(({ method }) => method === 'GET')).toBe(true);
});

it('je jen ke čtení: jediné tlačítko je „Změnit“ s dotykovým cílem aspoň 44 bodů, žádné pole k psaní', async () => {
  const { screen } = await open(serving(told));
  const buttons = visibleToReaderOf(screen).filter((node) => node.props.accessibilityRole === 'button');

  expect(buttons.map(({ props }) => props.accessibilityLabel)).toEqual([CHANGE]);
  expect(visibleToReaderOf(screen).filter((node) => node.type === 'TextInput')).toEqual([]);
  const style = Object.assign({}, ...[buttons[0]!.props.style].flat(Infinity).filter(Boolean)) as { minHeight?: number; height?: number };
  const slop = buttons[0]!.props.hitSlop as number | undefined;
  expect((style.minHeight ?? style.height ?? 0) + 2 * (slop ?? 0)).toBeGreaterThanOrEqual(minimumTouchTarget);
});

it('když se nastavení nenačte, řekne to a „Zkusit znovu“ ho načte; „Změnit“ bez údajů není', async () => {
  let reply: Reply = 'network';
  const { screen } = await open((request) => (request.path === SETTINGS_PATH ? reply : request.path === FORMS_PATH ? { status: 200, body: hajek } : { status: 200, body: me }));

  expect(textsOf(screen)).toContain(networkFailure.message);
  expect(buttonNamed(screen, CHANGE)).toBeUndefined();

  reply = { status: 200, body: told };
  await tap(buttonNamed(screen, 'Zkusit znovu'));
  await settle();

  expect(textsOf(screen)).not.toContain(networkFailure.message);
  expect(buttonNamed(screen, CHANGE)).toBeDefined();
});
