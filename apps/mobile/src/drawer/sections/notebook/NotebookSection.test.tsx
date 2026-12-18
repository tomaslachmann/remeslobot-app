import { QueryClientProvider } from '@tanstack/react-query';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { IDEMPOTENCY_HEADER } from '@/api/idempotency/idempotencyMiddleware';
import { networkFailure } from '@/api/rejection';
import { createQueryClient } from '@/query/createQueryClient';
import { COMPANY, settle } from '@/testSupport/conversationScreen';
import type { Recorded } from '@/testSupport/fakeServer';
import { fakeServices } from '@/testSupport/fakeServices';
import { nativeSystem, resetNativeSystem } from '@/testSupport/nativeMock';
import { buttonNamed, byLabel, byType, readableOf, renderNative, tap, textsOf, unmountAll } from '@/testSupport/renderNative';
import { provideServices } from '@/testSupport/servicesMock';
import { DrawerSectionScreen } from '../../section/DrawerSectionScreen';
import { WholeDrawerScreen } from '../../whole/WholeDrawerScreen';
import { allDone, emptyNotebook, glue, GLUE, notebook, SILICONE, TILES } from './notebookFixtures';
import type { DrawerNotebook } from './NotebookContent';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('@/testSupport/nativeMock')).svgMock);
vi.mock('react-native-safe-area-context', async () => (await import('@/testSupport/nativeMock')).safeAreaMock);
vi.mock('expo-router', async () => (await import('@/testSupport/nativeMock')).routerMock);
vi.mock('@/ui/icon/Icon', async () => (await import('@/testSupport/nativeMock')).iconMock);
vi.mock('@/services/ServicesContext', async () => (await import('@/testSupport/servicesMock')).servicesContextMock);

beforeEach(() => resetNativeSystem());
afterEach(unmountAll);

const NOTEBOOK_PATH = `/companies/${COMPANY}/drawer/notebook`;
const stateOf = (id: string) => `${NOTEBOOK_PATH}/entries/${id}/state`;
const CANCELLED = 'Tahle věc je zrušená, odškrtnout ani vrátit ji tady nejde.';

type Reply = { status: number; body?: unknown } | 'network';

/** Přihrádka Zápisník nad falešným serverem; `read` odpovídá na čtení, `change` na ťuknutí na věc. */
async function openNotebook(read: (request: Recorded) => Reply, change: (request: Recorded) => Reply = () => ({ status: 200, body: {} })) {
  const { server, services } = fakeServices((request) => (request.method === 'PUT' ? change(request) : read(request)));
  provideServices(services);
  const screen = await renderNative(
    <QueryClientProvider client={createQueryClient()}>
      <DrawerSectionScreen companyId={COMPANY} name="notebook" />
    </QueryClientProvider>,
  );
  await settle();

  return {
    screen,
    reads: () => server.requests.filter(({ method, path }) => method === 'GET' && path === NOTEBOOK_PATH).length,
    puts: () => server.requests.filter(({ method }) => method === 'PUT').map(({ path, body, headers }) => ({ path, body, key: headers.get(IDEMPOTENCY_HEADER) })),
  };
}

const serving = (body: DrawerNotebook) => () => ({ status: 200, body });
const checkboxes = (screen: Awaited<ReturnType<typeof openNotebook>>['screen']) =>
  readableOf(screen)
    .filter((node) => node.props.accessibilityRole === 'checkbox')
    .map((node) => [node.props.accessibilityLabel, node.props.accessibilityState.checked]);
const GLUE_ROW = 'Lepidlo na obklady, 2 ks';
const SILICONE_ROW = 'Silikon bílý, Koupelna Novák';
const TILES_ROW = 'Obklady 30×60, 12 m²';

it('čte zápisník firmy jednou a ukáže seznamy podle jmen z dat; věci jsou zaškrtávátka se stavem, hotové pod nadpisem s celkovým počtem', async () => {
  const { screen, reads } = await openNotebook(serving(notebook));

  expect(reads()).toBe(1);
  expect(textsOf(screen)).toEqual(expect.arrayContaining(['Nákup · 2', 'Hotovo · 10', 'Půjčovna · 1']));
  expect(textsOf(screen)).not.toContain('Hotovo · 0');
  expect(checkboxes(screen)).toEqual([
    [GLUE_ROW, false],
    [SILICONE_ROW, false],
    [TILES_ROW, true],
    ['Zavolat do půjčovny kvůli štafli', false],
  ]);
});

it('seznam jen s hotovými věcmi nese jen jméno bez počtu otevřených', async () => {
  const { screen } = await openNotebook(serving(allDone));

  expect(textsOf(screen)).toEqual(expect.arrayContaining(['Nákup', 'Hotovo · 1']));
  expect(checkboxes(screen)).toEqual([[TILES_ROW, true]]);
});

it('ťuknutí odškrtne otevřenou věc jednou: pošle cílový stav a klíč, druhé ťuknutí během změny nic neposlá, pak se zápisník přečte znovu', async () => {
  let arrive: (reply: Reply) => void = () => undefined;
  const { screen, reads, puts } = await openNotebook(serving(notebook), () => new Promise<Reply>((resolve) => (arrive = resolve)) as never);

  await tap(byLabel(screen, GLUE_ROW));
  await tap(byLabel(screen, GLUE_ROW));
  await tap(byLabel(screen, SILICONE_ROW));

  expect(puts()).toEqual([{ path: stateOf(GLUE), body: { state: 'done' }, key: expect.stringMatching(/^uuid-/) }]);
  expect(byLabel(screen, GLUE_ROW)?.props.accessibilityState).toEqual({ checked: false, disabled: true });

  arrive({ status: 200, body: {} });
  await settle();

  expect(puts()).toHaveLength(1);
  expect(reads()).toBe(2);
});

it('ťuknutí na odškrtnutou věc ji vrátí mezi otevřené', async () => {
  const { screen, puts } = await openNotebook(serving(notebook));

  await tap(byLabel(screen, TILES_ROW));

  expect(puts()).toEqual([{ path: stateOf(TILES), body: { state: 'open' }, key: expect.stringMatching(/^uuid-/) }]);
});

it('bez sítě se změna řekne větou a nic se neuloží ani nezařadí; opakování téže věci nese stejný klíč, jiná věc nový', async () => {
  const replies: Reply[] = ['network', 'network'];
  const { screen, reads, puts } = await openNotebook(serving(notebook), () => replies.shift() ?? { status: 200, body: {} });

  await tap(byLabel(screen, GLUE_ROW));
  await settle();
  expect(textsOf(screen)).toContain(networkFailure.message);
  expect(reads()).toBe(1);

  await tap(byLabel(screen, GLUE_ROW));
  await settle();
  await tap(byLabel(screen, SILICONE_ROW));
  await settle();

  const [first, again, other] = puts();
  expect(puts().map(({ path }) => path)).toEqual([stateOf(GLUE), stateOf(GLUE), stateOf(SILICONE)]);
  expect(again?.key).toBe(first?.key);
  expect(other?.key).not.toBe(first?.key);
  expect(textsOf(screen)).not.toContain(networkFailure.message);
});

it('zrušenou věc server odmítne a přihrádka řekne jeho větu celou; zápisník se načte znovu, ať věc zmizí', async () => {
  const { screen, reads } = await openNotebook(serving(notebook), () => ({ status: 422, body: { code: 'entry_cancelled', message: CANCELLED } }));

  await tap(byLabel(screen, GLUE_ROW));
  await settle();

  expect(textsOf(screen)).toContain(CANCELLED);
  expect(reads()).toBe(2);
  // Věta je přilepená nad lištou dole, ne v posuvném obsahu, takže ji řemeslník uvidí i s odscrollovaným seznamem.
  const [scrolling] = byType(screen, 'ScrollView');
  expect(scrolling && textsOf(scrolling)).not.toContain(CANCELLED);
  expect(nativeSystem.announcements).toContain(CANCELLED);
});

it('prázdný zápisník řekne, jak věci přibývají (větou Báře), a nemá žádný formulář přidání', async () => {
  const { screen } = await openNotebook(serving(emptyNotebook));

  expect(textsOf(screen)).toEqual(expect.arrayContaining(['Zápisník je zatím prázdný', 'Řekni mi, co máš koupit, co udělat nebo co ti mám připomenout, a zapíšu to sem.']));
  expect(checkboxes(screen)).toEqual([]);
});

it('když čtení spadne, přihrádka to řekne místo seznamů a „Zkusit znovu“ načte zápisník', async () => {
  let fail = true;
  const { screen, reads } = await openNotebook(() => (fail ? 'network' : { status: 200, body: notebook }));

  expect(textsOf(screen)).toContain(networkFailure.message);
  expect(checkboxes(screen)).toEqual([]);
  fail = false;
  await tap(buttonNamed(screen, 'Zkusit znovu'));
  await settle();

  expect(reads()).toBe(2);
  expect(textsOf(screen)).toContain('Nákup · 2');
});

async function openTiles(count: number | undefined) {
  const { services } = fakeServices(() => ({ status: 200, body: { today: '2026-12-18', recent_days: [], sections: [{ name: 'notebook', ...(count === undefined ? {} : { count }) }] } }));
  provideServices(services);
  const screen = await renderNative(
    <QueryClientProvider client={createQueryClient()}>
      <WholeDrawerScreen companyId={COMPANY} />
    </QueryClientProvider>,
  );
  await settle();

  return screen;
}

it.each([
  [0, 'nic otevřeného'],
  [1, '1 otevřená věc'],
  [3, '3 otevřené věci'],
  [12, '12 otevřených věcí'],
])('dlaždice v celém šuplíku řekne počet otevřených věcí (%i) slovy „%s“', async (count, words) => {
  const screen = await openTiles(count);

  expect(byLabel(screen, `Zápisník, ${words}`)).toBeDefined();
});

it('dlaždice bez počtu ze serveru nemá údaj', async () => {
  expect(byLabel(await openTiles(undefined), 'Zápisník')).toBeDefined();
});

it('řádek je neaktivní i během znovunačtení po odpovědi serveru, takže ťuknutí se nezahodí tiše', async () => {
  let arrive: (reply: Reply) => void = () => undefined;
  let reading = 0;
  const { screen, puts } = await openNotebook(() => {
    reading += 1;

    return reading === 1 ? { status: 200, body: notebook } : (new Promise<Reply>((resolve) => (arrive = resolve)) as never);
  });

  await tap(byLabel(screen, GLUE_ROW));
  await settle();

  expect(byLabel(screen, GLUE_ROW)?.props.accessibilityState).toEqual({ checked: false, disabled: true });
  expect(byLabel(screen, SILICONE_ROW)?.props.accessibilityState.disabled).toBe(false);

  arrive({ status: 200, body: notebook });
  await settle();

  expect(byLabel(screen, GLUE_ROW)?.props.accessibilityState.disabled).toBe(false);
  expect(puts()).toHaveLength(1);
});

it('přepnutí téže věci tam a zpět nese vždy nový klíč', async () => {
  let checked = false;
  const shown = (): DrawerNotebook => ({ lists: [{ name: 'Nákup', open_count: 1, done_count: 0, entries: [{ ...glue, state: checked ? 'done' : 'open' }] }] });
  const { screen, puts } = await openNotebook(() => ({ status: 200, body: shown() }), (request) => {
    checked = (request.body as { state: string }).state === 'done';

    return { status: 200, body: {} };
  });

  await tap(byLabel(screen, GLUE_ROW));
  await settle();
  await tap(byLabel(screen, GLUE_ROW));
  await settle();

  expect(puts().map(({ body }) => body)).toEqual([{ state: 'done' }, { state: 'open' }]);
  expect(new Set(puts().map(({ key }) => key)).size).toBe(2);
});

it('věta o chybě zmizí po dalším úspěšném ťuknutí', async () => {
  const replies: Reply[] = ['network'];
  const { screen } = await openNotebook(serving(notebook), () => replies.shift() ?? { status: 200, body: {} });

  await tap(byLabel(screen, GLUE_ROW));
  await settle();
  expect(textsOf(screen)).toContain(networkFailure.message);

  await tap(byLabel(screen, SILICONE_ROW));
  await settle();

  expect(textsOf(screen)).not.toContain(networkFailure.message);
});
